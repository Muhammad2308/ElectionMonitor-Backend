<?php

namespace App\Modules\Elections\Controllers;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Modules\Elections\Models\ElectionSchedule;
use App\Modules\ReferenceData\Models\Party;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * Small ballot manager: curate which parties contest a given election schedule.
 * When a schedule has no rows, result capture falls back to all active parties.
 */
class ElectionBallotController extends Controller
{
    public function parties(Request $request)
    {
        $this->requireSuperAdmin($request->user());

        $parties = Party::query()
            ->orderBy('short_code')
            ->get(['id', 'name', 'short_code', 'is_active'])
            ->map(fn (Party $party) => [
                'id'         => $party->id,
                'name'       => $party->name,
                'short_code' => $party->short_code,
                'is_active'  => $party->is_active,
            ])
            ->values();

        return response()->json(['data' => $parties]);
    }

    public function show(Request $request, int $id)
    {
        $this->requireSuperAdmin($request->user());
        ElectionSchedule::query()->findOrFail($id);

        $partyIds = DB::table('election_schedule_parties')
            ->where('election_schedule_id', $id)
            ->pluck('party_id')
            ->map(fn ($partyId) => (int) $partyId)
            ->values();

        return response()->json([
            'data' => [
                'election_schedule_id' => $id,
                'party_ids'            => $partyIds,
            ],
        ]);
    }

    public function update(Request $request, int $id)
    {
        $this->requireSuperAdmin($request->user());
        ElectionSchedule::query()->findOrFail($id);

        $data = $request->validate([
            'party_ids'   => ['present', 'array'],
            'party_ids.*' => ['integer', 'exists:parties,id'],
        ]);

        $partyIds = array_values(array_unique(array_map('intval', $data['party_ids'])));

        DB::transaction(function () use ($id, $partyIds) {
            DB::table('election_schedule_parties')->where('election_schedule_id', $id)->delete();

            if ($partyIds !== []) {
                $rows = array_map(fn ($partyId) => [
                    'election_schedule_id' => $id,
                    'party_id'             => $partyId,
                    'created_at'           => now(),
                    'updated_at'           => now(),
                ], $partyIds);

                DB::table('election_schedule_parties')->insert($rows);
            }
        });

        return response()->json([
            'message' => 'Ballot updated.',
            'data'    => [
                'election_schedule_id' => $id,
                'party_ids'            => $partyIds,
            ],
        ]);
    }

    private function requireSuperAdmin(User $user): void
    {
        abort_unless($user->role_type === 'cybernet_superadmin', 403, 'Super administrator access is required.');
    }
}
