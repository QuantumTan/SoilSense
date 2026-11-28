<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <meta name="csrf-token" content="{{ csrf_token() }}">
    <title>{{ $title ?? 'Sign In' }} | SoilSense IoT Platform</title>
    <link rel="preconnect" href="https://fonts.googleapis.com">
    <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
    <link href="https://fonts.googleapis.com/css2?family=Inter:wght@400;500;600;700&family=Manrope:wght@600;700;800&display=swap" rel="stylesheet" media="print" onload="this.media='all'">
    <noscript><link href="https://fonts.googleapis.com/css2?family=Inter:wght@400;500;600;700&family=Manrope:wght@600;700;800&display=swap" rel="stylesheet"></noscript>
    @vite(['resources/css/app.css', 'resources/js/app.js'])
</head>
<body class="auth-body">
    <a href="#main-content" class="skip-link">Skip to sign in form</a>

    <header class="auth-topbar">
        <a href="{{ route('landing') }}" class="logo">
            <span class="logo-mark"><x-icon name="logo" :size="23" /></span>
            <span>SoilSense</span>
        </a>
        <a href="{{ route('landing') }}" class="btn btn-ghost">Back to overview</a>
    </header>

    <main class="auth-main" id="main-content" tabindex="-1">
        <section class="auth-shell" aria-label="SoilSense sign in">
            <div class="auth-aside">
                <div>
                    <span class="section-kicker">Research workspace access</span>
                    <h1>Soil evidence, crop suitability, and field telemetry in one place.</h1>
                    <p>Sign in to manage your ESP32 soil nodes, register field samples, and inspect transparent FAO and ML climate advisories.</p>

                    <div class="auth-points">
                        <div class="auth-point">
                            <x-icon name="check" :size="16" />
                            <span>4-sensor telemetry logging across pH, EC, moisture, and temperature.</span>
                        </div>
                        <div class="auth-point">
                            <x-icon name="check" :size="16" />
                            <span>40 documented Southeast Asian and Philippine crop profiles.</span>
                        </div>
                        <div class="auth-point">
                            <x-icon name="check" :size="16" />
                            <span>72-hour Open-Meteo Rain Guard and post-fertilizer simulation.</span>
                        </div>
                    </div>
                </div>

                <div class="auth-aside-note">
                    Academic prototype only. Assessments remain preliminary and do not replace accredited laboratory soil testing.
                </div>
            </div>

            <div class="auth-panel">
                <div class="auth-panel-head">
                    <h2>Sign in to your account</h2>
                    <p>Enter your registered SoilSense email and password.</p>
                </div>

                @if(session('status'))
                    <div class="notice success" role="status">
                        <x-icon name="check" :size="18" />
                        <div>
                            <span>{{ session('status') }}</span>
                        </div>
                    </div>
                @endif

                @if($errors->any())
                    <div class="notice error" role="alert">
                        <x-icon name="alert" :size="18" />
                        <div>
                            <b>Unable to sign in</b>
                            <span>{{ $errors->first() }}</span>
                        </div>
                    </div>
                @endif

                @php
                    $loginAction = \Illuminate\Support\Facades\Route::has('login.attempt') ? route('login.attempt') : url('/login');
                    $registerHref = \Illuminate\Support\Facades\Route::has('register') ? route('register') : url('/register');
                @endphp

                <form method="POST" action="{{ $loginAction }}" class="auth-form" id="loginForm" data-submit-lock="Signing in...">
                    @csrf

                    <label class="auth-field" for="loginEmail">
                        <span>Email address <span class="required-mark">*</span></span>
                        <input
                            type="email"
                            id="loginEmail"
                            name="email"
                            value="{{ old('email') }}"
                            required
                            autofocus
                            autocomplete="email"
                            placeholder="name@institution.edu.ph"
                        >
                        @error('email') <span class="field-error">{{ $message }}</span> @enderror
                    </label>

                    <label class="auth-field" for="loginPassword">
                        <span>Password <span class="required-mark">*</span></span>
                        <input
                            type="password"
                            id="loginPassword"
                            name="password"
                            required
                            autocomplete="current-password"
                            placeholder="Enter your password"
                        >
                        @error('password') <span class="field-error">{{ $message }}</span> @enderror
                    </label>

                    <div class="auth-remember">
                        <label for="rememberMe">
                            <input type="checkbox" id="rememberMe" name="remember" value="1" {{ old('remember') ? 'checked' : '' }}>
                            <span>Keep me signed in on this device</span>
                        </label>
                    </div>

                    <button type="submit" class="btn btn-primary btn-block auth-submit" id="loginSubmitBtn">
                        Sign in to workspace
                    </button>
                </form>

                <div class="auth-footer">
                    <span>Need a workspace account?</span>
                    <a href="{{ $registerHref }}">Create an account</a>
                </div>
            </div>
        </section>
    </main>
</body>
</html>
