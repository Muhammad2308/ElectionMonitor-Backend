<?php

namespace App\Modules\Elections\Controllers;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Events\ElectionScheduleConfirmed;
use App\Modules\Assignments\Models\ObserverAssignment;
use App\Modules\Audit\Models\ActivityLog;
use App\Modules\Authorization\GeographicScope;
use App\Modules\Elections\Models\ElectionScheduleVerification;
use App\Modules\Inbox\Models\InboxNotification;
use App\Modules\Inbox\Services\InboxService;
use App\Modules\ReferenceData\Models\Lga;
use App\Modules\ReferenceData\Models\PollingUnit;
use App\Modules\ReferenceData\Models\Ward;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\ValidationException;

/**
 * State-scoped election schedules: what the Super Admin published for a state,
 * and the state administrator's verification (with a narrowed LGA/ward scope).
 */
class StateElectionController extends Controller
{
    private const STATE_ROLES = ['state_master_admin', 'state_admin'];

    private function stateAdmin(Request $request): User
    {
        $admin = $request->user();
        abort_unless(in_array($admin->role_type, self::STATE_ROLES, true), 403, 'Only state administrators can manage state elections.');
        abort_if($admin->tenant_id === null || $admin->state_id === null, 403, 'A state tenant context is required.');

        return $admin;
    }

    private function tenantCoversState(object $tenant, int $stateId): bool
    {
        if ((int) ($tenant->state_id ?? 0) === $stateId) {
            return true;
        }
        if (($tenant->scope ?? null) === 'national') {
            return true;
        }

        return Schema::hasTable('tenant_states')
            && DB::table('tenant_states')->where('tenant_id', $tenant->id)->where('state_id', $stateId)->exists();
    }

    /**
     * Coverage totals for a state, optionally narrowed to explicit LGA/ward ids.
     *
     * @param  array<int>|null  $lgaIds
     * @param  array<int>|null  $wardIds
     * @return array{lgas:int,wards:int,polling_units:int}
     */
    private function stateCoverage(int $stateId, ?array $lgaIds, ?array $wardIds): array
    {
        $lgaQuery = Lga::query()->where('state_id', $stateId);
        if (! empty($lgaIds)) {
            $lgaQuery->whereIn('id', $lgaIds);
        }
        $effectiveLgaIds = $lgaQuery->pluck('id');

        $wardQuery = Ward::query()->whereIn('lga_id', $effectiveLgaIds);
        if (! empty($wardIds)) {
            $wardQuery->whereIn('id', $wardIds);
        }
        $effectiveWardIds = $wardQuery->pluck('id');

        return [
            'lgas' => $effectiveLgaIds->count(),
            'wards' => $effectiveWardIds->count(),
            'polling_units' => PollingUnit::query()->whereIn('ward_id', $effectiveWardIds)->count(),
        ];
    }

    /** Reject a schedule that is not part of the state admin's jurisdiction. */
    private function resolveStateSchedule(User $admin, int $scheduleId): object
    {
        $schedule = DB::table('election_schedules as s')
            ->join('elections as e', 'e.id', '=', 's.election_id')
            ->leftJoin('states as st', 'st.id', '=', 's.state_id')
            ->where('s.id', $scheduleId)
            ->where(function ($q) use ($admin) {
                $q->where('s.state_id', $admin->state_id)->orWhereNull('s.state_id');
            })
            ->first([
                's.id', 's.election_id', 's.state_id', 's.title', 's.starts_at', 's.ends_at',
                's.accreditation_starts_at', 's.status', 'e.name as election_name',
                'e.type as election_type', 'e.scope', 'st.name as state_name',
            ]);

        abort_unless($schedule, 404, 'This election schedule is not available for your state.');

        return $schedule;
    }

    public function schedules(Request $request)
    {
        $admin = $this->stateAdmin($request);

        $tenant = DB::table('tenants')->where('id', $admin->tenant_id)->first();
        if (! $tenant
            || ! in_array($tenant->status, ['active', 'pending_payment'], true)
            || ! $this->tenantCoversState($tenant, (int) $admin->state_id)) {
            return response()->json(['data' => []]);
        }

        $allowedTypes = Schema::hasTable('tenant_election_types')
            ? DB::table('tenant_election_types')->where('tenant_id', $tenant->id)->pluck('election_type')->all()
            : [];

        $query = DB::table('election_schedules as s')
            ->join('elections as e', 'e.id', '=', 's.election_id')
            ->leftJoin('states as st', 'st.id', '=', 's.state_id')
            ->whereIn('s.status', ['scheduled', 'active', 'postponed'])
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

        $rows = $query->orderBy('s.starts_at')
            ->limit(50)
            ->get([
                's.id', 's.election_id', 's.state_id', 's.title', 's.starts_at', 's.ends_at',
                's.accreditation_starts_at', 's.status', 'e.name as election_name',
                'e.type as election_type', 'e.scope', 'st.name as state_name',
            ]);

        $verifications = ElectionScheduleVerification::query()
            ->where('tenant_id', $admin->tenant_id)
            ->whereIn('election_schedule_id', $rows->pluck('id'))
            ->get()
            ->keyBy('election_schedule_id');

        $assignedCounts = ObserverAssignment::query()
            ->where('tenant_id', $admin->tenant_id)
            ->whereIn('election_schedule_id', $rows->pluck('id'))
            ->whereIn('status', ['pending_confirmation', 'accepted'])
            ->select('election_schedule_id', DB::raw('COUNT(*) as total'))
            ->groupBy('election_schedule_id')
            ->pluck('total', 'election_schedule_id');

        $stateTotals = $this->stateCoverage((int) $admin->state_id, null, null);

        $data = $rows->map(function ($row) use ($verifications, $assignedCounts, $stateTotals, $admin) {
            $verification = $verifications->get($row->id);
            $scopeLgas = $verification?->scope_lga_ids;
            $scopeWards = $verification?->scope_ward_ids;

            $row->verification_status = $verification?->status ?? 'pending';
            $row->verified_at = $verification?->verified_at;
            $row->note = $verification?->note;
            $row->coverage = (! empty($scopeLgas) || ! empty($scopeWards))
                ? $this->stateCoverage((int) $admin->state_id, $scopeLgas, $scopeWards)
                : $stateTotals;
            $row->assigned_observers = (int) ($assignedCounts[$row->id] ?? 0);

            return $row;
        });

        return response()->json(['data' => $data]);
    }

    public function scope(Request $request, int $id)
    {
        $admin = $this->stateAdmin($request);
        $schedule = $this->resolveStateSchedule($admin, $id);

        $lgaModels = app(GeographicScope::class)->applyToLgas(Lga::query(), $admin)
            ->where('state_id', $admin->state_id)
            ->orderBy('name')
            ->get(['id', 'name']);

        $wardModels = Ward::query()
            ->whereIn('lga_id', $lgaModels->pluck('id'))
            ->orderBy('name')
            ->get(['id', 'lga_id', 'name']);

        $puCountsByWard = PollingUnit::query()
            ->whereIn('ward_id', $wardModels->pluck('id'))
            ->select('ward_id', DB::raw('COUNT(*) as total'))
            ->groupBy('ward_id')
            ->pluck('total', 'ward_id');

        $wardsByLga = $wardModels->groupBy('lga_id');

        $lgas = $lgaModels->map(function ($lga) use ($wardsByLga, $puCountsByWard) {
            $wards = collect($wardsByLga->get($lga->id, collect()))->map(fn ($ward) => [
                'id' => $ward->id,
                'name' => $ward->name,
                'pu_count' => (int) ($puCountsByWard[$ward->id] ?? 0),
            ])->values();

            return [
                'id' => $lga->id,
                'name' => $lga->name,
                'ward_count' => $wards->count(),
                'pu_count' => (int) $wards->sum('pu_count'),
                'wards' => $wards,
            ];
        })->values();

        $verification = ElectionScheduleVerification::query()
            ->where('tenant_id', $admin->tenant_id)
            ->where('election_schedule_id', $id)
            ->first();

        $constituencies = DB::table('constituencies as c')
            ->where('c.state_id', $admin->state_id)
            ->where('c.election_id', $schedule->election_id)
            ->where('c.is_active', true)
            ->orderBy('c.name')
            ->get(['c.id', 'c.code', 'c.name'])
            ->map(function ($constituency) {
                $constituency->lgas = DB::table('constituency_lgas as cl')
                    ->join('lgas as l', 'l.id', '=', 'cl.lga_id')
                    ->where('cl.constituency_id', $constituency->id)
                    ->orderBy('l.name')
                    ->get(['l.id', 'l.name', 'cl.coverage']);

                return $constituency;
            });

        $selectedConstituencyIds = $verification
            ? $verification->constituencies()->pluck('constituencies.id')->map(fn ($value) => (int) $value)->all()
            : [];

        return response()->json([
            'data' => [
                'schedule' => $schedule,
                'verification' => $verification ? [
                    'status' => $verification->status,
                    'note' => $verification->note,
                    'verified_at' => $verification->verified_at,
                    'scope_lga_ids' => $verification->scope_lga_ids ?? [],
                    'scope_ward_ids' => $verification->scope_ward_ids ?? [],
                    'constituency_ids' => $selectedConstituencyIds,
                ] : null,
                'constituencies' => $constituencies,
                'lgas' => $lgas,
                'totals' => [
                    'lgas' => $lgas->count(),
                    'wards' => $lgas->sum('ward_count'),
                    'polling_units' => $lgas->sum('pu_count'),
                ],
            ],
        ]);
    }

    public function verify(Request $request, int $id)
    {
        $admin = $this->stateAdmin($request);
        $this->resolveStateSchedule($admin, $id);

        $data = $request->validate([
            'lga_ids' => ['sometimes', 'array'],
            'lga_ids.*' => ['integer'],
            'ward_ids' => ['array'],
            'ward_ids.*' => ['integer'],
            'constituency_ids' => ['sometimes', 'array'],
            'constituency_ids.*' => ['integer', 'distinct'],
            'note' => ['nullable', 'string', 'max:1000'],
        ]);

        $availableConstituencyIds = DB::table('constituencies')
            ->where('state_id', $admin->state_id)
            ->where('election_id', $schedule->election_id)
            ->where('is_active', true)
            ->pluck('id');

        $constituencyIds = collect($data['constituency_ids'] ?? [])->map(fn ($value) => (int) $value)->unique()->values();
        if ($constituencyIds->diff($availableConstituencyIds->map(fn ($value) => (int) $value))->isNotEmpty()) {
            throw ValidationException::withMessages([
                'constituency_ids' => ['Select only active constituencies for this election and state.'],
            ]);
        }
        if ($availableConstituencyIds->isNotEmpty() && $constituencyIds->isEmpty()) {
            throw ValidationException::withMessages([
                'constituency_ids' => ['Select at least one constituency for this election.'],
            ]);
        }

        $allowedLgaIds = app(GeographicScope::class)->applyToLgas(Lga::query(), $admin)
            ->where('state_id', $admin->state_id)
            ->pluck('id');

        // One-click confirmation supplies no LGAs: the whole state is in scope.
        $lgaIds = array_key_exists('lga_ids', $data)
            ? collect($data['lga_ids'])->map(fn ($v) => (int) $v)->unique()->values()
            : $allowedLgaIds->map(fn ($v) => (int) $v)->unique()->values();

        if ($lgaIds->diff($allowedLgaIds)->isNotEmpty()) {
            throw ValidationException::withMessages([
                'lga_ids' => ['One or more selected LGAs are outside your jurisdiction.'],
            ]);
        }

        if ($lgaIds->isEmpty()) {
            throw ValidationException::withMessages([
                'lga_ids' => ['Select at least one LGA to verify this election.'],
            ]);
        }

        $allowedWardIds = Ward::query()->whereIn('lga_id', $lgaIds)->pluck('id');
        $wardIds = collect($data['ward_ids'] ?? [])->map(fn ($v) => (int) $v)->unique()->values();

        if ($wardIds->diff($allowedWardIds)->isNotEmpty()) {
            throw ValidationException::withMessages([
                'ward_ids' => ['Selected wards must belong to the selected LGAs.'],
            ]);
        }

        $verification = DB::transaction(function () use ($admin, $id, $lgaIds, $wardIds, $constituencyIds, $data) {
            $existing = ElectionScheduleVerification::query()
                ->where('tenant_id', $admin->tenant_id)
                ->where('election_schedule_id', $id)
                ->first();

            // Every ward in the selected LGAs is in scope unless the admin
            // explicitly narrows the selection.
            $effectiveWardIds = $wardIds->isNotEmpty() ? $wardIds->all() : null;

            $attributes = [
                'tenant_id' => $admin->tenant_id,
                'state_id' => $admin->state_id,
                'election_schedule_id' => $id,
                'status' => 'verified',
                'scope_lga_ids' => $lgaIds->all(),
                'scope_ward_ids' => $effectiveWardIds,
                'note' => $data['note'] ?? null,
                'verified_by' => $admin->id,
                'verified_at' => now(),
            ];

            if ($existing) {
                $existing->forceFill($attributes)->save();
                $verification = $existing;
            } else {
                $verification = ElectionScheduleVerification::query()->create($attributes);
            }

            $verification->constituencies()->sync($constituencyIds->all());

            return $verification;
        });

        ActivityLog::record('election.verified', 'election_schedule', (string) $id, [], [
            'status' => 'verified',
            'lga_ids' => $lgaIds->all(),
            'ward_ids' => $wardIds->all(),
            'constituency_ids' => $constituencyIds->all(),
        ]);

        if ($admin->role_type === 'state_master_admin') {
            ElectionScheduleConfirmed::dispatch(
                $id,
                $admin->state_id !== null ? (int) $admin->state_id : null,
                $admin->tenant_id !== null ? (int) $admin->tenant_id : null,
                (int) $admin->id
            );
        }

        $this->notifyVerification($admin, $verification);

        // The prompt has served its purpose: remove it from the notification menu.
        $this->clearSchedulePrompt($admin, $id);

        return response()->json(['message' => 'Election schedule verified.', 'data' => [
            'status' => $verification->status,
            'scope_lga_ids' => $verification->scope_lga_ids ?? [],
            'scope_ward_ids' => $verification->scope_ward_ids ?? [],
            'constituency_ids' => $verification->constituencies()->pluck('constituencies.id')->map(fn ($value) => (int) $value)->all(),
            'verified_at' => $verification->verified_at,
        ]]);
    }

    /**
     * Keep the tenant inbox informed: an LGA sub-admin's verification is
     * surfaced to the state master administrator who owns the state.
     */
    private function notifyVerification(User $admin, ElectionScheduleVerification $verification): void
    {
        if ($admin->role_type !== 'state_admin') {
            return;
        }

        $title = 'Election schedule verified';
        $body = 'A state administrator verified an election schedule and set the polling-unit scope for your state.';

        $recipients = User::query()
            ->where('tenant_id', $admin->tenant_id)
            ->where('role_type', 'state_master_admin')
            ->where('status', 'active')
            ->get();

        foreach ($recipients as $recipient) {
            try {
                app(InboxService::class)->notify($recipient, $title, $body, [
                    'type' => 'election_verified',
                    'election_schedule_id' => $verification->election_schedule_id,
                ], 'normal');
            } catch (\Throwable $e) {
                // Inbox delivery is non-fatal.
            }
        }
    }

    /**
     * Drop the "election set — confirm" inbox prompt for this admin once the
     * schedule has been confirmed, so it leaves the notification menu at once.
     */
    private function clearSchedulePrompt(User $admin, int $scheduleId): void
    {
        if ($admin->tenant_id === null) {
            return;
        }

        InboxNotification::query()
            ->where('user_id', $admin->id)
            ->where('tenant_id', $admin->tenant_id)
            ->where('data->type', 'election_schedule_set')
            ->where('data->election_schedule_id', $scheduleId)
            ->delete();
    }
}
