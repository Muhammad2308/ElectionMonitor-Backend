<?php

namespace App\Modules\Authentication\Controllers;

use App\Http\Controllers\Controller;
use App\Modules\Elections\Models\StateAdminInvitation;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Validation\ValidationException;

class StateAdminInvitationController extends Controller
{
    public function accept(Request $request)
    {
        $data = $request->validate([
            'token' => ['required', 'string', 'size:64'],
            'password' => ['required', 'string', 'min:8', 'confirmed'],
        ]);

        $result = DB::transaction(function () use ($data) {
            $invitation = StateAdminInvitation::query()
                ->where('token_hash', hash('sha256', $data['token']))
                ->where('status', 'pending')
                ->lockForUpdate()
                ->first();

            if (! $invitation || now()->greaterThan($invitation->expires_at)) {
                throw ValidationException::withMessages([
                    'token' => ['This invitation link is invalid or has expired. Ask the platform administrator to resend it.'],
                ]);
            }

            $user = $invitation->user()->lockForUpdate()->first();
            if (! $user || $user->status !== 'pending') {
                throw ValidationException::withMessages([
                    'token' => ['This invitation is no longer available. Contact the platform administrator.'],
                ]);
            }

            $user->forceFill([
                'password' => Hash::make($data['password']),
                'status' => 'active',
                'email_verified_at' => now(),
            ])->save();

            $invitation->forceFill([
                'status' => 'accepted',
                'token_hash' => null,
                'accepted_at' => now(),
            ])->save();

            return $user;
        });

        return response()->json([
            'message' => 'Your email is verified and your State Master Administrator account is active. You can now sign in.',
            'email' => $result->email,
        ]);
    }
}
