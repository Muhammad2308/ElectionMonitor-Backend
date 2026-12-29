<?php

namespace App\Modules\Elections\Controllers;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Modules\Assignments\Models\AdminLgaAssignment;
use App\Modules\Audit\Models\ActivityLog;
use App\Modules\Authentication\Support\ActiveState;
use App\Modules\ReferenceData\Models\Lga;
use App\Modules\ReferenceData\Models\State;
use App\Modules\ReferenceData\Models\Ward;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;

/**
 * State administrator self-registration of elections and their schedules.
 *
 * A `state_master_admin` (or a scoped `state_admin`) creates elections for the
 * state they are currently operating as — directly, with no platform approval,
 * no "verify" gate and no notification back to any platform actor. Schedules
 * created here carry registration_source='state_master_admin' purely for
 * internal bookkeeping and are never rendered as platform-facing fields.
 */
class StateElectionRegistrationController extends Controller
{
    private const STATE_ROLES = ['state_master_admin', 'state_admin'];

    /**
     * Roles allowed to create or modify elections. Election setup is a state-wide
     * configuration act reserved for the state master admin; a (LGA-scoped)
     * state admin has read-only access to the elections list.
     */
    private const ELECTION_MANAGER_ROLES = ['state_master_admin'];

    /**
     * Entitlement (plan D5): every state election is registerable by the state
     * administrator for their own state.
     */
    private const ENTITLED_TYPES = [
        'presidential',
        'governorship',
        'senate',
        'house_of_reps',
        'state_assembly',
        'chairmanship',
        'councillor',
    ];

    /** How each election type anchors its geography. */
    private const TYPE_GEOGRAPHY = [
        'presidential'   => 'none',
        'governorship'   => 'none',
        'senate'         => 'constituency',
        'house_of_reps'  => 'constituency',
        'state_assembly' => 'constituency_or_lga',
        'chairmanship'   => 'lga',
        'councillor'     => 'lga_ward',
    ];

    private function stateAdmin(Request $request): User
    {
        $admin = $request->user();
        abort_unless(in_array($admin->role_type, self::STATE_ROLES, true), 403, 'Only state administrators can access elections.');

        return $admin;
    }

    /** Guard for endpoints that create or modify elections. */
    private function electionManager(Request $request): User
    {
        $admin = $request->user();
        abort_unless(in_array($admin->role_type, self::ELECTION_MANAGER_ROLES, true), 403, 'Only the state master admin can create or manage elections.');

        return $admin;
    }

    /** The state the admin is currently operating as (server-resolved). */
    private function activeStateId(User $admin): int
    {
        $stateId = ActiveState::id();

        if ($stateId === null && $admin->state_id !== null) {
            $stateId = (int) $admin->state_id;
        }

        abort_if($stateId === null, 403, 'A state context is required to register elections.');

        return (int) $stateId;
    }

    /**
     * Active LGA ids for a state admin (a `state_master_admin` owns the whole
     * state and returns null). Scoped to the active state, not the user record.
     *
     * @return array<int>|null
     */
    private function assignedLgaIds(User $admin, int $stateId): ?array
    {
        if ($admin->role_type === 'state_master_admin') {
            return null;
        }

        return AdminLgaAssignment::query()
            ->active()
            ->where('tenant_id', $admin->tenant_id)
            ->where('user_id', $admin->id)
            ->whereIn('lga_id', Lga::query()->where('state_id', $stateId)->select('id'))
            ->pluck('lga_id')
            ->map(fn ($value) => (int) $value)
            ->all();
    }

    /**
     * GET /state-elections/registration-options
     *
     * Everything the creation wizard needs for the active state: entitled
     * election types, their geography mode, and the reference geography.
     */
    public function options(Request $request)
    {
        $admin = $this->electionManager($request);
        $stateId = $this->activeStateId($admin);

        $state = State::query()->find($stateId, ['id', 'name', 'iso_code']);

        $constituencyCounts = DB::table('constituencies')
            ->where('state_id', $stateId)
            ->where('is_active', true)
            ->select('election_id', DB::raw('COUNT(*) as total'))
            ->groupBy('election_id')
            ->pluck('total', 'election_id');

        $electionTypes = DB::table('elections')
            ->where('is_active', true)
            ->whereIn('type', self::ENTITLED_TYPES)
            ->orderBy('name')
            ->get(['id', 'name', 'type', 'scope'])
            ->map(function ($election) use ($constituencyCounts) {
                $mode = self::TYPE_GEOGRAPHY[$election->type] ?? 'none';
                $count = (int) ($constituencyCounts[$election->id] ?? 0);

                $geography = match ($mode) {
                    'constituency' => 'constituency',
                    'constituency_or_lga' => $count > 0 ? 'constituency' : 'lga',
                    'lga' => 'lga',
                    'lga_ward' => 'ward',
                    default => 'none',
                };

                return [
                    'id' => (int) $election->id,
                    'name' => $election->name,
                    'type' => $election->type,
                    'scope' => $election->scope,
                    'geography' => $geography,
                    'constituency_count' => $count,
                    'awaiting_data' => $mode === 'constituency' && $count === 0,
                ];
            })
            ->values();

        $lgaQuery = Lga::query()->where('state_id', $stateId)->orderBy('name');
        $assignedLgaIds = $this->assignedLgaIds($admin, $stateId);
        if ($assignedLgaIds !== null) {
            $lgaQuery->whereIn('id', $assignedLgaIds);
        }
        $lgaModels = $lgaQuery->get(['id', 'name']);

        $wards = Ward::query()
            ->whereIn('lga_id', $lgaModels->pluck('id'))
            ->orderBy('name')
            ->get(['id', 'lga_id', 'name']);

        $constituencies = DB::table('constituencies')
            ->where('state_id', $stateId)
            ->where('is_active', true)
            ->orderBy('name')
            ->get(['id', 'election_id', 'code', 'name']);

        return response()->json([
            'data' => [
                'state' => $state,
                'election_types' => $electionTypes,
                'constituencies' => $constituencies,
                'lgas' => $lgaModels,
                'wards' => $wards,
            ],
        ]);
    }

    /**
     * POST /state-elections/register
     *
     * Accepts a single election or a bulk `items[]` payload. Bulk is
     * all-or-nothing in one transaction, with per-item error mapping.
     */
    public function register(Request $request)
    {
        $admin = $this->electionManager($request);
        $stateId = $this->activeStateId($admin);

        $payload = $request->all();
        $bulk = array_key_exists('items', $payload);
        $items = $this->extractItems($payload);

        $errors = [];
        $prepared = [];

        foreach ($items as $index => $item) {
            $attributes = $this->prepareItem($item, $admin, $stateId, $bulk, (int) $index, $errors);
            if ($attributes !== null) {
                $prepared[] = $attributes;
            }
        }

        if ($errors !== []) {
            throw ValidationException::withMessages($errors);
        }

        $ids = DB::transaction(function () use ($prepared) {
            $ids = [];
            foreach ($prepared as $attributes) {
                $ids[] = DB::table('election_schedules')->insertGetId($attributes);
            }

            return $ids;
        });

        ActivityLog::record('election.registered', 'election_schedule', (string) implode(',', $ids), [], [
            'state_id' => $stateId,
            'count' => count($ids),
        ]);

        $data = $this->scheduleQuery()
            ->whereIn('s.id', $ids)
            ->orderBy('s.starts_at')
            ->get($this->rowColumns());

        return response()->json([
            'message' => count($ids) === 1 ? 'Election created.' : count($ids).' elections created.',
            'data' => $data,
        ], 201);
    }

    /** GET /state-elections/registrations */
    public function index(Request $request)
    {
        $admin = $this->stateAdmin($request);
        $stateId = $this->activeStateId($admin);

        $rows = $this->scheduleQuery()
            ->where('s.state_id', $stateId)
            ->orderByDesc('s.starts_at')
            ->limit(200)
            ->get($this->rowColumns());

        return response()->json(['data' => $rows]);
    }

    /** PATCH /state-elections/registrations/{id} */
    public function update(Request $request, int $id)
    {
        $admin = $this->electionManager($request);
        $stateId = $this->activeStateId($admin);
        $schedule = $this->resolveManageableSchedule($stateId, $id);

        $data = $request->validate([
            'title' => ['sometimes', 'required', 'string', 'max:255'],
            'starts_at' => ['sometimes', 'required', 'date'],
            'ends_at' => ['sometimes', 'required', 'date'],
            'accreditation_starts_at' => ['sometimes', 'nullable', 'date'],
            'status' => ['sometimes', 'required', 'in:scheduled,active,postponed,cancelled'],
        ]);

        $errors = [];
        $startsAt = Carbon::parse($data['starts_at'] ?? $schedule->starts_at);
        $endsAt = Carbon::parse($data['ends_at'] ?? $schedule->ends_at);

        if ($endsAt->lessThanOrEqualTo($startsAt)) {
            $errors['ends_at'] = 'The end time must be after the start time.';
        }

        $accreditation = array_key_exists('accreditation_starts_at', $data)
            ? ($data['accreditation_starts_at'] !== null ? Carbon::parse($data['accreditation_starts_at']) : null)
            : ($schedule->accreditation_starts_at !== null ? Carbon::parse($schedule->accreditation_starts_at) : null);

        if ($accreditation !== null && $accreditation->greaterThan($startsAt)) {
            $errors['accreditation_starts_at'] = 'Accreditation must start at or before polling starts.';
        }

        if ($errors !== []) {
            throw ValidationException::withMessages($errors);
        }

        $update = $data;
        $update['updated_at'] = now();
        DB::table('election_schedules')->where('id', $id)->update($update);

        ActivityLog::record('election.updated', 'election_schedule', (string) $id, [], $data);

        return response()->json([
            'message' => 'Election updated.',
            'data' => $this->scheduleQuery()
                ->where('s.id', $id)
                ->first($this->rowColumns()),
        ]);
    }

    /** DELETE /state-elections/registrations/{id} */
    public function destroy(Request $request, int $id)
    {
        $admin = $this->electionManager($request);
        $stateId = $this->activeStateId($admin);
        $this->resolveManageableSchedule($stateId, $id);

        // Downstream records (assignments, contestants, submissions, incidents,
        // notifications) reference the schedule with RESTRICT semantics; refuse
        // rather than break them.
        foreach (['observer_assignments', 'contestant_registrations', 'polling_unit_submissions', 'incidents', 'tenant_notifications', 'election_schedule_amendments', 'tenant_operational_schedules'] as $table) {
            if (Schema::hasTable($table)
                && Schema::hasColumn($table, 'election_schedule_id')
                && DB::table($table)->where('election_schedule_id', $id)->exists()) {
                abort(409, 'This election has linked records (assignments, contestants, incidents or notifications) and cannot be deleted.');
            }
        }

        DB::table('election_schedules')->where('id', $id)->delete();

        ActivityLog::record('election.registration_deleted', 'election_schedule', (string) $id);

        return response()->json(['message' => 'Election deleted.']);
    }

    /** Base query joining a schedule with its election and geography labels. */
    private function scheduleQuery()
    {
        return DB::table('election_schedules as s')
            ->join('elections as e', 'e.id', '=', 's.election_id')
            ->leftJoin('constituencies as c', 'c.id', '=', 's.constituency_id')
            ->leftJoin('lgas as l', 'l.id', '=', 's.lga_id')
            ->leftJoin('wards as w', 'w.id', '=', 's.ward_id');
    }

    /**
     * The schedule columns returned to the state admin. Deliberately excludes
     * `registration_source`, `set_by` and `registered_by`: no platform concept
     * is ever rendered to a state admin (plan §6.3).
     */
    private function rowColumns(): array
    {
        return [
            's.id', 's.election_id', 's.state_id', 's.title', 's.starts_at', 's.ends_at',
            's.accreditation_starts_at', 's.status', 's.constituency_id', 's.lga_id', 's.ward_id',
            'e.name as election_name', 'e.type as election_type', 'e.scope',
            'c.name as constituency_name', 'l.name as lga_name', 'w.name as ward_name',
        ];
    }

    /** @return array<int, array<string, mixed>> */
    private function extractItems(array $payload): array
    {
        if (! array_key_exists('items', $payload)) {
            return [$payload];
        }

        if (! is_array($payload['items']) || $payload['items'] === []) {
            throw ValidationException::withMessages(['items' => ['Provide at least one election to register.']]);
        }

        foreach ($payload['items'] as $index => $item) {
            if (! is_array($item)) {
                throw ValidationException::withMessages(["items.{$index}" => ['Each election must be an object.']]);
            }
        }

        return array_values($payload['items']);
    }

    /**
     * Validate one election and return the insert-ready attributes, or null
     * when it fails validation (errors are accumulated into $errors).
     */
    private function prepareItem(array $item, User $admin, int $stateId, bool $bulk, int $index, array &$errors): ?array
    {
        $prefix = $bulk ? "items.{$index}." : '';

        $validator = Validator::make($item, [
            'election_id' => ['required', 'integer'],
            'title' => ['required', 'string', 'max:255'],
            'starts_at' => ['required', 'date'],
            'ends_at' => ['required', 'date'],
            'accreditation_starts_at' => ['nullable', 'date'],
            'constituency_id' => ['nullable', 'integer'],
            'lga_id' => ['nullable', 'integer'],
            'ward_id' => ['nullable', 'integer'],
            'status' => ['nullable', 'in:scheduled,active'],
        ]);

        if ($validator->fails()) {
            foreach ($validator->errors()->messages() as $field => $messages) {
                foreach ($messages as $message) {
                    $errors[$prefix.$field] = $message;
                }
            }

            return null;
        }

        $data = $validator->validated();

        $election = DB::table('elections')
            ->where('id', $data['election_id'])
            ->first(['id', 'type', 'scope', 'is_active']);

        if (! $election || ! $election->is_active) {
            $errors[$prefix.'election_id'] = 'Select an available election.';

            return null;
        }

        if (! in_array($election->type, self::ENTITLED_TYPES, true)) {
            $errors[$prefix.'election_id'] = 'This election type is not available for your state.';

            return null;
        }

        $startsAt = Carbon::parse($data['starts_at']);
        $endsAt = Carbon::parse($data['ends_at']);

        if ($startsAt->lessThanOrEqualTo(now())) {
            $errors[$prefix.'starts_at'] = 'The start time must be in the future.';
        }
        if ($endsAt->lessThanOrEqualTo($startsAt)) {
            $errors[$prefix.'ends_at'] = 'The end time must be after the start time.';
        }
        if (! empty($data['accreditation_starts_at']) && Carbon::parse($data['accreditation_starts_at'])->greaterThan($startsAt)) {
            $errors[$prefix.'accreditation_starts_at'] = 'Accreditation must start at or before polling starts.';
        }

        $constituencyId = isset($data['constituency_id']) ? (int) $data['constituency_id'] : null;
        $lgaId = isset($data['lga_id']) ? (int) $data['lga_id'] : null;
        $wardId = isset($data['ward_id']) ? (int) $data['ward_id'] : null;

        $constituenciesAvailable = false;
        if ((self::TYPE_GEOGRAPHY[$election->type] ?? 'none') === 'constituency_or_lga') {
            $constituenciesAvailable = DB::table('constituencies')
                ->where('state_id', $stateId)
                ->where('election_id', $election->id)
                ->where('is_active', true)
                ->exists();
        }

        if ($constituencyId !== null) {
            $valid = DB::table('constituencies')
                ->where('id', $constituencyId)
                ->where('state_id', $stateId)
                ->where('election_id', $election->id)
                ->where('is_active', true)
                ->exists();

            if (! $valid) {
                $errors[$prefix.'constituency_id'] = 'Select a constituency that belongs to this election and state.';
            }
        }

        if ($lgaId !== null) {
            $lgaExists = DB::table('lgas')->where('id', $lgaId)->where('state_id', $stateId)->exists();
            if (! $lgaExists) {
                $errors[$prefix.'lga_id'] = 'Select an LGA within your state.';
            } else {
                $assigned = $this->assignedLgaIds($admin, $stateId);
                if ($assigned !== null && ! in_array($lgaId, $assigned, true)) {
                    $errors[$prefix.'lga_id'] = 'This LGA is outside your jurisdiction.';
                }
            }
        }

        if ($wardId !== null) {
            if ($lgaId === null) {
                $errors[$prefix.'ward_id'] = 'Select the LGA for this ward.';
            } elseif (! DB::table('wards')->where('id', $wardId)->where('lga_id', $lgaId)->exists()) {
                $errors[$prefix.'ward_id'] = 'Select a ward that belongs to the selected LGA.';
            }
        }

        [$required, $allowed] = $this->anchorRules($election->type, $constituenciesAvailable);

        if ($required['constituency'] && $constituencyId === null) {
            $errors[$prefix.'constituency_id'] = 'Select the constituency for this election.';
        }
        if ($required['lga'] && $lgaId === null) {
            $errors[$prefix.'lga_id'] = 'Select the LGA for this election.';
        }
        if ($required['ward'] && $wardId === null) {
            $errors[$prefix.'ward_id'] = 'Select the ward for this election.';
        }

        if (! $allowed['constituency'] && $constituencyId !== null) {
            $errors[$prefix.'constituency_id'] = 'This election is not constituency-based.';
        }
        if (! $allowed['lga'] && $lgaId !== null) {
            $errors[$prefix.'lga_id'] = 'This election is not anchored to an LGA.';
        }
        if (! $allowed['ward'] && $wardId !== null) {
            $errors[$prefix.'ward_id'] = 'This election is not anchored to a ward.';
        }

        $duplicate = DB::table('election_schedules')
            ->where('election_id', $election->id)
            ->where('state_id', $stateId);
        $constituencyId === null ? $duplicate->whereNull('constituency_id') : $duplicate->where('constituency_id', $constituencyId);
        $lgaId === null ? $duplicate->whereNull('lga_id') : $duplicate->where('lga_id', $lgaId);
        $wardId === null ? $duplicate->whereNull('ward_id') : $duplicate->where('ward_id', $wardId);

        if ($duplicate->exists()) {
            $errors[$prefix.'election_id'] = 'An election for this location already exists.';
        }

        if (array_intersect_key($errors, array_flip(array_map(fn ($key) => $prefix.$key, ['election_id', 'starts_at', 'ends_at', 'accreditation_starts_at', 'constituency_id', 'lga_id', 'ward_id']))) !== []) {
            return null;
        }

        return [
            'election_id' => (int) $election->id,
            'state_id' => $stateId,
            'constituency_id' => $constituencyId,
            'lga_id' => $lgaId,
            'ward_id' => $wardId,
            'title' => $data['title'],
            'starts_at' => $data['starts_at'],
            'ends_at' => $data['ends_at'],
            'accreditation_starts_at' => $data['accreditation_starts_at'] ?? null,
            'status' => $data['status'] ?? 'scheduled',
            'registration_source' => 'state_master_admin',
            'set_by' => $admin->id,
            'registered_by' => $admin->id,
            'created_at' => now(),
            'updated_at' => now(),
        ];
    }

    /**
     * Which geography anchors an election requires and which it permits.
     *
     * @return array{0: array{constituency:bool,lga:bool,ward:bool}, 1: array{constituency:bool,lga:bool,ward:bool}}
     */
    private function anchorRules(string $type, bool $constituenciesAvailable): array
    {
        $none = ['constituency' => false, 'lga' => false, 'ward' => false];

        return match ($type) {
            'senate', 'house_of_reps' => [
                ['constituency' => true, 'lga' => false, 'ward' => false],
                ['constituency' => true, 'lga' => false, 'ward' => false],
            ],
            'state_assembly' => $constituenciesAvailable
                ? [['constituency' => true, 'lga' => false, 'ward' => false], ['constituency' => true, 'lga' => false, 'ward' => false]]
                : [['constituency' => false, 'lga' => true, 'ward' => false], ['constituency' => false, 'lga' => true, 'ward' => true]],
            'chairmanship' => [
                ['constituency' => false, 'lga' => true, 'ward' => false],
                ['constituency' => false, 'lga' => true, 'ward' => false],
            ],
            'councillor' => [
                ['constituency' => false, 'lga' => true, 'ward' => true],
                ['constituency' => false, 'lga' => true, 'ward' => true],
            ],
            default => [$none, $none],
        };
    }

    /**
     * Fetch a schedule the admin may manage: it must belong to the active state
     * and be a state-admin registration (never a platform schedule).
     */
    private function resolveManageableSchedule(int $stateId, int $id): object
    {
        $schedule = DB::table('election_schedules')
            ->where('id', $id)
            ->where('state_id', $stateId)
            ->where('registration_source', 'state_master_admin')
            ->first(['id', 'starts_at', 'ends_at', 'accreditation_starts_at']);

        abort_unless($schedule, 404, 'This election is not available for your state.');

        return $schedule;
    }
}
