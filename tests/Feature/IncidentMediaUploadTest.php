<?php

namespace Tests\Feature;

use App\Models\User;
use App\Modules\Incidents\Models\Incident;
use App\Modules\Incidents\Models\IncidentCategory;
use App\Modules\ReferenceData\Models\PollingUnit;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Tests\TestCase;

class IncidentMediaUploadTest extends TestCase
{
    use DatabaseTransactions;

    public function test_private_disk_is_configured_and_supports_image_and_audio_incident_uploads(): void
    {
        $this->assertSame('local', config('filesystems.disks.private.driver'));

        Storage::fake('private');

        $tenantIds = DB::table('tenants')->pluck('id');
        $observer = User::query()
            ->where('status', 'active')
            ->whereIn('tenant_id', $tenantIds)
            ->whereNotNull('state_id')
            ->whereIn('role_type', User::OBSERVER_ROLE_TYPES)
            ->get()
            ->first(function ($u) {
                setPermissionsTeamId($u->tenant_id);
                $u->unsetRelation('roles')->unsetRelation('permissions');
                return $u->can('incidents.create');
            });

        $pollingUnit = $observer
            ? PollingUnit::query()
                ->whereHas('ward.lga', fn ($q) => $q->where('state_id', $observer->state_id))
                ->first()
            : null;

        $category = IncidentCategory::query()->first();

        if (! $observer || ! $pollingUnit || ! $category) {
            $this->markTestSkipped('Database does not contain seeded observer, polling unit, and incident category records.');
        }

        $incident = Incident::create([
            'id' => Str::uuid()->toString(),
            'tenant_id' => $observer->tenant_id,
            'reporter_id' => $observer->id,
            'polling_unit_id' => $pollingUnit->id,
            'category_id' => $category->id,
            'severity' => 'high',
            'status' => 'open',
            'description' => 'Automated upload verification test',
            'incident_time' => now(),
            'sync_status' => 'synced',
        ]);

        $token = $observer->createToken('test-device-123')->plainTextToken;

        $headers = [
            'Authorization' => "Bearer {$token}",
            'X-Device-ID' => 'test-device-123',
        ];

        // 1. Image upload (JPEG)
        $imageFile = UploadedFile::fake()->image('evidence.jpg', 100, 100);
        $imageResponse = $this->withHeaders($headers)->post('/api/v1/incidents/media', [
            'incident_id' => $incident->id,
            'type' => 'image',
            'file' => $imageFile,
        ]);

        $imageResponse->assertCreated();
        $imageMediaId = $imageResponse->json('media.id');
        $imagePath = $imageResponse->json('media.storage_path');
        $this->assertNotEmpty($imageMediaId);
        Storage::disk('private')->assertExists($imagePath);

        // 2. Audio upload (WAV with valid RIFF/WAVE header)
        $wavHeader = "RIFF\x24\x00\x00\x00WAVEfmt \x10\x00\x00\x00\x01\x00\x01\x00\x40\x1f\x00\x00\x80\x3e\x00\x00\x02\x00\x10\x00data\x00\x00\x00\x00";
        $audioFile = UploadedFile::fake()->createWithContent('voice-note.wav', $wavHeader);
        $audioResponse = $this->withHeaders($headers)->post('/api/v1/incidents/media', [
            'incident_id' => $incident->id,
            'type' => 'audio',
            'file' => $audioFile,
        ]);

        $audioResponse->assertCreated();
        $audioMediaId = $audioResponse->json('media.id');
        $audioPath = $audioResponse->json('media.storage_path');
        $this->assertNotEmpty($audioMediaId);
        Storage::disk('private')->assertExists($audioPath);

        // 2b. WebM voice recording (fileinfo detects video/webm for WebM containers)
        $webmHeader = "\x1A\x45\xDF\xA3\x9F\x42\x86\x81\x01\x42\xF7\x81\x01\x42\xF2\x81\x04\x42\xF3\x81\x08\x42\x82\x84webm\x42\x87\x81\x02\x42\x85\x81\x02";
        $webmAudio = UploadedFile::fake()->createWithContent('observer-audio-1.webm', $webmHeader);
        $webmResponse = $this->withHeaders($headers)->post('/api/v1/incidents/media', [
            'incident_id' => $incident->id,
            'type' => 'audio',
            'file' => $webmAudio,
        ]);

        $webmResponse->assertCreated();
        $this->assertSame('audio/webm', $webmResponse->json('media.mime_type'));
        Storage::disk('private')->assertExists($webmResponse->json('media.storage_path'));

        // 3. Incident retrieval resolves media resource URLs and types cleanly
        $showResponse = $this->withHeaders($headers)->getJson("/api/v1/incidents/{$incident->id}");
        $showResponse->assertOk();
        $mediaItems = $showResponse->json('data.media');
        $this->assertCount(3, $mediaItems);
        $this->assertEqualsCanonicalizing(['image', 'audio', 'audio'], array_column($mediaItems, 'media_type'));

        // 4. Media download endpoint serves both uploaded files
        $this->withHeaders($headers)
            ->get("/api/v1/incidents/{$incident->id}/media/{$imageMediaId}")
            ->assertOk();

        $this->withHeaders($headers)
            ->get("/api/v1/incidents/{$incident->id}/media/{$audioMediaId}")
            ->assertOk();
    }
}
