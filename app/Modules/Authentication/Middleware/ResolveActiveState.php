<?php

namespace App\Modules\Authentication\Middleware;

use App\Modules\Authentication\Support\ActiveState;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Schema;
use Symfony\Component\HttpFoundation\Response;

/**
 * Resolves which state the authenticated user is currently operating as.
 *
 * A multi-state master admin sends `X-Active-State: <state_id>`; the value is
 * validated against their grants (user_state_scopes + their own state) so a
 * client can never act on a state it does not own. Without the header the
 * user's default state is used. The resolved id is exposed via ActiveState.
 */
class ResolveActiveState
{
    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();

        if (! $user) {
            return $next($request);
        }

        // Platform administrators operate outside a single state context.
        $isPlatformUser = $user->tenant_id === null;
        $hasScopes = Schema::hasTable('user_state_scopes');

        $allowed = $hasScopes ? $user->allowedStateIds() : array_filter([$user->state_id !== null ? (int) $user->state_id : null]);
        $active = $user->defaultStateId();

        $header = $request->header('X-Active-State');

        if ($header !== null && $header !== '') {
            if (! ctype_digit((string) $header)) {
                return response()->json(['message' => 'Invalid active-state header.'], 422);
            }

            $requested = (int) $header;

            if (! $isPlatformUser && ! in_array($requested, $allowed, true)) {
                return response()->json([
                    'message' => 'You do not have access to this state.',
                ], 403);
            }

            $active = $requested;
        }

        ActiveState::set($active);
        $request->attributes->set('active_state_id', $active);

        return $next($request);
    }
}
