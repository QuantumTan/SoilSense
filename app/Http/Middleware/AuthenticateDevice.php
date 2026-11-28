<?php

namespace App\Http\Middleware;

use App\Models\IotDevice;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class AuthenticateDevice
{
    /**
     * Handle an incoming request from an IoT device.
     */
    public function handle(Request $request, Closure $next): Response
    {
        $token = $request->bearerToken() ?: $request->header('X-Device-Token');

        if (!is_string($token) || trim($token) === '') {
            return response()->json([
                'success' => false,
                'error' => 'Unauthorized: Missing device authentication token.',
                'code' => 'AUTH_TOKEN_MISSING',
            ], Response::HTTP_UNAUTHORIZED);
        }

        $tokenHash = IotDevice::hashToken($token);

        $device = IotDevice::where('api_token_hash', $tokenHash)->first();

        if (
            !$device
            || !is_string($device->api_token_hash)
            || !hash_equals($device->api_token_hash, $tokenHash)
        ) {
            return response()->json([
                'success' => false,
                'error' => 'Unauthorized: Invalid device authentication token.',
                'code' => 'AUTH_TOKEN_INVALID',
            ], Response::HTTP_UNAUTHORIZED);
        }

        $request->attributes->set('authenticated_device', $device);

        return $next($request);
    }
}
