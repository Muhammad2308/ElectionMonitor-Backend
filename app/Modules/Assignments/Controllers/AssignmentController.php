<?php

namespace App\Modules\Assignments\Controllers;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Modules\Audit\Models\ActivityLog;
use App\Modules\Assignments\Models\ObserverAssignment;
use App\Modules\Authorization\GeographicScope;
use App\Modules\Inbox\Services\InboxService;
use App\Modules\ReferenceData\Models\Lga;
use App\Modules\ReferenceData\Models\PollingUnit;
use App\Modules\ReferenceData\Models\Ward;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\ValidationException;

class AssignmentController extends Controller
{
    /**
     * Observers in the admin's own tenant. Other tenants' users are never returned.
     *
     * @param  array<int>  $ids
     * @return Collection<int, User>
     */
    private function tenantObservers(User $admin, array $ids): Collection
    {
        abort_if($admin->tenant_id === null, 403, 'No tenant context.');

        return User::query()
            ->whereIn('id', $ids)
            ->where('tenant_id', $admin->tenant_id)
            ->whereIn('role_type', User::OBSERVER_ROLE_TYPES)
            ->where('status', 'active')
            ->get();
    }

    private function notifyAssigned(User $observer, PollingUnit $pollingUnit, string $electionDate, int $assignmentId): void
    {
        $electionName = DB::table('observer_assignments as a')
            ->join('election_schedules as s', 's.id', '=', 'a.election_schedule_id')
            ->join('elections as e', 'e.id', '=', 's.election_id')
            ->where('a.id', $assignmentId)
            ->value('e.name') ?? 'registered election';
        app(InboxService::class)->notify(
            $observer,
            'New polling unit assignment',
            "You have a polling unit assignment awaiting your response at {$pollingUnit->name} ({$pollingUnit->pu_code}) for {$electionName} on {$electionDate}.",
            ['type' => 'assignment', 'assignment_id' => $assignmentId, 'polling_unit_id' => $pollingUnit->id, 'election_date' => $electionDate],
            'high',
            true
        );
    }

    /** Ensure a contestant-linked observer stays inside the seat geography verified for this schedule. */
    private function assertConstituencyScope(User $observer, PollingUnit $pollingUnit, object $schedule): void
    {
        if (! Schema::hasColumn('contestant_registrations', 'constituency_id')
            || ! $observer->contestant_registration_id) {
            return;
        }

        $registration = DB::table('contestant_registrations')
            ->where('id', $observer->contestant_registration_id)
            ->where('tenant_id', $observer->tenant_id)
            ->where('election_schedule_id', $schedule->id)
            ->where('status', 'active')
            ->where('payment_status', 'confirmed')
            ->first(['id', 'constituency_id']);
        abort_unless($registration, 403, 'This observer is not registered for the selected election.');
        if (! $registration->constituency_id) {
            return; // Legacy registrations remain usable until constituency data is configured.
        }

        $verification = DB::table('election_schedule_verifications')
            ->where('tenant_id', $observer->tenant_id)
            ->where('election_schedule_id', $schedule->id)
            ->where('status', 'verified')
            ->first(['id', 'scope_lga_ids', 'scope_ward_ids']);
        abort_unless($verification, 422, 'Verify this election scope before assigning observers.');

        $selectedIds = DB::table('election_schedule_verification_constituencies')
            ->where('election_schedule_verification_id', $verification->id)
            ->pluck('constituency_id');
        $configuredConstituencies = DB::table('constituencies')
            ->where('state_id', $observer->state_id)
            ->where('election_id', $schedule->election_id)
            ->where('is_active', true)
            ->exists();
        if ($configuredConstituencies) {
            abort_unless($selectedIds->contains((int) $registration->constituency_id), 403, 'Re-verify this election and include the observer’s constituency in its scope.');
        }

        $wardId = (int) $pollingUnit->ward_id;
        $scopeLgaIds = is_array($verification->scope_lga_ids)
            ? $verification->scope_lga_ids
            : (json_decode($verification->scope_lga_ids ?? '[]', true) ?: []);
        $scopeWardIds = is_array($verification->scope_ward_ids)
            ? $verification->scope_ward_ids
            : (json_decode($verification->scope_ward_ids ?? '[]', true) ?: []);
        $lgaId = (int) $pollingUnit->ward->lga_id;
        abort_unless(empty($scopeLgaIds) || in_array($lgaId, array_map('intval', $scopeLgaIds), true), 422, 'Choose a polling unit within the verified LGA scope.');
        abort_unless(empty($scopeWardIds) || in_array($wardId, array_map('intval', $scopeWardIds), true), 422, 'Choose a polling unit within the verified ward scope.');

        $inside = DB::table('constituency_lgas as cl')
            ->join('wards as w', 'w.lga_id', '=', 'cl.lga_id')
            ->where('cl.constituency_id', $registration->constituency_id)
            ->where('w.id', $wardId)
            ->where(function ($query) use ($registration, $wardId) {
                $query->where('cl.coverage', 'whole_lga')
                    ->orWhereExists(function ($wards) use ($registration, $wardId) {
                        $wards->selectRaw('1')
                            ->from('constituency_wards as cw')
                            ->whereColumn('cw.constituency_id', 'cl.constituency_id')
                            ->where('cw.constituency_id', $registration->constituency_id)
                            ->where('cw.ward_id', $wardId);
                    });
            })
            ->exists();
        abort_unless($inside, 422, 'Choose a polling unit within the observer’s registered constituency.');
    }

    public function mine(Request $request)
    {
        $assignments = ObserverAssignment::with(['pollingUnit.ward.lga.state', 'electionSchedule'])
            ->where('observer_id', $request->user()->id)
            ->where('tenant_id', $request->user()->tenant_id)
            ->whereIn('status', ['pending_confirmation', 'accepted'])
            ->orderByDesc('election_date')
            ->get();

        return response()->json(['data' => $assignments]);
    }

    public function index(Request $request)
    {
        $admin = $request->user();
        abort_unless($admin->can('assignments.view'), 403);

        $query = ObserverAssignment::with(['user', 'pollingUnit.ward.lga.state']);

        if (in_array($admin->role_type, ['state_master_admin', 'state_admin'], true)) {
            $allowedPollingUnitIds = app(GeographicScope::class)
                ->applyToPollingUnits(PollingUnit::query(), $admin)
                ->select('polling_units.id');
            $query->whereIn('polling_unit_id', $allowedPollingUnitIds);
            abort_if($admin->tenant_id === null || $admin->state_id === null, 403, 'State tenant context is required.');
            $query->where('tenant_id', $admin->tenant_id);
        } else {
            abort(403, 'This role cannot manage observer assignments.');
        }

        if ($request->filled('user_id')) {
            $query->where('observer_id', $request->integer('user_id'));
        }

        if ($request->filled('polling_unit_id')) {
            $query->where('polling_unit_id', $request->integer('polling_unit_id'));
        }

        if ($request->filled('election_date')) {
            $query->whereDate('election_date', $request->date('election_date'));
        }

        if ($request->filled('election_schedule_id')) {
            $query->where('election_schedule_id', $request->integer('election_schedule_id'));
        }
        $assignments = $query->with('electionSchedule')->orderByDesc('election_date')->paginate(min(100, max(1, $request->integer('limit', 20))));

        return response()->json($assignments);
    }

    public function store(Request $request)
    {
        abort_unless($request->user()->can('assignments.manage'), 403);

        $data = $request->validate([
            'user_id'         => ['required', 'integer', 'exists:users,id'],
            'polling_unit_id' => ['required', 'integer', 'exists:polling_units,id'],
            'election_schedule_id' => ['required', 'integer', 'exists:election_schedules,id'],
        ]);

        $admin = $request->user();
        abort_unless(in_array($admin->role_type, ['state_master_admin', 'state_admin'], true), 403);
        $observer = $this->tenantObservers($admin, [$data['user_id']])->first()
            ?? abort(422, 'That user is not an observer in your tenant.');
        abort_unless((int) $observer->state_id === (int) $admin->state_id, 422, 'That observer is outside your assigned state.');
        $this->assertCanManageObservers($admin, collect([$observer]));

        // A state admin may assign an observer to any polling unit in their
        // state, not only the LGAs they personally administer.
        $pollingUnit = PollingUnit::query()
            ->whereHas('ward.lga', fn ($q) => $q->where('state_id', $admin->state_id))
            ->whereKey($data['polling_unit_id'])
            ->first();
        if (! $pollingUnit) {
            throw ValidationException::withMessages(['polling_unit_id' => ['Choose a polling unit within your state.']]);
        }
        $pollingUnit->loadMissing('ward');

        $schedule = $this->resolveAssignableSchedule($admin, (int) $data['election_schedule_id']);
        abort_unless((int) $pollingUnit->ward->lga->state_id === (int) $admin->state_id, 422, 'The polling unit is outside the election state.');
        $this->assertConstituencyScope($observer, $pollingUnit, $schedule);

        if ((int) ($observer->contestant_registration_id ?? 0) > 0) {
            $registered = DB::table('contestant_registrations')
                ->where('id', $observer->contestant_registration_id)
                ->where('tenant_id', $admin->tenant_id)
                ->where('state_id', $admin->state_id)
                ->where('election_id', $schedule->election_id)
                ->where('election_schedule_id', $schedule->id)
                ->where('election_type', $schedule->type)
                ->where('status', 'active')
                ->where('payment_status', 'confirmed')
                ->exists();
            abort_unless($registered, 403, 'This observer belongs to a different paid contestant registration.');
        }

        $assignment = ObserverAssignment::query()
            ->where('tenant_id', $observer->tenant_id)
            ->where('observer_id', $observer->id)
            ->where('polling_unit_id', $pollingUnit->id)
            ->where('election_schedule_id', $schedule->id)
            ->first();

        $isNewOrUpdatedDate = false;
        if ($assignment) {
            abort_unless(in_array($assignment->status, ['declined', 'recalled', 'completed'], true), 409, 'Observer already has an active or pending assignment for this polling unit and election.');
            $isNewOrUpdatedDate = true;
            $assignment->forceFill([
                'election_schedule_id' => $schedule->id,
                'election_date' => substr($schedule->starts_at, 0, 10),
                'assigned_by'   => $admin->id,
                'status'        => 'pending_confirmation',
            ])->save();
        } else {
            $assignment = ObserverAssignment::query()->create([
                'tenant_id'       => $observer->tenant_id,
                'observer_id'     => $observer->id,
                'polling_unit_id' => $pollingUnit->id,
                'election_schedule_id' => $schedule->id,
                'election_date'   => substr($schedule->starts_at, 0, 10),
                'assigned_by'     => $admin->id,
                'status'          => 'pending_confirmation',
            ]);
            $isNewOrUpdatedDate = true;
        }

        if ($isNewOrUpdatedDate) {
            $this->notifyAssigned($observer, $pollingUnit, substr($schedule->starts_at, 0, 10), $assignment->id);
        }

        return response()->json(['message' => 'Assignment created.', 'assignment' => $assignment], 201);
    }

    /**
     * Ensure an election schedule is active/scheduled and scoped to the admin's state and organisation deployment.
     */
    private function resolveAssignableSchedule(User $admin, int $scheduleId): object
    {
        $tenant = DB::table('tenants')->where('id', $admin->tenant_id)->first();
        abort_unless(
            $tenant && in_array($tenant->status, ['active', 'pending_payment'], true),
            403,
            'Your organisation deployment is not active.'
        );

        $coversState = (int) $tenant->state_id === (int) $admin->state_id
            || ($tenant->scope ?? null) === 'national'
            || (\Illuminate\Support\Facades\Schema::hasTable('tenant_states')
                && DB::table('tenant_states')
                    ->where('tenant_id', $tenant->id)
                    ->where('state_id', $admin->state_id)
                    ->exists());
        abort_unless($coversState, 403, 'Your organisation deployment is not configured for your state.');

        $allowedTypes = \Illuminate\Support\Facades\Schema::hasTable('tenant_election_types')
            ? DB::table('tenant_election_types')->where('tenant_id', $tenant->id)->pluck('election_type')->all()
            : [];

        $query = DB::table('election_schedules as s')
            ->join('elections as e', 'e.id', '=', 's.election_id')
            ->where('s.id', $scheduleId)
            ->whereIn('s.status', ['scheduled', 'active'])
            ->where(function ($q) {
                $q->where('s.ends_at', '>=', now())
                    ->orWhere(function ($fallback) {
                        $fallback->whereNull('s.ends_at')->where('s.starts_at', '>=', now());
                    });
            })
            ->where(function ($q) use ($admin, $tenant) {
                $q->where('s.state_id', $admin->state_id);
                if (($tenant->scope ?? null) === 'national') {
                    $q->orWhereNull('s.state_id');
                }
            });

        if (count($allowedTypes) > 0) {
            $query->whereIn('e.type', $allowedTypes);
        }

        $schedule = $query->first(['s.id', 's.starts_at', 's.state_id', 'e.id as election_id', 'e.type']);
        abort_unless($schedule, 422, 'No active registered election schedule is set for your state and organisation.');

        return $schedule;
    }

    public function bulk(Request $request)
    {
        abort_unless($request->user()->can('assignments.manage'), 403);

        $data = $request->validate([
            'election_schedule_id' => ['required', 'integer', 'exists:election_schedules,id'],
            'assignments'        => ['required', 'array', 'min:1'],
            'assignments.*.user_id'         => ['required', 'integer', 'exists:users,id'],
            'assignments.*.polling_unit_id' => ['required', 'integer', 'exists:polling_units,id'],
        ]);

        $admin = $request->user();
        abort_unless(in_array($admin->role_type, ['state_master_admin', 'state_admin'], true), 403);
        abort_if($admin->tenant_id === null || $admin->state_id === null, 403, 'State tenant context is required.');
        $schedule = $this->resolveAssignableSchedule($admin, (int) $data['election_schedule_id']);
        $observers = $this->tenantObservers($admin, collect($data['assignments'])->pluck('user_id')->unique()->all())->keyBy('id');

        $missing = collect($data['assignments'])->pluck('user_id')->unique()->diff($observers->keys());
        if ($missing->isNotEmpty()) {
            throw ValidationException::withMessages([
                'assignments' => ['Users not in your tenant as observers: ' . $missing->implode(', ')],
            ]);
        }

        if ($observers->contains(fn (User $observer) => (int) $observer->state_id !== (int) $admin->state_id)) {
            throw ValidationException::withMessages(['assignments' => ['All observers must belong to your state.']]);
        }

        foreach ($observers->filter(fn (User $observer) => (int) ($observer->contestant_registration_id ?? 0) > 0) as $observer) {
            $registered = DB::table('contestant_registrations')
                ->where('id', $observer->contestant_registration_id)
                ->where('tenant_id', $admin->tenant_id)
                ->where('state_id', $admin->state_id)
                ->where('election_id', $schedule->election_id)
                ->where('election_schedule_id', $schedule->id)
                ->where('election_type', $schedule->type)
                ->where('status', 'active')
                ->where('payment_status', 'confirmed')
                ->exists();

            if (! $registered) {
                throw ValidationException::withMessages(['assignments' => ['One or more observers are not linked to an active paid registration for this election.']]);
            }
        }

        $this->assertCanManageObservers($admin, $observers);

        $pollingUnits = PollingUnit::query()
            ->whereHas('ward.lga', fn ($q) => $q->where('state_id', $admin->state_id))
            ->with('ward')
            ->whereIn('polling_units.id', collect($data['assignments'])->pluck('polling_unit_id')->unique())
            ->get()
            ->keyBy('id');

        $requestedUnitIds = collect($data['assignments'])->pluck('polling_unit_id')->unique();
        if ($requestedUnitIds->diff($pollingUnits->keys())->isNotEmpty()) {
            throw ValidationException::withMessages(['assignments' => ['One or more polling units are outside your state.']]);
        }

        foreach ($data['assignments'] as $row) {
            $observer = $observers[$row['user_id']];
            $pollingUnit = $pollingUnits[$row['polling_unit_id']];
            $this->assertConstituencyScope($observer, $pollingUnit, $schedule);
        }

        $rows = collect($data['assignments'])->map(fn ($row) => [
            'tenant_id'       => $observers[$row['user_id']]->tenant_id,
            'observer_id'     => $row['user_id'],
            'polling_unit_id' => $row['polling_unit_id'],
            'election_schedule_id' => $schedule->id,
            'election_date'   => substr($schedule->starts_at, 0, 10),
            'assigned_by'     => $admin->id,
            'created_at'      => now(),
            'updated_at'      => now(),
        ])->all();

        $createdRows = DB::transaction(function () use ($rows) {
            $created = [];
            foreach ($rows as $row) {
                $assignment = ObserverAssignment::query()->firstOrCreate([
                    'tenant_id' => $row['tenant_id'],
                    'observer_id' => $row['observer_id'],
                    'polling_unit_id' => $row['polling_unit_id'],
                    'election_schedule_id' => $row['election_schedule_id'],
                ], ['assigned_by' => $row['assigned_by']]);
                if ($assignment->wasRecentlyCreated || in_array($assignment->status, ['declined', 'recalled', 'completed'], true)) {
                    if (!$assignment->wasRecentlyCreated) {
                        $assignment->forceFill(['status' => 'pending_confirmation', 'assigned_by' => $row['assigned_by']])->save();
                    }
                    $created[] = $row;
                }
            }
            return $created;
        });

        foreach ($createdRows as $row) {
            $this->notifyAssigned($observers[$row['observer_id']], $pollingUnits[$row['polling_unit_id']], substr($schedule->starts_at, 0, 10), (int) ObserverAssignment::query()->where('tenant_id', $row['tenant_id'])->where('observer_id', $row['observer_id'])->where('polling_unit_id', $row['polling_unit_id'])->where('election_schedule_id', $row['election_schedule_id'])->value('id'));
        }

        return response()->json(['message' => count($rows) . ' assignments created.'], 201);
    }

    public function respond(Request $request, string $id)
    {
        $observer = $request->user();
        abort_unless($observer->isObserverLike() && $observer->status === 'active', 403);
        $data = $request->validate(['response' => ['required', 'in:accept,decline']]);

        $assignment = DB::transaction(function () use ($observer, $id, $data) {
            $assignment = ObserverAssignment::query()
                ->where('tenant_id', $observer->tenant_id)
                ->where('observer_id', $observer->id)
                ->lockForUpdate()
                ->findOrFail($id);
            abort_unless($assignment->status === 'pending_confirmation', 409, 'This assignment has already been answered.');
            $assignment->forceFill(['status' => $data['response'] === 'accept' ? 'accepted' : 'declined'])->save();
            return $assignment;
        });

        return response()->json(['message' => 'Assignment response saved.', 'assignment' => $assignment]);
    }

    public function destroy(Request $request, string $id)
    {
        abort_unless($request->user()->can('assignments.manage'), 403);

        $data = $request->validate([
            'reason' => ['required', 'string', 'min:3', 'max:500'],
        ]);

        $admin = $request->user();
        abort_unless(in_array($admin->role_type, ['state_master_admin', 'state_admin'], true), 403);
        $assignmentQuery = ObserverAssignment::query()->where('tenant_id', $admin->tenant_id);
        $allowedPollingUnitIds = app(GeographicScope::class)
            ->applyToPollingUnits(PollingUnit::query(), $admin)
            ->select('polling_units.id');
        $assignmentQuery->whereIn('polling_unit_id', $allowedPollingUnitIds);
        $assignment = $assignmentQuery->findOrFail($id);
        abort_unless(in_array($assignment->status, ['active', 'pending_confirmation', 'accepted'], true), 409, 'Only current assignments can be revoked.');
        $assignment->loadMissing(['user', 'pollingUnit']);

        DB::transaction(function () use ($assignment, $data) {
            $oldStatus = $assignment->status;
            $assignment->forceFill(['status' => 'recalled'])->save();

            ActivityLog::record(
                'assignment.revoked',
                'observer_assignment',
                (string) $assignment->id,
                ['status' => $oldStatus],
                ['status' => 'recalled', 'reason' => $data['reason']]
            );

            app(InboxService::class)->notify(
                $assignment->user,
                'Polling unit assignment revoked',
                "Your assignment to {$assignment->pollingUnit->name} ({$assignment->pollingUnit->pu_code}) for {$assignment->election_date->toDateString()} was revoked. Reason: {$data['reason']}",
                ['type' => 'assignment_revoked', 'assignment_id' => $assignment->id],
                'high',
                true
            );
        });

        return response()->json(['message' => 'Assignment revoked.', 'assignment' => $assignment->fresh()]);
    }

    /**
     * Geographic drill-down (LGA → ward → polling unit) for the admin's scope,
     * annotated with the observer currently assigned to each unit for the
     * selected election. Powers the Assignments page hierarchy explorer.
     */
    public function drilldown(Request $request)
    {
        $admin = $request->user();
        abort_unless($admin->can('assignments.view'), 403);
        abort_unless(in_array($admin->role_type, ['state_master_admin', 'state_admin'], true), 403, 'This role cannot manage observer assignments.');
        abort_if($admin->tenant_id === null || $admin->state_id === null, 403, 'State tenant context is required.');

        $data = $request->validate([
            'election_schedule_id' => ['nullable', 'integer', 'exists:election_schedules,id'],
            'lga_id' => ['nullable', 'integer', 'exists:lgas,id'],
            'ward_id' => ['nullable', 'integer', 'exists:wards,id'],
        ]);

        $scope = app(GeographicScope::class);

        $lgaModels = $scope->applyToLgas(Lga::query(), $admin)
            ->where('state_id', $admin->state_id)
            ->when(! empty($data['lga_id']), fn ($q) => $q->whereKey($data['lga_id']))
            ->orderBy('name')
            ->get(['id', 'name']);

        $wardModels = Ward::query()
            ->whereIn('lga_id', $lgaModels->pluck('id'))
            ->when(! empty($data['ward_id']), fn ($q) => $q->whereKey($data['ward_id']))
            ->orderBy('name')
            ->get(['id', 'lga_id', 'name']);

        $pollingUnits = PollingUnit::query()
            ->whereIn('ward_id', $wardModels->pluck('id'))
            ->orderBy('name')
            ->get(['id', 'ward_id', 'pu_code', 'name', 'is_registered']);

        $assignmentQuery = ObserverAssignment::query()
            ->where('tenant_id', $admin->tenant_id)
            ->whereIn('status', ['pending_confirmation', 'accepted'])
            ->whereIn('polling_unit_id', $pollingUnits->pluck('id'))
            ->with('user:id,name');

        if (! empty($data['election_schedule_id'])) {
            $assignmentQuery->where('election_schedule_id', $data['election_schedule_id']);
        }

        $assignments = $assignmentQuery->get()->keyBy('polling_unit_id');

        $unitsByWard = $pollingUnits->groupBy('ward_id');
        $wardsByLga = $wardModels->groupBy('lga_id');

        $tree = $lgaModels->map(function ($lga) use ($wardsByLga, $unitsByWard, $assignments) {
            $wards = collect($wardsByLga->get($lga->id, collect()))->map(function ($ward) use ($unitsByWard, $assignments) {
                $units = collect($unitsByWard->get($ward->id, collect()))->map(function ($pu) use ($assignments) {
                    $assignment = $assignments->get($pu->id);

                    return [
                        'id' => $pu->id,
                        'pu_code' => $pu->pu_code,
                        'name' => $pu->name,
                        'is_registered' => (bool) $pu->is_registered,
                        'assigned' => $assignment ? [
                            'id' => $assignment->id,
                            'observer_id' => $assignment->observer_id,
                            'observer_name' => $assignment->user?->name,
                            'status' => $assignment->status,
                        ] : null,
                    ];
                })->values();

                return [
                    'id' => $ward->id,
                    'name' => $ward->name,
                    'total_polling_units' => $units->count(),
                    'assigned_polling_units' => $units->whereNotNull('assigned')->count(),
                    'polling_units' => $units,
                ];
            })->values();

            return [
                'id' => $lga->id,
                'name' => $lga->name,
                'total_polling_units' => (int) $wards->sum('total_polling_units'),
                'assigned_polling_units' => (int) $wards->sum('assigned_polling_units'),
                'wards' => $wards,
            ];
        })->values();

        return response()->json(['data' => $tree]);
    }

    /** @param Collection<int, User> $observers */
    private function assertCanManageObservers(User $admin, Collection $observers): void
    {
        if ($admin->role_type !== 'state_admin') {
            return;
        }

        $assignedLgaIds = app(GeographicScope::class)->assignedLgaIds($admin) ?? collect();

        $supervisorIds = $observers->pluck('supervisor_id')->filter()->unique();
        $supervisors = User::query()
            ->whereIn('id', $supervisorIds)
            ->where('tenant_id', $admin->tenant_id)
            ->get(['id', 'role_type'])
            ->keyBy('id');

        $unauthorizedObserver = $observers->contains(function (User $observer) use ($admin, $supervisors, $assignedLgaIds) {
            $supervisor = $supervisors->get($observer->supervisor_id);
            return (int) $observer->supervisor_id !== (int) $admin->id
                && $supervisor?->role_type !== 'state_master_admin'
                && !($observer->lga_id !== null && $assignedLgaIds->contains((int) $observer->lga_id));
        });

        if ($unauthorizedObserver) {
            throw ValidationException::withMessages([
                'user_id' => ['You can manage observers assigned to you or to your state master admin.'],
            ]);
        }
    }
}
