<?php

namespace App\Modules\ReferenceData\Services;

use App\Models\User;
use App\Modules\Assignments\Models\ObserverAssignment;
use App\Modules\Inbox\Services\InboxService;
use App\Modules\ReferenceData\Models\Lga;
use App\Modules\ReferenceData\Models\PollingUnit;
use App\Modules\ReferenceData\Models\PollingUnitSubmission;
use App\Modules\ReferenceData\Models\PollingUnitSubmissionPhoto;
use App\Modules\ReferenceData\Models\Ward;
// App\Support\Geo inlined below to avoid autoload issues on production
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;

class PollingUnitSubmissionService
{
    // Private disk: evidence is only served through the authorised photo endpoint.
    public const PHOTO_DISK = 'local';

    private const PHOTO_EXTENSIONS = [
        'image/jpeg' => 'jpg',
        'image/png'  => 'png',
        'image/webp' => 'webp',
    ];

    /**
     * Find an accepted observer assignment for the polling unit tied to an active/scheduled election for the observer's state.
     */
    private function findActiveAcceptedAssignment(User $observer, int $pollingUnitId): ?ObserverAssignment
    {
        $tenantScope = DB::table('tenants')->where('id', $observer->tenant_id)->value('scope');

        return ObserverAssignment::query()
            ->where('observer_assignments.tenant_id', $observer->tenant_id)
            ->where('observer_assignments.observer_id', $observer->id)
            ->where('observer_assignments.polling_unit_id', $pollingUnitId)
            ->where('observer_assignments.status', 'accepted')
            ->whereNotNull('observer_assignments.election_schedule_id')
            ->whereExists(function ($query) use ($observer, $tenantScope) {
                $query->selectRaw('1')
                    ->from('election_schedules as s')
                    ->whereColumn('s.id', 'observer_assignments.election_schedule_id')
                    ->whereIn('s.status', ['scheduled', 'active'])
                    ->where(function ($time) {
                        $time->where('s.ends_at', '>=', now())
                            ->orWhere(function ($fallback) {
                                $fallback->whereNull('s.ends_at')->where('s.starts_at', '>=', now());
                            });
                    })
                    ->where(function ($state) use ($observer, $tenantScope) {
                        $state->where('s.state_id', $observer->state_id);
                        if ($tenantScope === 'national') {
                            $state->orWhereNull('s.state_id');
                        }
                    });
            })
            ->orderBy('observer_assignments.election_date')
            ->first();
    }

    /**
     * @param  list<UploadedFile>  $photos
     */
    public function submit(User $observer, array $data, array $photos): PollingUnitSubmission
    {
        $distance = null;

        if ($observer->tenant_id === null || $observer->state_id === null || $observer->status !== 'active') {
            throw ValidationException::withMessages([
                'polling_unit_id' => ['An active observer in a registered state tenant is required.'],
            ]);
        }
        $tenantId = (int) $observer->tenant_id;

        $activeAssignment = null;

        if ($data['submission_type'] === PollingUnitSubmission::TYPE_COORDINATES) {
            $pollingUnit = PollingUnit::with('ward.lga')->findOrFail($data['polling_unit_id']);
            $this->assertInState($observer, $pollingUnit->ward?->lga?->state_id, 'polling_unit_id');

            if ($observer->isObserverLike()) {
                $activeAssignment = $this->findActiveAcceptedAssignment($observer, $pollingUnit->id);

                if (!$activeAssignment) {
                    throw ValidationException::withMessages([
                        'polling_unit_id' => ['You must have an accepted assignment tied to an active election schedule for this polling unit.'],
                    ]);
                }
            } elseif (!$observer->can('polling-units.review')) {
                throw ValidationException::withMessages(['polling_unit_id' => ['Only reviewers can submit outside an observer assignment.']]);
            }

            if ($pollingUnit->latitude !== null && $pollingUnit->longitude !== null) {
                $distance = $this->haversineMeters(
                    (float) $data['latitude'],
                    (float) $data['longitude'],
                    (float) $pollingUnit->latitude,
                    (float) $pollingUnit->longitude
                );
            }

            $duplicate = PollingUnitSubmission::query()
                ->where('tenant_id', $tenantId)
                ->where('submitted_by', $observer->id)
                ->where('status', PollingUnitSubmission::STATUS_PENDING)
                ->where('polling_unit_id', $pollingUnit->id)
                ->exists();

            if ($duplicate) {
                throw new ConflictHttpException('You already have a pending submission for this polling unit.');
            }
        } else {
            if ($observer->isObserverLike()) {
                throw ValidationException::withMessages([
                    'submission_type' => ['Observers may verify only an existing polling unit assigned for a registered election.'],
                ]);
            }
            $ward = Ward::with('lga')->findOrFail($data['ward_id']);
            $this->assertInState($observer, $ward->lga?->state_id, 'ward_id');

            $duplicate = PollingUnitSubmission::query()
                ->where('tenant_id', $tenantId)
                ->where('submitted_by', $observer->id)
                ->where('status', PollingUnitSubmission::STATUS_PENDING)
                ->where('ward_id', $ward->id)
                ->where('proposed_name', $data['proposed_name'])
                ->exists();

            if ($duplicate) {
                throw new ConflictHttpException('You already have a pending submission for this polling unit.');
            }
        }

        /** @var list<string> $storedPaths */
        $storedPaths = [];

        try {
            return DB::transaction(function () use ($observer, $tenantId, $data, $distance, $photos, &$storedPaths, $activeAssignment) {
                $assignment = $data['submission_type'] === PollingUnitSubmission::TYPE_COORDINATES
                    ? ($activeAssignment ?? $this->findActiveAcceptedAssignment($observer, (int) $data['polling_unit_id']))
                    : null;
                $submission = PollingUnitSubmission::create([
                    'uuid'                     => (string) Str::uuid(),
                    'tenant_id'                => $tenantId,
                    'submitted_by'             => $observer->id,
                    'assignment_id'            => $assignment?->id,
                    'election_schedule_id'     => $assignment?->election_schedule_id,
                    'submission_type'          => $data['submission_type'],
                    'polling_unit_id'          => $data['polling_unit_id'] ?? null,
                    'ward_id'                  => $data['ward_id'] ?? null,
                    'proposed_name'            => $data['proposed_name'] ?? null,
                    'latitude'                 => $data['latitude'],
                    'longitude'                => $data['longitude'],
                    'accuracy_m'               => $data['accuracy_m'],
                    'distance_from_existing_m' => $distance,
                    'captured_at'              => $data['captured_at'],
                    'status'                   => PollingUnitSubmission::STATUS_PENDING,
                ]);

                foreach ($photos as $file) {
                    $path = $this->storePhoto($tenantId, $submission->uuid, $file, $storedPaths);

                    PollingUnitSubmissionPhoto::create([
                        'tenant_id'     => $tenantId,
                        'submission_id' => $submission->id,
                        'storage_path'  => $path,
                        'mime_type'     => $file->getMimeType(),
                        'size_bytes'    => $file->getSize(),
                        'sha256'        => hash_file('sha256', $file->getRealPath()),
                    ]);
                }

                $this->notifyReviewers($submission, $observer);

                return $submission->load('photos');
            });
        } catch (\Throwable $e) {
            foreach ($storedPaths as $path) {
                Storage::disk(self::PHOTO_DISK)->delete($path);
            }
            throw $e;
        }
    }

    private function storePhoto(int $tenantId, string $submissionUuid, UploadedFile $file, array &$storedPaths): string
    {
        $extension = self::PHOTO_EXTENSIONS[$file->getMimeType()] ?? 'bin';
        $directory = "polling-unit-evidence/{$tenantId}/{$submissionUuid}";

        $path = Storage::disk(self::PHOTO_DISK)->putFileAs($directory, $file, Str::uuid() . '.' . $extension);
        $storedPaths[] = $path;

        return $path;
    }

    /**
     * @param  string|null  $puCode  Required when approving a new_polling_unit submission.
     * @param  string|null  $name    Optional override of the polling unit / proposed name.
     * @param  string|null  $reviewNote Optional verification or override note from the reviewer.
     */
    public function approve(PollingUnitSubmission $submission, User $reviewer, ?string $puCode, ?string $name, ?string $reviewNote = null): PollingUnitSubmission
    {
        return DB::transaction(function () use ($submission, $reviewer, $puCode, $name, $reviewNote) {
            $locked = PollingUnitSubmission::query()->lockForUpdate()->findOrFail($submission->id);
            $this->assertPending($locked);

            $photo = $locked->photos()->first();
            $photoPath = $photo?->storage_path;

            if ($locked->submission_type === PollingUnitSubmission::TYPE_COORDINATES) {
                $puUpdates = [
                    'latitude'      => $locked->latitude,
                    'longitude'     => $locked->longitude,
                    'is_registered' => true,
                    'registered_at' => now(),
                    'registered_by' => $reviewer->id,
                ];
                if ($name !== null && trim($name) !== '') {
                    $puUpdates['name'] = trim($name);
                }
                if ($photoPath) {
                    $puUpdates['image_path'] = $photoPath;
                }
                PollingUnit::whereKey($locked->polling_unit_id)->update($puUpdates);
            } else {
                if ($puCode === null) {
                    throw ValidationException::withMessages([
                        'pu_code' => ['An official pu_code is required to approve a new polling unit.'],
                    ]);
                }

                if (PollingUnit::where('pu_code', $puCode)->exists()) {
                    throw ValidationException::withMessages([
                        'pu_code' => ['This pu_code already belongs to another polling unit.'],
                    ]);
                }

                $created = PollingUnit::create([
                    'ward_id'       => $locked->ward_id,
                    'pu_code'       => $puCode,
                    'name'          => ($name !== null && trim($name) !== '') ? trim($name) : $locked->proposed_name,
                    'latitude'      => $locked->latitude,
                    'longitude'     => $locked->longitude,
                    'image_path'    => $photoPath,
                    'is_registered' => true,
                    'registered_at' => now(),
                    'registered_by' => $reviewer->id,
                ]);

                $locked->polling_unit_id = $created->id;
            }

            $locked->status = PollingUnitSubmission::STATUS_APPROVED;
            $locked->reviewed_by = $reviewer->id;
            $locked->reviewed_at = now();
            if ($reviewNote !== null && trim($reviewNote) !== '') {
                $locked->review_note = trim($reviewNote);
            }
            $locked->save();

            $this->notifySubmitter($locked, $reviewer, 'approved', $name ?? $locked->proposed_name);

            return $locked;
        });
    }

    public function reject(PollingUnitSubmission $submission, User $reviewer, string $note): PollingUnitSubmission
    {
        return DB::transaction(function () use ($submission, $reviewer, $note) {
            $locked = PollingUnitSubmission::query()->lockForUpdate()->findOrFail($submission->id);
            $this->assertPending($locked);

            $locked->status = PollingUnitSubmission::STATUS_REJECTED;
            $locked->reviewed_by = $reviewer->id;
            $locked->reviewed_at = now();
            $locked->review_note = $note;
            $locked->save();

            $this->notifySubmitter($locked, $reviewer, 'rejected', $note);

            return $locked;
        });
    }

    private function notifySubmitter(PollingUnitSubmission $submission, User $reviewer, string $outcome, ?string $detail): void
    {
        $submitter = User::find($submission->submitted_by);
        if ($submitter === null) {
            // The submitting account was removed after the submission was made,
            // so there is no inbox to deliver the decision to. Record it so the
            // silent drop is traceable instead of failing invisibly.
            Log::warning('Polling unit submission decision could not be delivered: submitter no longer exists.', [
                'submission_id' => $submission->id,
                'submitted_by'  => $submission->submitted_by,
                'outcome'       => $outcome,
                'reviewed_by'   => $reviewer->id,
            ]);

            return;
        }

        $place = $submission->submission_type === PollingUnitSubmission::TYPE_NEW
            ? ($detail ?? $submission->proposed_name)
            : ($submission->pollingUnit?->name ?? 'your polling unit');

        app(InboxService::class)->notify(
            $submitter,
            $outcome === 'approved' ? 'Polling unit location approved' : 'Polling unit location needs changes',
            $outcome === 'approved'
                ? "{$place} has been approved by {$reviewer->name}."
                : "{$place} was rejected by {$reviewer->name}: {$detail}",
            ['type' => 'polling_unit_' . $outcome, 'submission_id' => $submission->id],
            $outcome === 'rejected' ? 'high' : 'normal',
            true
        );
    }

    private function notifyReviewers(PollingUnitSubmission $submission, User $observer): void
    {
        $lgaId = $submission->polling_unit_id !== null
            ? PollingUnit::query()->whereKey($submission->polling_unit_id)->with('ward')->first()?->ward?->lga_id
            : Ward::query()->whereKey($submission->ward_id)->value('lga_id');

        $reviewers = User::query()
            ->where('tenant_id', $observer->tenant_id)
            ->where('state_id', $observer->state_id)
            ->where('status', 'active')
            ->where(function ($roles) use ($lgaId, $observer) {
                $roles->where('role_type', 'state_master_admin');
                if ($lgaId !== null) {
                    $roles->orWhere(function ($admins) use ($lgaId, $observer) {
                        $admins->where('role_type', 'state_admin')->whereHas('adminLgaAssignments', function ($assignment) use ($lgaId, $observer) {
                            $assignment->where('tenant_id', $observer->tenant_id)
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
                'Polling unit location awaiting review',
                "{$observer->name} submitted polling unit location evidence for review.",
                ['type' => 'polling_unit_verification', 'submission_id' => $submission->id, 'polling_unit_id' => $submission->polling_unit_id],
                'high',
                true
            );
        }
    }

    private function assertPending(PollingUnitSubmission $submission): void
    {
        if ($submission->status !== PollingUnitSubmission::STATUS_PENDING) {
            throw new ConflictHttpException("This submission has already been {$submission->status}.");
        }
    }

    private function assertInState(User $observer, ?int $stateId, string $field): void
    {
        // Platform identities have no operational geography without an audited support grant.
        if ($observer->role_type === 'cybernet_superadmin' || $observer->role_type === 'national_master_admin' || $observer->state_id === null) {
            throw ValidationException::withMessages([$field => ['A state-scoped account is required for this operation.']]);
        }

        if ($observer->can('polling-units.review') && in_array($observer->role_type, ['state_admin', 'state_master_admin'], true)) {
            return;
        }

        if ($stateId !== null && $stateId !== $observer->state_id) {
            throw ValidationException::withMessages([
                $field => ['This location is outside your assigned state.'],
            ]);
        }
    }

    /**
     * Inlined Haversine formula — avoids needing App\Support\Geo on production.
     */
    private function haversineMeters(float $lat1, float $lon1, float $lat2, float $lon2): float
    {
        $earthRadius = 6371000;
        $dLat = deg2rad($lat2 - $lat1);
        $dLon = deg2rad($lon2 - $lon1);
        $a = sin($dLat / 2) ** 2
            + cos(deg2rad($lat1)) * cos(deg2rad($lat2)) * sin($dLon / 2) ** 2;
        $c = 2 * atan2(sqrt($a), sqrt(1 - $a));
        return round($earthRadius * $c, 2);
    }

    /** @var list<array{id:int,name:string,state_name:?string,latitude:float,longitude:float}>|null */
    private static ?array $lgaCentres = null;

    /**
     * Resolve the LGA (and its state) whose centre is closest to the given coordinates.
     *
     * There is no authoritative reverse geocoder offline, so this is a nearest-centroid
     * heuristic over LGA centres — accurate in the interior of an LGA and approximate near borders.
     *
     * @return array{id:int,name:string,state_name:?string,latitude:float,longitude:float,distance_m:float}|null
     */
    public function nearestLgaFor(float $latitude, float $longitude): ?array
    {
        if (self::$lgaCentres === null) {
            self::$lgaCentres = Lga::query()
                ->whereNotNull('latitude')
                ->whereNotNull('longitude')
                ->with('state:id,name')
                ->get(['id', 'name', 'state_id', 'latitude', 'longitude'])
                ->map(fn (Lga $lga) => [
                    'id'         => $lga->id,
                    'name'       => $lga->name,
                    'state_name' => $lga->state?->name,
                    'latitude'   => (float) $lga->latitude,
                    'longitude'  => (float) $lga->longitude,
                ])
                ->all();
        }

        $nearest = null;

        foreach (self::$lgaCentres as $centre) {
            $distance = $this->haversineMeters($latitude, $longitude, $centre['latitude'], $centre['longitude']);
            if ($nearest === null || $distance < $nearest['distance_m']) {
                $nearest = $centre + ['distance_m' => $distance];
            }
        }

        return $nearest;
    }
}
