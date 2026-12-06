<?php

namespace App\Modules\Incidents\Controllers;

use App\Http\Controllers\Controller;
use App\Modules\Authorization\GeographicScope;
use App\Modules\Incidents\Requests\UploadMediaRequest;
use App\Modules\Incidents\Requests\ReportIncidentRequest;
use App\Modules\Incidents\Resources\IncidentResource;
use App\Modules\Incidents\Services\IncidentReportingService;
use App\Modules\Incidents\Models\Incident;
use App\Modules\Incidents\Models\IncidentMedia;
use App\Modules\ReferenceData\Models\PollingUnit;
use App\Modules\Assignments\Models\ObserverAssignment;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;

class IncidentController extends Controller
{
    protected $reportingService;

    public function __construct(IncidentReportingService $reportingService)
    {
        $this->reportingService = $reportingService;
    }

    /**
     * List incidents with optional filters (paginated).
     */
    public function index(Request $request)
    {
        $user = $request->user();

        abort_unless($user->can('incidents.view'), 403, 'Missing incidents.view permission.');

        $query = Incident::query()->with(['category', 'pollingUnit.ward.lga.state', 'user', 'media']);

        if ($user->can('incidents.view-all')) {
            if ($user->role_type === 'cybernet_superadmin') {
                abort(403, 'Platform support access must be explicitly scoped to a tenant.');
            }
            app(GeographicScope::class)->applyToIncidents($query, $user);
        } else {
            $query->where('reporter_id', $user->id);
        }

        if ($request->filled('severity')) {
            $query->where('severity', $request->string('severity'));
        }

        if ($request->filled('status')) {
            $query->where('status', $request->string('status'));
        }

        if ($request->filled('category_id')) {
            $query->where('category_id', $request->integer('category_id'));
        }

        if ($request->filled('state_id')) {
            $query->whereHas('pollingUnit.ward.lga', function ($q) use ($request) {
                $q->where('state_id', $request->integer('state_id'));
            });
        }

        if ($request->filled('search')) {
            $term = $request->string('search');
            $query->where('description', 'like', '%' . addcslashes((string) $term, '%_\\') . '%');
        }

        $incidents = $query->orderByDesc('incident_time')
            ->paginate(min(100, max(1, $request->integer('limit', 20))));

        return IncidentResource::collection($incidents);
    }

    /**
     * Show a single incident.
     */
    public function show(Request $request, string $id)
    {
        $incident = Incident::with(['category', 'pollingUnit.ward.lga.state', 'user', 'media'])
            ->findOrFail($id);
        abort_unless($this->canViewIncident($request, $incident), 403, 'You are not allowed to view this incident.');

        return new IncidentResource($incident);
    }

    /**
     * Store a new incident report.
     */
    public function store(ReportIncidentRequest $request)
    {
        $user = $request->user();
        abort_unless($user->tenant_id !== null && $user->state_id !== null, 403, 'An active tenant and state are required.');
        $pollingUnitQuery = PollingUnit::query();
        app(GeographicScope::class)->applyToPollingUnits($pollingUnitQuery, $user);
        abort_unless(
            $pollingUnitQuery->whereKey($request->validated('polling_unit_id'))->exists(),
            403,
            'This polling unit is outside your assignment.'
        );

        $assignment = ObserverAssignment::query()
            ->where('tenant_id', $user->tenant_id)
            ->where('observer_id', $user->id)
            ->where('polling_unit_id', $request->validated('polling_unit_id'))
            ->where('status', 'accepted')
            ->whereNotNull('election_schedule_id')
            ->whereDate('election_date', '>=', now()->toDateString())
            ->first();
        abort_unless($assignment, 403, 'An accepted, current election assignment is required to report an incident.');
        $unit = PollingUnit::with('ward.lga')->findOrFail($assignment->polling_unit_id);
        abort_unless($unit->is_registered && $unit->latitude !== null && $unit->longitude !== null, 409, 'The polling unit location must be approved before an incident can be filed.');
        abort_unless((int) $unit->ward->lga->state_id === (int) $user->state_id, 403, 'The polling unit is outside your state.');

        $incident = $this->reportingService->report($request->validated() + ['election_schedule_id' => $assignment->election_schedule_id], $user);
        $incident->load(['category', 'pollingUnit.ward.lga.state', 'user', 'media']);

        return response()->json([
            'message' => 'Incident reported successfully.',
            'incident' => new IncidentResource($incident),
        ], 201);
    }

    /**
     * Upload media for an existing incident.
     */
    public function uploadMedia(UploadMediaRequest $request)
    {
        $incident = Incident::where('tenant_id', $request->user()->tenant_id)->findOrFail($request->validated('incident_id'));
        abort_unless($incident->reporter_id === $request->user()->id, 403, 'Only the reporter may attach evidence.');

        $media = $this->reportingService->storeMedia(
            $incident,
            $request->file('file'),
            $request->validated('type')
        );

        return response()->json([
            'message' => 'Media uploaded successfully.',
            'media' => $media
        ], 201);
    }

    public function showMedia(Request $request, string $id, string $mediaId)
    {
        $incident = Incident::where('tenant_id', $request->user()->tenant_id)->findOrFail($id);
        abort_unless($this->canViewIncident($request, $incident), 403, 'You are not allowed to view this incident evidence.');

        $media = IncidentMedia::query()
            ->where('incident_id', $incident->id)
            ->where('tenant_id', $incident->tenant_id)
            ->whereKey($mediaId)
            ->firstOrFail();

        abort_unless(Storage::disk('private')->exists($media->storage_path), 404);
        return Storage::disk('private')->response($media->storage_path, null, [
            'Content-Type' => $media->mime_type,
            'Content-Disposition' => 'inline',
            'X-Content-Type-Options' => 'nosniff',
            'Cache-Control' => 'private, no-store',
        ]);
    }

    private function canViewIncident(Request $request, Incident $incident): bool
    {
        $user = $request->user();
        if ($incident->tenant_id !== $user->tenant_id || $user->tenant_id === null) {
            return false;
        }
        if ($incident->reporter_id === $user->id && $user->can('incidents.create')) {
            return true;
        }
        if (! $user->can('incidents.view-all')) return false;

        return app(GeographicScope::class)
            ->applyToIncidents(Incident::query(), $user)
            ->whereKey($incident->id)
            ->exists();
    }
}
