<?php

namespace App\Modules\ReferenceData\Controllers;

use App\Http\Controllers\Controller;
use App\Modules\Authorization\GeographicScope;
use App\Modules\ReferenceData\Models\PollingUnitSubmission;
use App\Modules\ReferenceData\Requests\StorePollingUnitSubmissionRequest;
use App\Modules\ReferenceData\Resources\PollingUnitSubmissionResource;
use App\Modules\ReferenceData\Services\PollingUnitSubmissionService;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;

class PollingUnitSubmissionController extends Controller
{
    public function __construct(private PollingUnitSubmissionService $service)
    {
    }

    public function index(Request $request)
    {
        $user = $request->user();
        abort_unless($user->can('polling-units.review'), 403, 'Missing polling-units.review permission.');
        $this->assertStateReviewer($user);

        $status = $request->query('status', PollingUnitSubmission::STATUS_PENDING);
        $request->validate(['status' => ['nullable', 'in:pending,approved,rejected']]);

        $query = $this->scopedReviewQuery($user);

        $submissions = $query
            ->where('status', $status)
            ->with(['submitter', 'pollingUnit.ward.lga', 'ward.lga', 'photos'])
            ->latest('captured_at')
            ->limit(200)
            ->get();

        return PollingUnitSubmissionResource::collection($submissions);
    }

    public function mine(Request $request)
    {
        $user = $request->user();
        abort_unless(
            $user->can('polling-units.submit')
            || $user->can('polling-units.review')
            || in_array($user->role_type, ['cybernet_superadmin', 'national_master_admin', 'state_master_admin', 'state_admin', 'observer', 'party_agent', 'lga_agent', 'ward_agent']),
            403,
            'Missing polling-units.submit permission.'
        );

        $query = PollingUnitSubmission::query()
            ->where('submitted_by', $user->id);

        if ($user->tenant_id !== null) {
            $query->where('tenant_id', $user->tenant_id);
        }

        $submissions = $query
            ->with(['pollingUnit.ward.lga', 'ward.lga', 'photos'])
            ->latest('captured_at')
            ->limit(100)
            ->get();

        return PollingUnitSubmissionResource::collection($submissions);
    }

    public function store(StorePollingUnitSubmissionRequest $request)
    {
        $submission = $this->service->submit(
            $request->user(),
            $request->safe()->except('photos'),
            $request->file('photos', [])
        );

        return (new PollingUnitSubmissionResource($submission->load(['pollingUnit.ward.lga', 'ward.lga', 'photos'])))
            ->additional(['message' => 'Location submitted for review.'])
            ->response()
            ->setStatusCode(201);
    }

    public function approve(Request $request, int $id)
    {
        $reviewer = $request->user();
        abort_unless($reviewer->can('polling-units.review'), 403, 'Missing polling-units.review permission.');

        $data = $request->validate([
            'pu_code'     => ['nullable', 'string', 'max:50'],
            'name'        => ['nullable', 'string', 'max:255'],
            'review_note' => ['nullable', 'string', 'max:500'],
        ]);

        $this->assertStateReviewer($reviewer);
        $submission = $this->scopedReviewQuery($reviewer)->findOrFail($id);
        $approved = $this->service->approve(
            $submission,
            $reviewer,
            $data['pu_code'] ?? null,
            $data['name'] ?? null,
            $data['review_note'] ?? null
        );

        return new PollingUnitSubmissionResource($approved->load(['submitter', 'pollingUnit.ward.lga', 'ward.lga', 'photos']));
    }

    public function reject(Request $request, int $id)
    {
        $reviewer = $request->user();
        abort_unless($reviewer->can('polling-units.review'), 403, 'Missing polling-units.review permission.');

        $data = $request->validate([
            'review_note' => ['required', 'string', 'max:500'],
        ]);

        $this->assertStateReviewer($reviewer);
        $submission = $this->scopedReviewQuery($reviewer)->findOrFail($id);
        $rejected = $this->service->reject($submission, $reviewer, $data['review_note']);

        return new PollingUnitSubmissionResource($rejected->load(['submitter', 'pollingUnit.ward.lga', 'ward.lga', 'photos']));
    }

    public function photo(Request $request, int $id, int $photoId)
    {
        $user = $request->user();
        $canReview = $user->can('polling-units.review');
        if ($canReview) {
            $this->assertStateReviewer($user);
            $submission = $this->scopedReviewQuery($user)->findOrFail($id);
        } else {
            $submission = PollingUnitSubmission::query()->where('tenant_id', $user->tenant_id)
                ->where('submitted_by', $user->id)->findOrFail($id);
        }

        $photo = $submission->photos()->findOrFail($photoId);
        $disk = Storage::disk(PollingUnitSubmissionService::PHOTO_DISK)->exists($photo->storage_path)
            ? PollingUnitSubmissionService::PHOTO_DISK
            : (config('filesystems.disks.private') && Storage::disk('private')->exists($photo->storage_path) ? 'private' : null);

        abort_unless($disk !== null, 404, 'Evidence photo not found.');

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
        $query = PollingUnitSubmission::query()
            ->where('tenant_id', $user->tenant_id)
            ->where(function ($scope) use ($user) {
                $scope->whereHas('pollingUnit.ward.lga', fn ($q) => $q->where('state_id', $user->state_id))
                    ->orWhereHas('ward.lga', fn ($q) => $q->where('state_id', $user->state_id));
            });

        if ($user->role_type === 'state_admin') {
            $lgaIds = app(GeographicScope::class)->assignedLgaIds($user) ?? collect();
            $query->where(function ($scope) use ($lgaIds) {
                $scope->whereHas('pollingUnit.ward', fn ($q) => $q->whereIn('lga_id', $lgaIds))
                    ->orWhereHas('ward', fn ($q) => $q->whereIn('lga_id', $lgaIds));
            });
        }

        return $query;
    }
}
