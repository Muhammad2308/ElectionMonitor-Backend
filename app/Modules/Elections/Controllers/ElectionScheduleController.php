<?php

namespace App\Modules\Elections\Controllers;

use App\Http\Controllers\Controller;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class ElectionScheduleController extends Controller
{
    /**
     * Upcoming elections relevant to the caller: national elections plus those in
     * the caller's state. Soonest first. Past and cancelled elections are excluded.
     */
    public function upcoming(Request $request)
    {
        $user = $request->user();
        $stateId = $user->state_id;
        $statuses = $request->boolean('assignable')
            ? ['scheduled', 'active']
            : ['scheduled', 'active', 'postponed'];

        if ($user->tenant_id !== null) {
            $tenant = DB::table('tenants')->where('id', $user->tenant_id)->first();
            if (! $tenant || ! in_array($tenant->status, ['active', 'pending_payment'], true)) {
                return response()->json(['data' => []]);
            }

            if ($stateId === null) {
                if (($tenant->scope ?? null) !== 'national') {
                    return response()->json(['data' => []]);
                }
            } else {
                $coversState = (int) $tenant->state_id === (int) $stateId
                    || ($tenant->scope ?? null) === 'national'
                    || (\Illuminate\Support\Facades\Schema::hasTable('tenant_states')
                        && DB::table('tenant_states')
                            ->where('tenant_id', $tenant->id)
                            ->where('state_id', $stateId)
                            ->exists());

                if (! $coversState) {
                    return response()->json(['data' => []]);
                }
            }

            $allowedTypes = \Illuminate\Support\Facades\Schema::hasTable('tenant_election_types')
                ? DB::table('tenant_election_types')->where('tenant_id', $tenant->id)->pluck('election_type')->all()
                : [];
        } else {
            $tenant = null;
            $allowedTypes = [];
        }

        $query = DB::table('election_schedules as s')
            ->join('elections as e', 'e.id', '=', 's.election_id')
            ->leftJoin('states as st', 'st.id', '=', 's.state_id')
            ->where(function ($q) {
                $q->where('s.ends_at', '>=', now())
                    ->orWhere(function ($fallback) {
                        $fallback->whereNull('s.ends_at')->where('s.starts_at', '>=', now());
                    });
            })
            ->whereIn('s.status', $statuses)
            ->where(function ($q) use ($stateId, $tenant, $user) {
                if ($stateId === null) {
                    $q->whereNull('s.state_id');
                    return;
                }

                $q->where('s.state_id', $stateId);

                if ($user->tenant_id === null || ($tenant && ($tenant->scope ?? null) === 'national')) {
                    $q->orWhereNull('s.state_id');
                }
            });

        if (count($allowedTypes) > 0) {
            $query->whereIn('e.type', $allowedTypes);
        }

        $select = [
            's.id',
            's.state_id',
            's.title',
            's.starts_at',
            's.ends_at',
            's.accreditation_starts_at',
            's.status',
            'e.name as election_name',
            'e.type as election_type',
            'e.scope',
            'st.name as state_name',
        ];

        $rows = $query
            ->orderBy('s.starts_at')
            ->limit(20)
            ->get($select);

        if ($user->tenant_id !== null && $user->contestant_registration_id !== null) {
            $rows->each(function ($row) use ($user) {
                $row->contestant_registration_id = DB::table('contestant_registrations')
                    ->where('id', $user->contestant_registration_id)
                    ->where('tenant_id', $user->tenant_id)->where('state_id', $user->state_id)
                    ->where('election_schedule_id', $row->id)->where('status', 'active')
                    ->where('payment_status', 'confirmed')->value('id');
            });
        } else {
            $rows->each(fn ($row) => $row->contestant_registration_id = null);
        }

        return response()->json(['data' => $rows]);
    }

    /**
     * Recently concluded elections relevant to the caller: national elections plus
     * those in the caller's state. Most recent first. Powers the observer
     * dashboard "recently completed" overview so past polls stay visible.
     */
    public function history(Request $request)
    {
        $user = $request->user();
        $stateId = $user->state_id;

        if ($user->tenant_id !== null) {
            $tenant = DB::table('tenants')->where('id', $user->tenant_id)->first();
            if (! $tenant || ! in_array($tenant->status, ['active', 'pending_payment'], true)) {
                return response()->json(['data' => []]);
            }

            if ($stateId === null) {
                if (($tenant->scope ?? null) !== 'national') {
                    return response()->json(['data' => []]);
                }
            } else {
                $coversState = (int) $tenant->state_id === (int) $stateId
                    || ($tenant->scope ?? null) === 'national'
                    || (\Illuminate\Support\Facades\Schema::hasTable('tenant_states')
                        && DB::table('tenant_states')
                            ->where('tenant_id', $tenant->id)
                            ->where('state_id', $stateId)
                            ->exists());

                if (! $coversState) {
                    return response()->json(['data' => []]);
                }
            }

            $allowedTypes = \Illuminate\Support\Facades\Schema::hasTable('tenant_election_types')
                ? DB::table('tenant_election_types')->where('tenant_id', $tenant->id)->pluck('election_type')->all()
                : [];
        } else {
            $tenant = null;
            $allowedTypes = [];
        }

        $query = DB::table('election_schedules as s')
            ->join('elections as e', 'e.id', '=', 's.election_id')
            ->leftJoin('states as st', 'st.id', '=', 's.state_id')
            ->where(function ($q) {
                $q->whereIn('s.status', ['closed', 'cancelled'])
                    ->orWhere(function ($past) {
                        $past->whereNotNull('s.ends_at')->where('s.ends_at', '<', now());
                    });
            })
            ->where(function ($q) use ($stateId, $tenant, $user) {
                if ($stateId === null) {
                    $q->whereNull('s.state_id');
                    return;
                }

                $q->where('s.state_id', $stateId);

                if ($user->tenant_id === null || ($tenant && ($tenant->scope ?? null) === 'national')) {
                    $q->orWhereNull('s.state_id');
                }
            });

        if (count($allowedTypes) > 0) {
            $query->whereIn('e.type', $allowedTypes);
        }

        $rows = $query
            ->orderByDesc('s.starts_at')
            ->limit(10)
            ->get([
                's.id',
                's.state_id',
                's.title',
                's.starts_at',
                's.ends_at',
                's.accreditation_starts_at',
                's.status',
                'e.name as election_name',
                'e.type as election_type',
                'e.scope',
                'st.name as state_name',
            ]);

        $rows->each(fn ($row) => $row->contestant_registration_id = null);

        return response()->json(['data' => $rows]);
    }
}
