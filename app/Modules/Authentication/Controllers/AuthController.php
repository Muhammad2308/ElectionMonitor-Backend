<?php

namespace App\Modules\Authentication\Controllers;

use App\Http\Controllers\Controller;
use App\Modules\Authentication\Requests\LoginRequest;
use App\Modules\Authentication\Resources\UserResource;
use App\Modules\Authentication\Services\TokenService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Hash;
use Illuminate\Validation\ValidationException;

class AuthController extends Controller
{
    public function __construct(protected TokenService $tokenService) {}

    public function login(LoginRequest $request)
    {
        $user = $this->tokenService->validateCredentials(
            $request->email,
            $request->password
        );

        setPermissionsTeamId($user->tenant_id ?? 0);

        $token = $this->tokenService->createToken(
            $user,
            $request->device_name ?? 'Observer Device',
            $request->device_id
        );

        $user->update(['last_login_at' => now()]);

        return response()->json([
            'user'  => new UserResource($user->load(['state', 'lga'])),
            'token' => $token,
        ]);
    }

    public function changeInitialPassword(Request $request)
    {
        $data = $request->validate([
            'current_password' => ['required', 'string'],
            'password'         => ['required', 'string', 'min:8', 'max:255', 'confirmed', 'different:current_password'],
        ], [
            'password.different' => 'Your new password must be different from your temporary password.',
        ]);

        $user = $request->user();
        if (! Hash::check($data['current_password'], $user->password)) {
            throw ValidationException::withMessages([
                'current_password' => ['The temporary password you entered is incorrect.'],
            ]);
        }

        $user->forceFill([
            'password'             => Hash::make($data['password']),
            'must_change_password' => false,
        ])->save();

        setPermissionsTeamId($user->tenant_id ?? 0);

        return response()->json([
            'message' => 'Your password has been updated.',
            'user'    => new UserResource($user->load(['state', 'lga'])),
        ]);
    }

    public function logout(Request $request)
    {
        $request->user()->currentAccessToken()->delete();

        return response()->json(['message' => 'Logged out successfully.']);
    }
}