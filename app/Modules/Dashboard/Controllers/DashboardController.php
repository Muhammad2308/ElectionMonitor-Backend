<?php

namespace App\Modules\Dashboard\Controllers;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Modules\Authorization\GeographicScope;
use App\Modules\Incidents\Models\Incident;
use App\Modules\Observers\Models\ObserverCheckIn;
use App\Modules\ReferenceData\Models\PollingUnit;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;

class DashboardController extends Controller
{
    /**
     * Roles whose dashboard is not constrained to a single state's LGAs.
     * Every other role is scoped to its effective geographic jurisdiction.
     */
    private const PLATFORM_WIDE_ROLES = ['cybernet_superadmin', 'national_master_admin'];

    public function metrics(Request $request)
    {
        $user = $request->user();

        $totalPollingUnits = $this->scopedPollingUnits($user)->count();
        $coveredPollingUnits = $this->scopedPollingUnits($user)->whereHas('checkIns')->count();

        $lastHour = $this->scopedIncidents($user)
            ->where('created_at', '>=', now()->subHour())
            ->count();

        return response()->json([
            'total_incidents'      => $this->scopedIncidents($user)->count(),
            'incidents_last_hour'  => $lastHour,
            'active_observers'     => $this->scopedObservers($user)->whereHas('checkIns', function ($q) {
                $q->where('captured_at', '>=', now()->subHours(12));
            })->count(),
            'deployed_observers'   => $this->scopedObservers($user)->count(),
            'open_incidents'       => $this->scopedIncidents($user)->open()->count(),
            'critical_incidents'   => $this->scopedIncidents($user)->critical()->count(),
            'polling_units'        => $totalPollingUnits,
            'covered_polling_units'=> $coveredPollingUnits,
            'coverage_percentage'  => $totalPollingUnits > 0
                ? round(($coveredPollingUnits / $totalPollingUnits) * 100, 1)
                : 0,
        ]);
    }

    public function incidents(Request $request)
    {
        $incidents = $this->scopedIncidents($request->user())
            ->with(['category', 'pollingUnit'])
            ->latest('incident_time')
            ->limit($request->integer('limit', 10))
            ->get()
            ->map(fn ($incident) => [
                'id'          => $incident->id,
                'title'       => $incident->category?->name . ($incident->pollingUnit ? " — {$incident->pollingUnit->name}" : ''),
                'severity'    => $incident->severity,
                'status'      => $incident->status,
                'created_at'  => $incident->incident_time?->toIso8601String(),
            ]);

        return response()->json(['data' => $incidents]);
    }

    /**
     * Recent field activity (check-ins), standing in for the "reports" feed —
     * this schema doesn't have a separate submitted-report entity.
     */
    public function activity(Request $request)
    {
        $checkIns = $this->scopedCheckIns($request->user())
            ->with(['user', 'pollingUnit'])
            ->latest('captured_at')
            ->limit($request->integer('limit', 10))
            ->get()
            ->map(fn ($c) => [
                'id'         => $c->id,
                'title'      => ($c->user?->name ?? 'Observer') . " checked in at {$c->pollingUnit?->name}",
                'status'     => 'submitted',
                'created_at' => $c->captured_at?->toIso8601String(),
            ]);

        return response()->json(['data' => $checkIns]);
    }

    public function activityChart(Request $request)
    {
        $user = $request->user();
        $incidentQuery = $this->scopedIncidents($user);
        $checkInQuery = $this->scopedCheckIns($user);

        $hours = collect(range(0, 23))->map(function ($hour) use ($incidentQuery, $checkInQuery) {
            $start = now()->startOfDay()->addHours($hour);
            $end = (clone $start)->addHour();

            return [
                'hour'      => $start->format('H:00'),
                'incidents' => (clone $incidentQuery)->whereBetween('incident_time', [$start, $end])->count(),
                'checkins'  => (clone $checkInQuery)->whereBetween('captured_at', [$start, $end])->count(),
            ];
        });

        return response()->json(['data' => $hours]);
    }

    public function status(Request $request)
    {
        return response()->json([
            'status'          => 'live',
            'server_time'     => now()->toIso8601String(),
        ]);
    }

    /**
     * Incidents visible to the user: the whole jurisdiction for platform/state
     * master admins, the assigned LGAs for state admins, and own reports for
     * observers.
     */
    private function scopedIncidents(User $user): Builder
    {
        $query = Incident::query();

        if ($this->isPlatformWide($user)) {
            return $query;
        }

        if ($user->isObserverLike()) {
            return $query->where('reporter_id', $user->id);
        }

        return app(GeographicScope::class)->applyToIncidents($query, $user);
    }

    /**
     * Check-ins visible to the user, scoped through their polling units so a
     * state admin never sees activity outside their assigned LGAs.
     */
    private function scopedCheckIns(User $user): Builder
    {
        $query = ObserverCheckIn::query();

        if ($this->isPlatformWide($user)) {
            return $query;
        }

        if ($user->isObserverLike()) {
            return $query->where('observer_id', $user->id);
        }

        return $query->whereHas('pollingUnit', fn (Builder $units) => app(GeographicScope::class)->applyToPollingUnits($units, $user));
    }

    /**
     * Polling units within the user's jurisdiction.
     */
    private function scopedPollingUnits(User $user): Builder
    {
        $query = PollingUnit::query();

        if ($this->isPlatformWide($user)) {
            return $query;
        }

        return app(GeographicScope::class)->applyToPollingUnits($query, $user);
    }

    /**
     * Observers within the user's jurisdiction. State admins only see observers
     * assigned to a polling unit inside their LGAs.
     */
    private function scopedObservers(User $user): Builder
    {
        $query = User::role(User::OBSERVER_ROLE_TYPES);

        if ($this->isPlatformWide($user)) {
            return $query;
        }

        if ($user->isObserverLike()) {
            return $query->whereKey($user->id);
        }

        if ($user->role_type === 'state_admin') {
            $lgaIds = app(GeographicScope::class)->assignedLgaIds($user) ?? collect();

            return $query->where('tenant_id', $user->tenant_id)
                ->where('state_id', $user->state_id)
                ->whereHas('assignments.pollingUnit.ward', fn (Builder $wards) => $wards->whereIn('lga_id', $lgaIds));
        }

        // State master admin (and any other state-scoped admin): the whole state.
        return $query->where('tenant_id', $user->tenant_id)
            ->where('state_id', $user->state_id);
    }

    private function isPlatformWide(User $user): bool
    {
        return in_array($user->role_type, self::PLATFORM_WIDE_ROLES, true);
    }
}
