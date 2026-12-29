<?php

namespace App\Modules\Authentication\Controllers;

use App\Http\Controllers\Controller;
use App\Modules\Authentication\Support\ActiveState;
use App\Modules\ReferenceData\Models\State;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * Lets a multi-state master admin see (and set the default of) the states they
 * may operate. The active state itself is sent per request via the
 * `X-Active-State` header and validated by ResolveActiveState.
 */
class StateScopeController extends Controller
{
    public function index(Request $request)
    {
        $user = $request->user();
        $allowedIds = $user->allowedStateIds();

        $states = State::query()
            ->whereIn('id', $allowedIds)
            ->orderBy('name')
            ->get(['id', 'name', 'iso_code'])
            ->map(fn ($state) => [
                'id' => (int) $state->id,
                'name' => $state->name,
                'iso_code' => $state->iso_code,
                'is_default' => (int) $state->id === $user->defaultStateId(),
            ])
            ->values();

        return response()->json([
            'data' => [
                'active_state_id' => ActiveState::id(),
                'default_state_id' => $user->defaultStateId(),
                'states' => $states,
            ],
        ]);
    }

    public function setActive(Request $request)
    {
        $data = $request->validate([
            'state_id' => ['required', 'integer', 'exists:states,id'],
        ]);

        $user = $request->user();
        $stateId = (int) $data['state_id'];

        abort_unless(
            $user->tenant_id === null || in_array($stateId, $user->allowedStateIds(), true),
            403,
            'You do not have access to this state.'
        );

        DB::transaction(function () use ($user, $stateId) {
            $user->stateScopes()->update(['is_default' => false]);

            $user->stateScopes()->updateOrCreate(
                ['state_id' => $stateId],
                [
                    'user_id' => $user->id,
                    'tenant_id' => $user->tenant_id,
                    'is_default' => true,
                ]
            );
        });

        return response()->json([
            'message' => 'Active state updated.',
            'data' => ['default_state_id' => $stateId],
        ]);
    }
}
