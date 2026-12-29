<?php

namespace App\Modules\Incidents\Services;

use App\Modules\Incidents\Models\Incident;
use App\Modules\Incidents\Models\IncidentMedia;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use App\Models\User;
use App\Modules\Inbox\Services\InboxService;

class IncidentReportingService
{
    public function report(array $data, $user): Incident
    {
        return DB::transaction(function () use ($data, $user) {
            $incident = Incident::create([
                'id'              => $data['id'] ?? Str::uuid()->toString(),
                'tenant_id'       => $user->tenant_id,
                'reporter_id'     => $user->id,
                'polling_unit_id' => $data['polling_unit_id'],
                'election_schedule_id' => $data['election_schedule_id'] ?? null,
                'category_id'     => $data['category_id'],
                'severity'        => $data['severity'] ?? 'medium',
                'status'          => 'open',
                'description'     => $data['description'] ?? null,
                'latitude'        => $data['latitude'] ?? null,
                'longitude'       => $data['longitude'] ?? null,
                'location_accuracy_m' => $data['location_accuracy_m'] ?? null,
                'captured_at' => $data['captured_at'] ?? $data['incident_time'] ?? now(),
                'synced_at' => now(),
                'incident_time'   => $data['incident_time'] ?? now(),
                'sync_status'     => 'synced',
            ]);

            $lgaId = DB::table('polling_units as pu')
                ->join('wards as w', 'w.id', '=', 'pu.ward_id')
                ->where('pu.id', $data['polling_unit_id'])
                ->value('w.lga_id');
            // The admin who created and assigned this observer is always told about
            // their incidents — including when they are an LGA admin for another LGA.
            $assignerIds = DB::table('observer_assignments')
                ->where('tenant_id', $user->tenant_id)
                ->where('observer_id', $user->id)
                ->whereNotNull('assigned_by')
                ->distinct()
                ->pluck('assigned_by')
                ->all();
            $admins = User::query()
                ->where('tenant_id', $user->tenant_id)
                ->where('state_id', $user->state_id)
                ->where('status', 'active')
                ->where(function ($scope) use ($lgaId, $user, $assignerIds) {
                    $scope->where('role_type', 'state_master_admin');
                    if ($lgaId !== null) {
                        $scope->orWhere(function ($lgaAdmins) use ($lgaId, $user) {
                            $lgaAdmins->where('role_type', 'state_admin')->whereHas('adminLgaAssignments', function ($assignment) use ($lgaId, $user) {
                                $assignment->where('tenant_id', $user->tenant_id)->where('lga_id', $lgaId)->where('is_active', true);
                            });
                        });
                    }
                    if ($assignerIds !== []) {
                        $scope->orWhereIn('id', $assignerIds);
                    }
                })
                ->get();
            foreach ($admins as $admin) {
                app(InboxService::class)->notify(
                    $admin,
                    'New election incident report',
                    "Observer {$user->name} submitted an incident for polling unit {$data['polling_unit_id']}.",
                    ['type' => 'incident_reported', 'incident_id' => $incident->id, 'polling_unit_id' => $data['polling_unit_id'], 'election_schedule_id' => $data['election_schedule_id'] ?? null],
                    'high'
                );
            }
            return $incident;
        });
    }

    public function storeMedia(Incident $incident, $file, string $type = 'image'): IncidentMedia
    {
        $detectedMime = $file->getMimeType() ?: $file->getClientMimeType() ?: 'application/octet-stream';
        $mimeType = match (true) {
            $type === 'audio' && $detectedMime === 'video/webm' => 'audio/webm',
            $type === 'audio' && $detectedMime === 'video/mp4' => 'audio/mp4',
            $type === 'audio' && $detectedMime === 'application/ogg' => 'audio/ogg',
            default => $detectedMime,
        };
        $sizeBytes = (int) $file->getSize();
        $sha256 = hash_file('sha256', $file->getRealPath());
        $path = $file->store("tenants/{$incident->tenant_id}/incidents/{$incident->id}", 'private');
        try {
            return DB::transaction(fn () => IncidentMedia::create([
                'id' => Str::uuid()->toString(),
                'tenant_id' => $incident->tenant_id,
                'incident_id' => $incident->id,
                'storage_path' => $path,
                'mime_type' => $mimeType,
                'size_bytes' => $sizeBytes,
                'sha256' => $sha256,
            ]));
        } catch (\Throwable $exception) {
            Storage::disk('private')->delete($path);
            throw $exception;
        }
    }
}
