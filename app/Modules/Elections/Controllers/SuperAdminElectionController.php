<?php

namespace App\Modules\Elections\Controllers;

use App\Http\Controllers\Controller;
use App\Events\ElectionScheduleSet;
use App\Models\User;
use App\Modules\Assignments\Models\AdminLgaAssignment;
use App\Modules\Elections\Models\StateAdminInvitation;
use App\Modules\ReferenceData\Models\Lga;
use App\Modules\ReferenceData\Models\State;
use App\Notifications\StateAdminInvitationNotification;
use App\Services\UserCodeGenerator;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class SuperAdminElectionController extends Controller
{
    private function requireSuperAdmin(User $user): void
    {
        abort_unless(
            $user->role_type === 'cybernet_superadmin' || $user->hasRole('cybernet_superadmin'),
            403,
            'Only platform administrators can manage election schedules and state-admin invitations.'
        );
    }

    public function catalog(Request $request)
    {
        $this->requireSuperAdmin($request->user());

        return response()->json([
            'data' => DB::table('elections')
                ->where('is_active', true)
                ->orderBy('name')
                ->get(['id', 'name', 'type', 'scope', 'description']),
        ]);
    }

    public function schedules(Request $request)
    {
        $this->requireSuperAdmin($request->user());

        $schedules = DB::table('election_schedules as schedule')
            ->join('elections', 'elections.id', '=', 'schedule.election_id')
            ->leftJoin('states', 'states.id', '=', 'schedule.state_id')
            ->leftJoin('users as creator', 'creator.id', '=', 'schedule.set_by')
            ->orderByDesc('schedule.starts_at')
            ->limit(100)
            ->get([
                'schedule.id',
                'schedule.election_id',
                'schedule.state_id',
                'schedule.title',
                'schedule.starts_at',
                'schedule.ends_at',
                'schedule.accreditation_starts_at',
                'schedule.status',
                'elections.name as election_name',
                'elections.type as election_type',
                'elections.scope',
                'states.name as state_name',
                'creator.name as created_by_name',
            ]);

        return response()->json(['data' => $schedules]);
    }

    public function storeSchedule(Request $request)
    {
        $admin = $request->user();
        $this->requireSuperAdmin($admin);

        $data = $request->validate([
            'election_id' => ['required', 'integer', 'exists:elections,id'],
            'state_id' => ['nullable', 'integer', 'exists:states,id'],
            'title' => ['required', 'string', 'max:255'],
            'starts_at' => ['required', 'date', 'after:now'],
            'ends_at' => ['required', 'date', 'after:starts_at'],
            'accreditation_starts_at' => ['nullable', 'date', 'before_or_equal:starts_at'],
        ], [
            'accreditation_starts_at.before_or_equal' => 'Accreditation must start at or before polling starts.',
        ]);

        $election = DB::table('elections')
            ->where('id', $data['election_id'])
            ->where('is_active', true)
            ->first(['id', 'scope']);

        if (! $election) {
            throw ValidationException::withMessages([
                'election_id' => ['Select an active election type.'],
            ]);
        }

        if ($election->scope === 'national' && ! empty($data['state_id'])) {
            throw ValidationException::withMessages([
                'state_id' => ['National elections must not be assigned to an individual state.'],
            ]);
        }

        if ($election->scope === 'state' && empty($data['state_id'])) {
            throw ValidationException::withMessages([
                'state_id' => ['Select a state for this election schedule.'],
            ]);
        }

        $id = DB::transaction(function () use ($admin, $data) {
            DB::table('elections')
                ->where('id', $data['election_id'])
                ->lockForUpdate()
                ->first();

            $scheduleExists = DB::table('election_schedules')
                ->where('election_id', $data['election_id'])
                ->where('state_id', $data['state_id'] ?? null)
                ->exists();

            if ($scheduleExists) {
                throw ValidationException::withMessages([
                    'election_id' => ['A schedule already exists for this election and jurisdiction; duplicate schedules are not permitted.'],
                ]);
            }

            return DB::table('election_schedules')->insertGetId([
                'election_id' => $data['election_id'],
                'state_id' => $data['state_id'] ?? null,
                'title' => $data['title'],
                'starts_at' => $data['starts_at'],
                'ends_at' => $data['ends_at'],
                'accreditation_starts_at' => $data['accreditation_starts_at'] ?? null,
                'status' => 'scheduled',
                'set_by' => $admin->id,
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        });

        ElectionScheduleSet::dispatch($id, $data['state_id'] ?? null, $admin->id);

        return response()->json([
            'message' => 'Election schedule created.',
            'data' => DB::table('election_schedules as schedule')
                ->join('elections', 'elections.id', '=', 'schedule.election_id')
                ->leftJoin('states', 'states.id', '=', 'schedule.state_id')
                ->where('schedule.id', $id)
                ->first([
                    'schedule.id',
                    'schedule.election_id',
                    'schedule.state_id',
                    'schedule.title',
                    'schedule.starts_at',
                    'schedule.ends_at',
                    'schedule.accreditation_starts_at',
                    'schedule.status',
                    'elections.name as election_name',
                    'elections.type as election_type',
                    'elections.scope',
                    'states.name as state_name',
                ]),
        ], 201);
    }

    public function options(Request $request)
    {
        $this->requireSuperAdmin($request->user());
        $data = $request->validate([
            'state_id' => ['nullable', 'integer', 'exists:states,id'],
        ]);

        $states = State::query()->orderBy('name')->get(['id', 'name', 'iso_code']);
        $tenants = collect();
        $lgas = collect();

        if (! empty($data['state_id'])) {
            $tenants = DB::table('tenants')
                ->join('organisations', 'organisations.id', '=', 'tenants.organisation_id')
                ->where('tenants.state_id', $data['state_id'])
                ->where('tenants.scope', 'state')
                ->whereIn('tenants.status', ['active', 'pending_payment'])
                ->where('organisations.status', 'active')
                ->orderBy('organisations.name')
                ->get([
                    'tenants.id',
                    'tenants.name',
                    'tenants.organisation_id',
                    'organisations.name as organisation_name',
                    'tenants.status',
                ]);
            $lgas = Lga::query()
                ->where('state_id', $data['state_id'])
                ->orderBy('name')
                ->get(['id', 'name']);
        }

        return response()->json(['data' => compact('states', 'tenants', 'lgas')]);
    }

    public function storeOrganisationDeployment(Request $request)
    {
        $admin = $request->user();
        $this->requireSuperAdmin($admin);
        $data = $request->validate([
            'name' => ['required', 'string', 'max:255'],
            'short_code' => ['required', 'string', 'max:10', 'regex:/^[A-Za-z0-9_-]+$/', 'unique:organisations,short_code'],
            'type' => ['required', 'in:political_party,neutral'],
            'neutral_category' => ['nullable', 'required_if:type,neutral', 'in:civic_organisation,government,individual_sponsor,other'],
            'registration_ref' => ['nullable', 'string', 'max:100'],
            'state_id' => ['required', 'integer', 'exists:states,id'],
            'election_schedule_id' => ['required', 'integer', 'exists:election_schedules,id'],
        ]);

        $schedule = DB::table('election_schedules as s')
            ->join('elections as e', 'e.id', '=', 's.election_id')
            ->where('s.id', $data['election_schedule_id'])
            ->whereIn('s.status', ['scheduled', 'active'])
            ->first(['s.id', 's.state_id', 's.title', 's.ends_at', 'e.type as election_type']);
        abort_unless($schedule, 422, 'Choose a scheduled election before creating an organization deployment.');
        if ($schedule->state_id !== null && (int) $schedule->state_id !== (int) $data['state_id']) {
            throw ValidationException::withMessages(['state_id' => ['Choose the state attached to this election schedule.']]);
        }

        $shortCode = Str::upper($data['short_code']);
        $state = State::query()->findOrFail($data['state_id']);
        $tenantId = DB::transaction(function () use ($admin, $data, $schedule, $shortCode, $state) {
            $organisationId = DB::table('organisations')->insertGetId([
                'uuid' => (string) Str::uuid(),
                'name' => trim($data['name']),
                'short_code' => $shortCode,
                'type' => $data['type'],
                'neutral_category' => $data['type'] === 'neutral' ? $data['neutral_category'] : null,
                'registration_ref' => $data['registration_ref'] ?? null,
                'status' => 'active',
                'created_by' => $admin->id,
                'created_at' => now(),
                'updated_at' => now(),
            ]);

            $tenantName = $shortCode.' · '.$state->name;
            $tenantId = DB::table('tenants')->insertGetId([
                'uuid' => (string) Str::uuid(),
                'organisation_id' => $organisationId,
                'scope' => 'state',
                'state_id' => $state->id,
                'name' => $tenantName,
                'slug' => Str::slug($shortCode.'-'.$state->iso_code.'-'.Str::random(6)),
                'code' => Str::upper($shortCode.'-'.$state->iso_code),
                'status' => 'pending_payment',
                'created_by' => $admin->id,
                'created_at' => now(),
                'updated_at' => now(),
            ]);

            DB::table('tenant_states')->insert([
                'tenant_id' => $tenantId,
                'state_id' => $state->id,
                'created_at' => now(),
                'updated_at' => now(),
            ]);
            DB::table('tenant_election_types')->insert([
                'tenant_id' => $tenantId,
                'election_type' => $schedule->election_type,
                'created_at' => now(),
                'updated_at' => now(),
            ]);

            $fee = DB::table('platform_settings')->where('key', 'standard_state_licence_fee')->value('value') ?? '8000000.00';
            DB::table('tenant_licences')->insert([
                'tenant_id' => $tenantId,
                'election_period' => $schedule->title,
                'fee_basis' => 'standard_state',
                'licence_fee' => $fee,
                'currency' => 'NGN',
                'status' => 'pending',
                'valid_from' => now(),
                'valid_to' => $schedule->ends_at,
                'created_by' => $admin->id,
                'created_at' => now(),
                'updated_at' => now(),
            ]);

            return $tenantId;
        });

        $deployment = DB::table('tenants as t')
            ->join('organisations as o', 'o.id', '=', 't.organisation_id')
            ->where('t.id', $tenantId)
            ->first(['t.id', 't.name', 't.organisation_id', 't.status', 'o.name as organisation_name']);

        return response()->json(['data' => $deployment], 201);
    }

    public function invitations(Request $request)
    {
        $this->requireSuperAdmin($request->user());

        $filters = $request->validate([
            'election_schedule_id' => ['nullable', 'integer', 'exists:election_schedules,id'],
        ]);

        $query = DB::table('state_admin_invitations as invitation')
            ->join('users', 'users.id', '=', 'invitation.user_id')
            ->join('states', 'states.id', '=', 'invitation.state_id')
            ->join('lgas', 'lgas.id', '=', 'invitation.lga_id')
            ->join('tenants', 'tenants.id', '=', 'invitation.tenant_id')
            ->leftJoin('election_schedules', 'election_schedules.id', '=', 'invitation.election_schedule_id')
            ->orderByDesc('invitation.created_at')
            ->limit(100);

        if (! empty($filters['election_schedule_id'])) {
            $query->where('invitation.election_schedule_id', $filters['election_schedule_id']);
        }

        $invitations = $query->get([
            'invitation.id',
            'invitation.user_id',
            'invitation.name',
            'invitation.email',
            'invitation.status',
            'invitation.delivery_status',
            'invitation.delivery_error',
            'invitation.expires_at',
            'invitation.accepted_at',
            'invitation.created_at',
            'invitation.election_schedule_id',
            'users.status as user_status',
            'users.user_code',
            'users.must_change_password',
            'users.email_verified_at',
            'states.name as state_name',
            'lgas.name as lga_name',
            'tenants.name as tenant_name',
            'election_schedules.title as election_schedule_title',
        ])
            ->map(function ($invitation) {
                $invitation->is_expired = $invitation->status === 'pending'
                    && now()->greaterThan($invitation->expires_at);
                $invitation->email_verified = $invitation->email_verified_at !== null;
                $invitation->must_change_password = (bool) $invitation->must_change_password;

                return $invitation;
            });

        return response()->json(['data' => $invitations]);
    }

    public function storeInvitation(Request $request)
    {
        $admin = $request->user();
        $this->requireSuperAdmin($admin);
        $request->merge(['email' => Str::lower(trim((string) $request->input('email')))]);

        $data = $request->validate([
            'name' => ['required', 'string', 'max:255'],
            'email' => ['required', 'email', 'max:255', 'unique:users,email'],
            'state_id' => ['required', 'integer', 'exists:states,id'],
            'tenant_id' => ['required', 'integer', 'exists:tenants,id'],
            'lga_id' => ['required', 'integer', 'exists:lgas,id'],
            'election_schedule_id' => ['nullable', 'integer', 'exists:election_schedules,id'],
        ]);

        $tenant = DB::table('tenants')
            ->join('organisations', 'organisations.id', '=', 'tenants.organisation_id')
            ->where('tenants.id', $data['tenant_id'])
            ->where('tenants.state_id', $data['state_id'])
            ->where('tenants.scope', 'state')
            ->whereIn('tenants.status', ['active', 'pending_payment'])
            ->where('organisations.status', 'active')
            ->first(['tenants.id', 'tenants.organisation_id', 'tenants.state_id', 'organisations.short_code']);

        if (! $tenant) {
            throw ValidationException::withMessages([
                'tenant_id' => ['Select an organization deployment available for setup in the selected state.'],
            ]);
        }

        $lga = Lga::query()->whereKey($data['lga_id'])->where('state_id', $data['state_id'])->first();
        if (! $lga) {
            throw ValidationException::withMessages([
                'lga_id' => ['The selected LGA does not belong to the selected state.'],
            ]);
        }

        if (! empty($data['election_schedule_id'])) {
            $scheduleStateId = DB::table('election_schedules')
                ->where('id', $data['election_schedule_id'])
                ->value('state_id');
            if ($scheduleStateId !== null && (int) $scheduleStateId !== (int) $data['state_id']) {
                throw ValidationException::withMessages([
                    'state_id' => ['The selected state must match the election schedule.'],
                ]);
            }
        }

        $state = State::query()->findOrFail($data['state_id']);
        $stateCode = $state->iso_code;
        if (! $stateCode) {
            throw ValidationException::withMessages([
                'state_id' => ['The selected state has no configured state code.'],
            ]);
        }

        $plainToken = Str::random(64);
        $invitation = DB::transaction(function () use ($admin, $data, $tenant, $stateCode, $plainToken) {
            $user = new User;
            $user->forceFill([
                'name' => $data['name'],
                'email' => $data['email'],
                'password' => Hash::make(Str::random(48)),
                'state_id' => $data['state_id'],
                'lga_id' => $data['lga_id'],
                'status' => 'pending',
                'tenant_id' => $tenant->id,
                'organisation_id' => $tenant->organisation_id,
                'role_type' => 'state_admin',
                'user_code' => UserCodeGenerator::generate(
                    (int) $tenant->id,
                    $tenant->short_code,
                    $stateCode,
                    'state_admin'
                ),
                'created_by' => $admin->id,
            ])->save();

            setPermissionsTeamId((int) $tenant->id);
            try {
                $user->assignRole('state_admin');
            } finally {
                setPermissionsTeamId((int) ($admin->tenant_id ?? 0));
            }

            AdminLgaAssignment::query()->create([
                'tenant_id' => $tenant->id,
                'user_id' => $user->id,
                'lga_id' => $data['lga_id'],
                'assigned_by' => null,
                'platform_assigned_by' => $admin->id,
                'is_active' => true,
                'assigned_at' => now(),
            ]);

            return StateAdminInvitation::query()->create([
                'user_id' => $user->id,
                'tenant_id' => $tenant->id,
                'state_id' => $data['state_id'],
                'lga_id' => $data['lga_id'],
                'election_schedule_id' => $data['election_schedule_id'] ?? null,
                'invited_by' => $admin->id,
                'name' => $data['name'],
                'email' => $data['email'],
                'token_hash' => hash('sha256', $plainToken),
                'status' => 'pending',
                'delivery_status' => 'pending',
                'expires_at' => now()->addDays(7),
            ]);
        });

        return $this->deliverInvitation($invitation, $plainToken, $state->name, $lga->name, 201);
    }

    public function provisionStateAdmin(Request $request)
    {
        $admin = $request->user();
        $this->requireSuperAdmin($admin);
        $request->merge(['email' => Str::lower(trim((string) $request->input('email')))]);

        $data = $request->validate([
            'name' => ['required', 'string', 'max:255'],
            'email' => ['required', 'email', 'max:255'],
            'password' => ['required', 'string', 'min:8', 'max:255'],
            'state_id' => ['required', 'integer', 'exists:states,id'],
            'tenant_id' => ['required', 'integer', 'exists:tenants,id'],
            'lga_id' => ['required', 'integer', 'exists:lgas,id'],
            'election_schedule_id' => ['required', 'integer', 'exists:election_schedules,id'],
        ]);

        $tenant = DB::table('tenants')
            ->join('organisations', 'organisations.id', '=', 'tenants.organisation_id')
            ->where('tenants.id', $data['tenant_id'])
            ->where('tenants.state_id', $data['state_id'])
            ->where('tenants.scope', 'state')
            ->whereIn('tenants.status', ['active', 'pending_payment'])
            ->where('organisations.status', 'active')
            ->first(['tenants.id', 'tenants.organisation_id', 'tenants.state_id', 'organisations.short_code']);
        if (! $tenant) {
            throw ValidationException::withMessages(['tenant_id' => ['Select an organization deployment available for setup in the selected state.']]);
        }

        $state = State::query()->findOrFail($data['state_id']);
        if (! $state->iso_code) {
            throw ValidationException::withMessages(['state_id' => ['The selected state has no configured state code.']]);
        }
        $lga = Lga::query()->whereKey($data['lga_id'])->where('state_id', $data['state_id'])->first();
        if (! $lga) {
            throw ValidationException::withMessages(['lga_id' => ['The selected LGA does not belong to the selected state.']]);
        }
        $schedule = DB::table('election_schedules as s')
            ->join('elections as e', 'e.id', '=', 's.election_id')
            ->where('s.id', $data['election_schedule_id'])
            ->whereIn('s.status', ['scheduled', 'active'])
            ->first(['s.id', 's.state_id', 's.title', 'e.type as election_type']);
        if (! $schedule || ($schedule->state_id !== null && (int) $schedule->state_id !== (int) $data['state_id'])) {
            throw ValidationException::withMessages(['election_schedule_id' => ['Select a scheduled election for the chosen state.']]);
        }

        $account = DB::transaction(function () use ($admin, $data, $tenant, $state, $lga, $schedule) {
            $user = User::query()->where('email', $data['email'])->lockForUpdate()->first();
            $invitation = null;

            if ($user) {
                // An existing account may be assigned as the State Admin for this
                // deployment. Platform-wide administrators are protected so this
                // flow can never demote them to a state-scoped role.
                if (in_array($user->role_type, ['cybernet_superadmin', 'national_master_admin'], true)) {
                    throw ValidationException::withMessages(['email' => ['This email belongs to a platform administrator and cannot be reassigned as a State Admin.']]);
                }

                $invitation = StateAdminInvitation::query()->where('user_id', $user->id)->lockForUpdate()->first();

                $user->forceFill([
                    'name' => $data['name'],
                    'password' => Hash::make($data['password']),
                    'state_id' => $data['state_id'],
                    'lga_id' => $data['lga_id'],
                    'status' => 'active',
                    'must_change_password' => true,
                    'email_verified_at' => null,
                    'tenant_id' => $tenant->id,
                    'organisation_id' => $tenant->organisation_id,
                    'role_type' => 'state_admin',
                    'user_code' => $user->user_code ?: UserCodeGenerator::generate((int) $tenant->id, $tenant->short_code, $state->iso_code, 'state_admin'),
                ])->save();

                setPermissionsTeamId((int) $tenant->id);
                try {
                    $user->assignRole('state_admin');
                } finally {
                    setPermissionsTeamId((int) ($admin->tenant_id ?? 0));
                }

                if (! $invitation) {
                    $invitation = new StateAdminInvitation;
                    $invitation->user_id = $user->id;
                    $invitation->tenant_id = $tenant->id;
                    $invitation->invited_by = $admin->id;
                    $invitation->name = $data['name'];
                    $invitation->email = $data['email'];
                }
            } else {
                $user = new User;
                $user->forceFill([
                    'name' => $data['name'],
                    'email' => $data['email'],
                    'password' => Hash::make($data['password']),
                    'state_id' => $data['state_id'],
                    'lga_id' => $data['lga_id'],
                    'status' => 'active',
                    'must_change_password' => true,
                    'tenant_id' => $tenant->id,
                    'organisation_id' => $tenant->organisation_id,
                    'role_type' => 'state_admin',
                    'user_code' => UserCodeGenerator::generate((int) $tenant->id, $tenant->short_code, $state->iso_code, 'state_admin'),
                    'created_by' => $admin->id,
                ])->save();

                setPermissionsTeamId((int) $tenant->id);
                try {
                    $user->assignRole('state_admin');
                } finally {
                    setPermissionsTeamId((int) ($admin->tenant_id ?? 0));
                }

                $invitation = new StateAdminInvitation;
                $invitation->user_id = $user->id;
                $invitation->tenant_id = $tenant->id;
                $invitation->invited_by = $admin->id;
                $invitation->name = $data['name'];
                $invitation->email = $data['email'];
            }

            $invitation->forceFill([
                'tenant_id' => $tenant->id,
                'state_id' => $data['state_id'],
                'lga_id' => $data['lga_id'],
                'election_schedule_id' => $schedule->id,
                'token_hash' => null,
                'status' => 'accepted',
                'delivery_status' => 'bypassed',
                'delivery_error' => null,
                'expires_at' => now()->addDays(7),
                'accepted_at' => now(),
            ])->save();

            AdminLgaAssignment::query()->updateOrCreate(
                ['tenant_id' => $tenant->id, 'user_id' => $user->id],
                ['lga_id' => $lga->id, 'assigned_by' => null, 'platform_assigned_by' => $admin->id, 'is_active' => true, 'assigned_at' => now()]
            );

            return $user;
        });

        return response()->json([
            'message' => 'State Administrator account created. No email was sent.',
            'data' => [
                'id' => $account->id,
                'name' => $account->name,
                'email' => $account->email,
                'user_code' => $account->user_code,
                'role_type' => $account->role_type,
                'status' => $account->status,
                'state_name' => $state->name,
                'lga_name' => $lga->name,
                'tenant_name' => $tenant->short_code,
                'election_schedule_title' => $schedule->title,
                'email_verified' => false,
                'must_change_password' => true,
            ],
        ], 201);
    }

    public function resendInvitation(Request $request, int $id)
    {
        $admin = $request->user();
        $this->requireSuperAdmin($admin);
        $invitation = StateAdminInvitation::query()->findOrFail($id);

        if ($invitation->status !== 'pending' || $invitation->user()->value('status') !== 'pending') {
            abort(409, 'This invitation has already been accepted and cannot be resent.');
        }

        $plainToken = Str::random(64);
        $invitation->forceFill([
            'token_hash' => hash('sha256', $plainToken),
            'expires_at' => now()->addDays(7),
            'delivery_status' => 'pending',
            'delivery_error' => null,
        ])->save();

        $stateName = State::query()->whereKey($invitation->state_id)->value('name');
        $lgaName = Lga::query()->whereKey($invitation->lga_id)->value('name');

        return $this->deliverInvitation($invitation, $plainToken, $stateName, $lgaName);
    }

    private function deliverInvitation(
        StateAdminInvitation $invitation,
        string $plainToken,
        string $stateName,
        string $lgaName,
        int $statusCode = 200
    ) {
        $frontendUrl = rtrim((string) config('app.frontend_url'), '/');
        $acceptanceUrl = $frontendUrl.'/accept-state-admin-invitation?token='.urlencode($plainToken);

        if (in_array(config('mail.default'), ['log', 'array'], true)) {
            $invitation->forceFill([
                'delivery_status' => 'failed',
                'delivery_error' => 'Mail is configured for local logging only. Configure SMTP to deliver email.',
            ])->save();
        } else {
            try {
                Notification::route('mail', $invitation->email)->notify(
                    new StateAdminInvitationNotification(
                        $acceptanceUrl,
                        $invitation->name,
                        $stateName,
                        $lgaName,
                        $invitation->expires_at->toFormattedDateString()
                    )
                );
                $invitation->forceFill([
                    'delivery_status' => 'sent',
                    'delivery_error' => null,
                ])->save();
            } catch (\Throwable $exception) {
                Log::error('State administrator invitation email delivery failed.', [
                    'invitation_id' => $invitation->id,
                    'user_id' => $invitation->user_id,
                    'exception_class' => get_class($exception),
                ]);
                $invitation->forceFill([
                    'delivery_status' => 'failed',
                    'delivery_error' => 'Email delivery failed. Check backend mail configuration and logs.',
                ])->save();
            }
        }

        return response()->json([
            'message' => $invitation->delivery_status === 'sent'
                ? 'Invitation created and email sent.'
                : 'Invitation created, but the email could not be sent. Review mail configuration and retry delivery.',
            'data' => [
                'id' => $invitation->id,
                'name' => $invitation->name,
                'email' => $invitation->email,
                'delivery_status' => $invitation->delivery_status,
                'delivery_error' => $invitation->delivery_error,
                'expires_at' => $invitation->expires_at,
            ],
        ], $statusCode);
    }
}
