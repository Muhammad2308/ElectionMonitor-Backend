<?php

namespace App\Modules\Results\Controllers;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Modules\Assignments\Models\ObserverAssignment;
use App\Modules\Authorization\GeographicScope;
use App\Modules\ReferenceData\Models\Party;
use App\Modules\Results\Models\ElectionResult;
use App\Modules\Results\Requests\StoreElectionResultRequest;
use App\Modules\Results\Resources\ElectionResultResource;
use App\Modules\Results\Services\ElectionResultService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;

class ElectionResultController extends Controller
{
    public function __construct(private ElectionResultService $service)
    {
    }

    /**
     * Review list of EC08 results scoped to the reviewer's state, with the
     * accumulated totals across every verified result in scope.
     */
    public function index(Request $request)
    {
        $user = $request->user();
        abort_unless($user->can('results.review'), 403, 'Missing results.review permission.');
        $this->assertStateReviewer($user);

        $data = $request->validate([
            'status'               => ['nullable', 'in:pending,verified,rejected'],
            'election_schedule_id' => ['nullable', 'integer'],
        ]);

        $base = $this->scopedReviewQuery($user);

        $scheduleScoped = clone $base;
        if (!empty($data['election_schedule_id'])) {
            $scheduleScoped->where('election_schedule_id', $data['election_schedule_id']);
        }

        $filtered = clone $scheduleScoped;
        if (!empty($data['status'])) {
            $filtered->where('status', $data['status']);
        }

        $results = $filtered
            ->with(['submitter', 'pollingUnit.ward.lga', 'electionSchedule.election', 'photos', 'partyVotes.party'])
            ->latest('captured_at')
            ->limit(500)
            ->get();

        // Accumulated figures: only verified results feed the running totals.
        $totals = (clone $scheduleScoped)
            ->where('status', ElectionResult::STATUS_VERIFIED)
            ->selectRaw('
                COALESCE(SUM(accredited_voters), 0) as accredited_voters,
                COALESCE(SUM(total_valid_votes), 0) as total_valid_votes,
                COALESCE(SUM(rejected_ballots), 0) as rejected_ballots,
                COALESCE(SUM(total_votes_cast), 0) as total_votes_cast
            ')
            ->first();

        // Per-party tally over verified results only, within the reviewer's scope.
        $verifiedIds = (clone $scheduleScoped)
            ->where('status', ElectionResult::STATUS_VERIFIED)
            ->pluck('id');

        $partyTotals = DB::table('election_result_party_votes')
            ->join('parties', 'parties.id', '=', 'election_result_party_votes.party_id')
            ->whereIn('election_result_party_votes.election_result_id', $verifiedIds)
            ->groupBy('parties.id', 'parties.name', 'parties.short_code')
            ->orderBy('parties.short_code')
            ->get([
                'parties.id as party_id',
                'parties.name',
                'parties.short_code',
                DB::raw('COALESCE(SUM(election_result_party_votes.votes), 0) as votes'),
            ])
            ->map(fn ($row) => [
                'party_id'   => (int) $row->party_id,
                'name'       => $row->name,
                'short_code' => $row->short_code,
                'votes'      => (int) $row->votes,
            ])
            ->values();

        return ElectionResultResource::collection($results)->additional([
            'meta' => [
                'totals' => [
                    'accredited_voters' => (int) $totals->accredited_voters,
                    'total_valid_votes' => (int) $totals->total_valid_votes,
                    'rejected_ballots'  => (int) $totals->rejected_ballots,
                    'total_votes_cast'  => (int) $totals->total_votes_cast,
                ],
                'party_totals' => $partyTotals,
                'counts' => [
                    'total'    => (clone $scheduleScoped)->count(),
                    'pending'  => (clone $scheduleScoped)->where('status', ElectionResult::STATUS_PENDING)->count(),
                    'verified' => (clone $scheduleScoped)->where('status', ElectionResult::STATUS_VERIFIED)->count(),
                    'rejected' => (clone $scheduleScoped)->where('status', ElectionResult::STATUS_REJECTED)->count(),
                ],
            ],
        ]);
    }

    /**
     * Parties on the observer's assignment ballot (falls back to all active
     * parties when the schedule has not been curated yet).
     */
    public function ballot(Request $request)
    {
        $user = $request->user();
        $this->assertCanSubmit($user);

        $data = $request->validate([
            'assignment_id' => ['required', 'integer'],
        ]);

        $assignment = ObserverAssignment::query()
            ->where('observer_id', $user->id)
            ->where('status', 'accepted')
            ->when($user->tenant_id !== null, fn ($query) => $query->where('tenant_id', $user->tenant_id))
            ->find($data['assignment_id']);

        if ($assignment === null) {
            return response()->json([
                'data' => ['election_schedule_id' => null, 'parties' => []],
            ]);
        }

        return response()->json([
            'data' => [
                'election_schedule_id' => $assignment->election_schedule_id,
                'parties'              => $this->ballotParties($assignment->election_schedule_id),
            ],
        ]);
    }

    public function mine(Request $request)
    {
        $user = $request->user();
        $this->assertCanSubmit($user);

        $query = ElectionResult::query()->where('submitted_by', $user->id);
        if ($user->tenant_id !== null) {
            $query->where('tenant_id', $user->tenant_id);
        }

        $results = $query
            ->with(['pollingUnit.ward.lga', 'electionSchedule.election', 'photos', 'partyVotes.party'])
            ->latest('captured_at')
            ->limit(100)
            ->get();

        return ElectionResultResource::collection($results);
    }

    public function store(StoreElectionResultRequest $request)
    {
        $result = $this->service->submit(
            $request->user(),
            $request->safe()->except('photos'),
            $request->file('photos', [])
        );

        return (new ElectionResultResource($result->load(['pollingUnit.ward.lga', 'electionSchedule.election', 'photos', 'partyVotes.party'])))
            ->additional(['message' => 'EC08 result submitted for verification.'])
            ->response()
            ->setStatusCode(201);
    }

    public function verify(Request $request, int $id)
    {
        $reviewer = $request->user();
        abort_unless($reviewer->can('results.review'), 403, 'Missing results.review permission.');

        $data = $request->validate([
            'review_note' => ['nullable', 'string', 'max:500'],
        ]);

        $this->assertStateReviewer($reviewer);
        $result = $this->scopedReviewQuery($reviewer)->findOrFail($id);
        $verified = $this->service->verify($result, $reviewer, $data['review_note'] ?? null);

        return new ElectionResultResource($verified);
    }

    public function reject(Request $request, int $id)
    {
        $reviewer = $request->user();
        abort_unless($reviewer->can('results.review'), 403, 'Missing results.review permission.');

        $data = $request->validate([
            'review_note' => ['required', 'string', 'max:500'],
        ]);

        $this->assertStateReviewer($reviewer);
        $result = $this->scopedReviewQuery($reviewer)->findOrFail($id);
        $rejected = $this->service->reject($result, $reviewer, $data['review_note']);

        return new ElectionResultResource($rejected);
    }

    public function photo(Request $request, int $id, int $photoId)
    {
        $user = $request->user();
        $canReview = $user->can('results.review');
        if ($canReview) {
            $this->assertStateReviewer($user);
            $result = $this->scopedReviewQuery($user)->findOrFail($id);
        } else {
            $result = ElectionResult::query()->where('tenant_id', $user->tenant_id)
                ->where('submitted_by', $user->id)->findOrFail($id);
        }

        $photo = $result->photos()->findOrFail($photoId);
        $disk = Storage::disk(ElectionResultService::PHOTO_DISK)->exists($photo->storage_path)
            ? ElectionResultService::PHOTO_DISK
            : (config('filesystems.disks.private') && Storage::disk('private')->exists($photo->storage_path) ? 'private' : null);

        abort_unless($disk !== null, 404, 'Result photo not found.');

        return Storage::disk($disk)->response(
            $photo->storage_path,
            null,
            [
                'Content-Type'  => $photo->mime_type,
                'Cache-Control' => 'private, no-store',
            ]
        );
    }

    private function assertStateReviewer(User $user): void
    {
        abort_unless(in_array($user->role_type, ['state_admin', 'state_master_admin'], true)
            && $user->tenant_id !== null && $user->state_id !== null, 403, 'A state reviewer tenant is required.');
    }

    private function scopedReviewQuery(User $user)
    {
        $query = ElectionResult::query()
            ->where('tenant_id', $user->tenant_id)
            ->whereHas('pollingUnit.ward.lga', fn ($q) => $q->where('state_id', $user->state_id));

        if ($user->role_type === 'state_admin') {
            $lgaIds = app(GeographicScope::class)->assignedLgaIds($user) ?? collect();
            $query->whereHas('pollingUnit.ward', fn ($q) => $q->whereIn('lga_id', $lgaIds));
        }

        return $query;
    }

    private function assertCanSubmit(User $user): void
    {
        abort_unless(
            $user->can('results.submit')
            || $user->can('results.review')
            || in_array($user->role_type, ['cybernet_superadmin', 'national_master_admin', 'state_master_admin', 'state_admin', 'observer', 'party_agent', 'lga_agent', 'ward_agent'], true),
            403,
            'Missing results.submit permission.'
        );
    }

    /**
     * @return \Illuminate\Support\Collection<int, array{id: int, name: string, short_code: string}>
     */
    private function ballotParties(?int $scheduleId)
    {
        $query = Party::query()->where('is_active', true)->orderBy('short_code');

        if ($scheduleId !== null) {
            $ballotIds = DB::table('election_schedule_parties')
                ->where('election_schedule_id', $scheduleId)
                ->pluck('party_id');

            if ($ballotIds->isNotEmpty()) {
                $query->whereIn('id', $ballotIds->all());
            }
        }

        return $query->get(['id', 'name', 'short_code'])->map(fn ($party) => [
            'id'         => (int) $party->id,
            'name'       => $party->name,
            'short_code' => $party->short_code,
        ])->values();
    }
}
