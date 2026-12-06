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

        $rows = DB::table('election_schedules as s')
            ->join('elections as e', 'e.id', '=', 's.election_id')
            ->leftJoin('states as st', 'st.id', '=', 's.state_id')
            ->where('s.starts_at', '>=', now())
            ->whereIn('s.status', ['scheduled', 'active', 'postponed'])
            ->where(function ($q) use ($stateId) {
                if ($stateId === null) {
                    $q->whereNull('s.state_id');
                } else {
                    $q->orWhere('s.state_id', $stateId);
                    $q->orWhereNull('s.state_id');
                }
            })
            ->when($user->tenant_id !== null, function ($query) use ($user) {
                $query->whereExists(function ($eligible) use ($user) {
                    $eligible->selectRaw('1')->from('contestant_registrations as cr')
                        ->whereColumn('cr.election_schedule_id', 's.id')
                        ->where('cr.tenant_id', $user->tenant_id)
                        ->where('cr.state_id', $user->state_id)
                        ->where('cr.status', 'active')
                        ->where('cr.payment_status', 'confirmed');
                });
            })
            ->orderBy('s.starts_at')
            ->limit(20)
            ->get([
                's.id',
                's.state_id',
                's.title',
                's.starts_at',
                's.accreditation_starts_at',
                's.status',
                'e.name as election_name',
                'e.type as election_type',
                'e.scope',
                'st.name as state_name',
            ]);

        if ($user->tenant_id !== null) {
            $rows->each(function ($row) use ($user) {
                $row->contestant_registration_id = DB::table('contestant_registrations')
                    ->where('tenant_id', $user->tenant_id)->where('state_id', $user->state_id)
                    ->where('election_schedule_id', $row->id)->where('status', 'active')
                    ->where('payment_status', 'confirmed')->value('id');
            });
        }

        return response()->json(['data' => $rows]);
    }
}
