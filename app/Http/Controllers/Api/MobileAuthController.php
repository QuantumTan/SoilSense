<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\AuthController;
use App\Http\Controllers\Controller;
use App\Http\Requests\LoginRequest;
use App\Http\Requests\RegisterRequest;
use App\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Hash;
use Symfony\Component\HttpFoundation\Response;

class MobileAuthController extends Controller
{
    public function login(LoginRequest $request): JsonResponse
    {
        $validated = $request->validated();
        $deviceName = trim((string) ($request->input('device_name', '')));
        $tokenName = $deviceName !== '' ? substr($deviceName, 0, 100) : 'soilsense-mobile';

        $user = User::where('email', $validated['email'])->first();

        if (!$user || !Hash::check($validated['password'], $user->password)) {
            return response()->json([
                'success' => false,
                'message' => 'Invalid email or password.',
                'code' => 'INVALID_CREDENTIALS',
            ], Response::HTTP_UNAUTHORIZED);
        }

        $token = $user->createToken($tokenName)->plainTextToken;

        return response()->json([
            'success' => true,
            'data' => [
                'token' => $token,
                'token_type' => 'Bearer',
                'user' => $this->formatUser($user),
            ],
        ]);
    }

    public function register(RegisterRequest $request): JsonResponse
    {
        $validated = $request->validated();
        $deviceName = trim((string) ($validated['device_name'] ?? ''));
        $tokenName = $deviceName !== '' ? $deviceName : 'soilsense-mobile';

        $userData = [
            'name' => $validated['name'],
            'email' => $validated['email'],
            'password' => Hash::make($validated['password']),
            'phone' => $validated['phone'] ?? null,
            'preferences' => AuthController::DEFAULT_PREFERENCES,
        ];

        if (!empty($validated['role'])) {
            $userData['role'] = $validated['role'];
        }
        if (!empty($validated['organization'])) {
            $userData['organization'] = $validated['organization'];
        }
        if (!empty($validated['region'])) {
            $userData['region'] = $validated['region'];
        }

        $user = User::create($userData);
        $token = $user->createToken($tokenName)->plainTextToken;

        return response()->json([
            'success' => true,
            'data' => [
                'token' => $token,
                'token_type' => 'Bearer',
                'user' => $this->formatUser($user),
            ],
        ], Response::HTTP_CREATED);
    }

    public function logout(Request $request): JsonResponse
    {
        $token = $request->user()?->currentAccessToken();
        if ($token && method_exists($token, 'delete')) {
            $token->delete();
        }

        return response()->json([
            'success' => true,
            'message' => 'Logged out successfully.',
        ]);
    }

    public function me(Request $request): JsonResponse
    {
        return response()->json([
            'success' => true,
            'data' => $this->formatUser($request->user()),
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    protected function formatUser(User $user): array
    {
        return [
            'id' => $user->id,
            'name' => $user->name,
            'email' => $user->email,
            'role' => $user->role,
            'organization' => $user->organization,
            'region' => $user->region,
            'phone' => $user->phone,
            'avatar_url' => $user->avatar_url,
            'preferences' => $user->preferences ?? AuthController::DEFAULT_PREFERENCES,
        ];
    }
}
