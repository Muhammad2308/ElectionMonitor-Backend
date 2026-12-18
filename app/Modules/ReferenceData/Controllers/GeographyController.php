<?php

namespace App\Modules\ReferenceData\Controllers;

use App\Http\Controllers\Controller;
use App\Modules\ReferenceData\Models\State;
use App\Modules\ReferenceData\Models\Lga;
use App\Modules\ReferenceData\Models\Ward;
use App\Modules\ReferenceData\Models\PollingUnit;
use App\Modules\Incidents\Models\IncidentCategory;
use App\Modules\ReferenceData\Models\PollingUnitSubmission;
use App\Modules\ReferenceData\Resources\PollingUnitResource;
use App\Modules\Authorization\GeographicScope;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;

class GeographyController extends Controller
{
    public function categories()
    {
        return response()->json(IncidentCategory::query()->orderBy('name')->get());
    }

    public function states()
    {
        return response()->json(State::all());
    }

    public function lgas(Request $request)
    {
        $user = $request->user();
        $query = Lga::query();

        if ($user?->role_type === 'state_admin' && $request->boolean('for_observer_assignment')) {
            // A State Admin can appoint observers anywhere in their own state.
            // This opt-in is used only by the observer creation form; other
            // geography screens keep their normal assigned-LGA restrictions.
            $query->where('state_id', $user->state_id);
        } elseif ($user && in_array($user->role_type, ['state_master_admin', 'state_admin'], true)) {
            app(GeographicScope::class)->applyToLgas($query, $user);
        } elseif ($request->filled('state_id')) {
            $query->where('state_id', $request->integer('state_id'));
        } elseif ($user?->state_id) {
            $query->where('state_id', $user->state_id);
        }

        return response()->json($query->orderBy('name')->get());
    }

    public function wards(Request $request)
    {
        $user = $request->user();
        $query = Ward::query();

        if ($request->filled('lga_id')) {
            $query->where('lga_id', $request->integer('lga_id'));
        } elseif ($user && $user->state_id) {
            $query->whereHas('lga', function ($q) use ($user) {
                $q->where('state_id', $user->state_id);
            });
        }

        if ($user && in_array($user->role_type, ['state_master_admin', 'state_admin'], true)) {
            app(GeographicScope::class)->applyToWards($query, $user);
        }

        return response()->json($query->orderBy('name')->get());
    }

    public function pollingUnits(Request $request)
    {
        $user = $request->user();
        $query = PollingUnit::with(['ward.lga', 'registeredBy']);

        // Scope to state
        $stateId = $request->input('state_id') ?: ($user && $user->state_id ? $user->state_id : null);

        // A state admin appointing an observer may cover any polling unit in
        // their state, not just their own assigned LGAs. This opt-in mirrors
        // the `for_observer_assignment` flag used by the LGA lookup so the
        // assignment dialog is scoped to the whole state.
        $wholeStateAssignment = $request->boolean('for_observer_assignment')
            && $user
            && in_array($user->role_type, ['state_master_admin', 'state_admin'], true);

        if ($wholeStateAssignment && $stateId) {
            $query->whereHas('ward.lga', function ($q) use ($stateId) {
                $q->where('state_id', $stateId);
            });
        } elseif ($user && in_array($user->role_type, ['state_master_admin', 'state_admin', 'observer', 'party_agent', 'lga_agent', 'ward_agent'], true)) {
            app(GeographicScope::class)->applyToPollingUnits($query, $user);
        } elseif ($stateId) {
            $query->whereHas('ward.lga', function ($q) use ($stateId) {
                $q->where('state_id', $stateId);
            });
        }

        // Filter by LGA
        if ($request->filled('lga_id')) {
            $query->whereHas('ward', function ($q) use ($request) {
                $q->where('lga_id', $request->integer('lga_id'));
            });
        }

        // Filter by Ward
        if ($request->filled('ward_id')) {
            $query->where('ward_id', $request->integer('ward_id'));
        }

        // Filter by Registration status
        if ($request->has('is_registered') && $request->input('is_registered') !== '' && $request->input('is_registered') !== 'all') {
            $isReg = filter_var($request->input('is_registered'), FILTER_VALIDATE_BOOLEAN);
            $query->where('is_registered', $isReg);
        }

        // Search by PU code or name
        if ($request->filled('search')) {
            $search = '%' . trim($request->input('search')) . '%';
            $query->where(function ($q) use ($search) {
                $q->where('name', 'like', $search)
                  ->orWhere('pu_code', 'like', $search);
            });
        }

        // If pagination requested (or by default when viewing large list)
        $perPage = $request->integer('per_page', 25);
        if ($request->boolean('all', false)) {
            return PollingUnitResource::collection($query->limit(500)->get());
        }

        $paginated = $query->orderBy('name')->paginate($perPage);
        return PollingUnitResource::collection($paginated);
    }

    public function stats(Request $request)
    {
        $user = $request->user();
        $stateId = $request->input('state_id') ?: ($user && $user->state_id ? $user->state_id : null);

        $puQuery = PollingUnit::query();
        if ($user && in_array($user->role_type, ['state_master_admin', 'state_admin', 'observer', 'party_agent', 'lga_agent', 'ward_agent'], true)) {
            app(GeographicScope::class)->applyToPollingUnits($puQuery, $user);
        } elseif ($stateId) {
            $puQuery->whereHas('ward.lga', fn ($q) => $q->where('state_id', $stateId));
        }

        $total = (clone $puQuery)->count();
        $registered = (clone $puQuery)->where('is_registered', true)->count();
        $unregistered = $total - $registered;

        $pendingSubmissions = 0;
        if ($user && $user->tenant_id) {
            $subQuery = PollingUnitSubmission::query()
                ->where('tenant_id', $user->tenant_id)
                ->where('status', 'pending');

            // Keep the badge count aligned with the review queue. The queue is
            // scoped to the reviewer's state for both state master admins and
            // LGA admins; tenant-only counting can show a false badge when a
            // tenant has submissions in more than one state.
            if (in_array($user->role_type, ['state_master_admin', 'state_admin'], true)) {
                $subQuery->where(function ($scope) use ($user) {
                    $scope->whereHas('pollingUnit.ward.lga', fn ($q) => $q->where('state_id', $user->state_id))
                        ->orWhereHas('ward.lga', fn ($q) => $q->where('state_id', $user->state_id));
                });
            }

            if ($user->role_type === 'state_admin') {
                $lgaIds = app(GeographicScope::class)->assignedLgaIds($user) ?? collect();
                $subQuery->where(function ($sub) use ($lgaIds) {
                    $sub->whereHas('pollingUnit.ward', fn ($q) => $q->whereIn('lga_id', $lgaIds))
                        ->orWhereHas('ward', fn ($q) => $q->whereIn('lga_id', $lgaIds));
                });
            }

            $pendingSubmissions = $subQuery->count();
        }

        return response()->json([
            'total'               => $total,
            'registered'          => $registered,
            'unregistered'        => $unregistered,
            'registered_pct'      => $total > 0 ? round(($registered / $total) * 100, 1) : 0,
            'pending_submissions' => $pendingSubmissions,
        ]);
    }

    public function register(Request $request, int $id)
    {
        $user = $request->user();
        abort_unless($user->can('polling-units.review'), 403, 'Permission denied.');

        $data = $request->validate([
            'latitude'    => ['required', 'numeric', 'between:-90,90'],
            'longitude'   => ['required', 'numeric', 'between:-180,180'],
            'name'        => ['nullable', 'string', 'max:255'],
            'image'       => ['nullable', 'file', 'mimes:jpeg,png,webp,jpg', 'max:10240'],
        ]);

        $puQuery = PollingUnit::with('ward.lga');
        if (in_array($user->role_type, ['state_master_admin', 'state_admin', 'observer', 'party_agent', 'lga_agent', 'ward_agent'], true)) {
            app(GeographicScope::class)->applyToPollingUnits($puQuery, $user);
        }
        $pu = $puQuery->findOrFail($id);

        // Security check: state admin can only register PUs within their state
        if ($user->state_id && $pu->ward?->lga?->state_id !== $user->state_id) {
            abort(403, 'Cannot register a polling unit outside your state.');
        }

        $updates = [
            'latitude'      => $data['latitude'],
            'longitude'     => $data['longitude'],
            'is_registered' => true,
            'registered_at' => now(),
            'registered_by' => $user->id,
        ];

        if (!empty($data['name'])) {
            $updates['name'] = $data['name'];
        }

        if ($request->hasFile('image')) {
            $file = $request->file('image');
            $tenantId = $user->tenant_id ?? 0;
            $disk = config('filesystems.disks.private') ? 'private' : 'local';
            $path = $file->store("tenants/{$tenantId}/polling_units/{$pu->id}", $disk);
            $updates['image_path'] = $path;
        }

        $pu->update($updates);

        return response()->json([
            'message'      => 'Polling unit registered successfully.',
            'polling_unit' => new PollingUnitResource($pu->fresh(['ward.lga', 'registeredBy'])),
        ]);
    }

    public function image(Request $request, int $id)
    {
        $user = $request->user();
        $pu = PollingUnit::findOrFail($id);

        $disk = config('filesystems.disks.private') ? 'private' : 'local';
        $activeDisk = ($pu->image_path && Storage::disk($disk)->exists($pu->image_path)) 
            ? $disk 
            : (($pu->image_path && Storage::disk('local')->exists($pu->image_path)) ? 'local' : null);

        if (!$pu->image_path || !$activeDisk) {
            abort(404, 'Polling unit image not found.');
        }

        $mime = Storage::disk($activeDisk)->mimeType($pu->image_path) ?? 'image/jpeg';
        return Storage::disk($activeDisk)->response($pu->image_path, null, ['Content-Type' => $mime]);
    }
}
