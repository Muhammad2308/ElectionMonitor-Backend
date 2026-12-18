<?php

namespace App\Modules\Results\Services;

use App\Models\User;
use App\Modules\Assignments\Models\ObserverAssignment;
use App\Modules\Inbox\Services\InboxService;
use App\Modules\ReferenceData\Models\PollingUnit;
use App\Modules\Results\Models\ElectionResult;
use App\Modules\Results\Models\ElectionResultPhoto;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;

class ElectionResultService
{
    // Private disk: evidence is only served through the authorised photo endpoint.
    public const PHOTO_DISK = 'local';

    private const PHOTO_EXTENSIONS = [
        'image/jpeg' => 'jpg',
        'image/png'  => 'png',
        'image/webp' => 'webp',
    ];

    /**
     * @param  list<UploadedFile>  $photos
     */
    public function submit(User $submitter, array $data, array $photos): ElectionResult
    {
        if ($submitter->tenant_id === null || $submitter->state_id === null || $submitter->status !== 'active') {
            throw ValidationException::withMessages([
                'assignment_id' => ['An active field operative in a registered state tenant is required.'],
            ]);
        }
        $tenantId = (int) $submitter->tenant_id;

        $assignment = ObserverAssignment::query()
            ->where('tenant_id', $tenantId)
            ->where('observer_id', $submitter->id)
            ->where('status', 'accepted')
            ->whereNotNull('election_schedule_id')
            ->find($data['assignment_id']);

        if ($assignment === null) {
            throw ValidationException::withMessages([
                'assignment_id' => ['Select an accepted assignment to upload a result for.'],
            ]);
        }

        $duplicate = ElectionResult::query()
            ->where('tenant_id', $tenantId)
            ->where('polling_unit_id', $assignment->polling_unit_id)
            ->where('election_schedule_id', $assignment->election_schedule_id)
            ->where('status', ElectionResult::STATUS_PENDING)
            ->exists();

        if ($duplicate) {
            throw new ConflictHttpException('A pending EC08 result already exists for this polling unit.');
        }

        /** @var list<string> $storedPaths */
        $storedPaths = [];

        try {
            return DB::transaction(function () use ($submitter, $tenantId, $assignment, $data, $photos, &$storedPaths) {
                $result = ElectionResult::create([
                    'uuid'                 => (string) Str::uuid(),
                    'tenant_id'            => $tenantId,
                    'submitted_by'         => $submitter->id,
                    'polling_unit_id'      => $assignment->polling_unit_id,
                    'assignment_id'        => $assignment->id,
                    'election_schedule_id' => $assignment->election_schedule_id,
                    'latitude'             => $data['latitude'] ?? null,
                    'longitude'            => $data['longitude'] ?? null,
                    'accuracy_m'           => $data['accuracy_m'] ?? null,
                    'captured_at'          => $data['captured_at'] ?? now(),
                    'status'               => ElectionResult::STATUS_PENDING,
                ]);

                foreach ($photos as $file) {
                    $path = $this->storePhoto($tenantId, $result->uuid, $file, $storedPaths);

                    ElectionResultPhoto::create([
                        'tenant_id'    => $tenantId,
                        'result_id'    => $result->id,
                        'storage_path' => $path,
                        'mime_type'    => $file->getMimeType(),
                        'size_bytes'   => $file->getSize(),
                        'sha256'       => hash_file('sha256', $file->getRealPath()),
                    ]);
                }

                $this->notifyReviewers($result, $submitter);

                return $result->load('photos');
            });
        } catch (\Throwable $e) {
            foreach ($storedPaths as $path) {
                Storage::disk(self::PHOTO_DISK)->delete($path);
            }
            throw $e;
        }
    }

    private function storePhoto(int $tenantId, string $resultUuid, UploadedFile $file, array &$storedPaths): string
    {
        $extension = self::PHOTO_EXTENSIONS[$file->getMimeType()] ?? 'bin';
        $directory = "election-result-evidence/{$tenantId}/{$resultUuid}";

        $path = Storage::disk(self::PHOTO_DISK)->putFileAs($directory, $file, Str::uuid() . '.' . $extension);
        $storedPaths[] = $path;

        return $path;
    }

    /**
     * Verify an upload and record the EC08 summary totals keyed by the reviewer.
     *
     * @param  array{accredited_voters?: int|null, total_valid_votes?: int|null, rejected_ballots?: int|null, total_votes_cast?: int|null}  $totals
     */
    public function verify(ElectionResult $result, User $reviewer, array $totals, ?string $reviewNote = null): ElectionResult
    {
        return DB::transaction(function () use ($result, $reviewer, $totals, $reviewNote) {
            $locked = ElectionResult::query()->lockForUpdate()->findOrFail($result->id);
            $this->assertPending($locked);

            $locked->status = ElectionResult::STATUS_VERIFIED;
            $locked->accredited_voters = $totals['accredited_voters'] ?? null;
            $locked->total_valid_votes = $totals['total_valid_votes'] ?? null;
            $locked->rejected_ballots = $totals['rejected_ballots'] ?? null;
            $locked->total_votes_cast = $totals['total_votes_cast'] ?? null;
            $locked->reviewed_by = $reviewer->id;
            $locked->reviewed_at = now();
            if ($reviewNote !== null && trim($reviewNote) !== '') {
                $locked->review_note = trim($reviewNote);
            }
            $locked->save();

            $this->notifySubmitter($locked, $reviewer, 'verified', null);

            return $locked->load(['submitter', 'pollingUnit.ward.lga', 'photos']);
        });
    }

    public function reject(ElectionResult $result, User $reviewer, string $note): ElectionResult
    {
        return DB::transaction(function () use ($result, $reviewer, $note) {
            $locked = ElectionResult::query()->lockForUpdate()->findOrFail($result->id);
            $this->assertPending($locked);

            $locked->status = ElectionResult::STATUS_REJECTED;
            $locked->reviewed_by = $reviewer->id;
            $locked->reviewed_at = now();
            $locked->review_note = $note;
            $locked->save();

            $this->notifySubmitter($locked, $reviewer, 'rejected', $note);

            return $locked->load(['submitter', 'pollingUnit.ward.lga', 'photos']);
        });
    }

    private function notifySubmitter(ElectionResult $result, User $reviewer, string $outcome, ?string $detail): void
    {
        $submitter = User::find($result->submitted_by);
        if ($submitter === null) {
            return;
        }

        $place = $result->pollingUnit?->name ?? 'your polling unit';

        app(InboxService::class)->notify(
            $submitter,
            $outcome === 'verified' ? 'EC08 result verified' : 'EC08 result needs re-upload',
            $outcome === 'verified'
                ? "The EC08 result for {$place} has been verified by {$reviewer->name}."
                : "The EC08 result for {$place} was rejected by {$reviewer->name}: {$detail}",
            ['type' => 'election_result_' . $outcome, 'result_id' => $result->id],
            $outcome === 'rejected' ? 'high' : 'normal'
        );
    }

    private function notifyReviewers(ElectionResult $result, User $submitter): void
    {
        $lgaId = PollingUnit::query()->whereKey($result->polling_unit_id)->with('ward')->first()?->ward?->lga_id;

        $reviewers = User::query()
            ->where('tenant_id', $submitter->tenant_id)
            ->where('state_id', $submitter->state_id)
            ->where('status', 'active')
            ->where(function ($roles) use ($lgaId, $submitter) {
                $roles->where('role_type', 'state_master_admin');
                if ($lgaId !== null) {
                    $roles->orWhere(function ($admins) use ($lgaId, $submitter) {
                        $admins->where('role_type', 'state_admin')->whereHas('adminLgaAssignments', function ($assignment) use ($lgaId, $submitter) {
                            $assignment->where('tenant_id', $submitter->tenant_id)
                                ->where('lga_id', $lgaId)
                                ->where('is_active', true);
                        });
                    });
                }
            })
            ->get();

        foreach ($reviewers as $reviewer) {
            app(InboxService::class)->notify(
                $reviewer,
                'EC08 result awaiting verification',
                "{$submitter->name} uploaded an EC08 result for review.",
                ['type' => 'election_result_submitted', 'result_id' => $result->id, 'polling_unit_id' => $result->polling_unit_id],
                'high'
            );
        }
    }

    private function assertPending(ElectionResult $result): void
    {
        if ($result->status !== ElectionResult::STATUS_PENDING) {
            throw new ConflictHttpException("This result has already been {$result->status}.");
        }
    }
}
