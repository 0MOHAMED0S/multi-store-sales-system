<?php

namespace App\Http\Controllers\Api;

use App\Auth\BearerTokenGuard;
use App\Http\Controllers\Controller;
use App\Http\Requests\LoginRequest;
use App\Http\Resources\EmployeeResource;
use App\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Hash;

class AuthController extends Controller
{
    public function login(LoginRequest $request): JsonResponse
    {
        $user = User::query()
            ->with('store')
            ->where('email', $request->validated('email'))
            ->first();

        if ($user === null || ! Hash::check($request->validated('password'), $user->password)) {
            return response()->json([
                'message' => 'Invalid credentials.',
                'error_code' => 'INVALID_CREDENTIALS',
            ], 401);
        }

        if (! $user->is_active || $user->store === null || ! $user->store->is_active) {
            return response()->json([
                'message' => 'Employee account or assigned store is inactive.',
                'error_code' => 'STORE_ACCESS_DENIED',
            ], 403);
        }

        $plainToken = $user->issueToken(
            name: $request->validated('device_name') ?? 'api-login',
            abilities: ['*'],
        );

        return response()->json([
            'data' => [
                'token' => $plainToken,
                'token_type' => 'Bearer',
                'employee' => new EmployeeResource($user),
            ],
        ]);
    }

    public function me(Request $request): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();
        $user->loadMissing('store');

        return response()->json([
            'data' => [
                'employee' => new EmployeeResource($user),
            ],
        ]);
    }

    public function logout(Request $request): JsonResponse
    {
        $guard = Auth::guard('api');
        if ($guard instanceof BearerTokenGuard) {
            $guard->currentAccessToken()?->delete();
        }

        return response()->json([
            'message' => 'Logged out successfully.',
        ]);
    }
}
