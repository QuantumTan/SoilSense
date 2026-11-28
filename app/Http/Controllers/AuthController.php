<?php

namespace App\Http\Controllers;

use App\Http\Requests\LoginRequest;
use App\Http\Requests\RegisterRequest;
use App\Models\User;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Hash;
use Illuminate\View\View;

class AuthController extends Controller
{
    public const DEFAULT_PREFERENCES = [
        'temp_unit' => 'C',
        'moisture_unit' => '% VWC',
        'ec_unit' => 'mS/cm',
        'ph_precision' => '1',
        'default_location' => 'Demo Farm, Laguna',
        'default_testing_method' => 'Sensor Probe + DA Lab',
        'sample_prefix' => 'SS',
        'auto_timestamp' => true,
        'recommendation_tier' => 'balanced',
        'missing_data_policy' => 'flag_uncalibrated',
        'active_device_id' => 'ESP32-01',
        'sync_interval_seconds' => 60,
    ];

    public function showLogin(): View
    {
        return view('auth.login', [
            'title' => 'Sign In',
        ]);
    }

    public function login(LoginRequest $request): RedirectResponse
    {
        $credentials = $request->only('email', 'password');
        $remember = $request->boolean('remember');

        if (!Auth::attempt($credentials, $remember)) {
            return back()
                ->withErrors(['email' => 'The provided credentials do not match our records.'])
                ->onlyInput('email');
        }

        $request->session()->regenerate();

        return redirect()->intended(route('dashboard'));
    }

    public function showRegister(): View
    {
        return view('auth.register', [
            'title' => 'Create Account',
        ]);
    }

    public function register(RegisterRequest $request): RedirectResponse
    {
        $validated = $request->validated();

        $userData = [
            'name' => $validated['name'],
            'email' => $validated['email'],
            'password' => Hash::make($validated['password']),
            'phone' => $validated['phone'] ?? null,
            'preferences' => self::DEFAULT_PREFERENCES,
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

        Auth::login($user);
        $request->session()->regenerate();

        return redirect()->route('dashboard')
            ->with('status', 'Account created! Welcome to SoilSense.');
    }

    public function logout(Request $request): RedirectResponse
    {
        Auth::logout();

        $request->session()->invalidate();
        $request->session()->regenerateToken();

        return redirect()->route('landing');
    }
}
