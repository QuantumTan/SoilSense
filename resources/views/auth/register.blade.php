<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <meta name="csrf-token" content="{{ csrf_token() }}">
    <title>{{ $title ?? 'Create Account' }} | SoilSense IoT Platform</title>
    <link rel="preconnect" href="https://fonts.googleapis.com">
    <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
    <link href="https://fonts.googleapis.com/css2?family=Inter:wght@400;500;600;700&family=Manrope:wght@600;700;800&display=swap" rel="stylesheet" media="print" onload="this.media='all'">
    <noscript><link href="https://fonts.googleapis.com/css2?family=Inter:wght@400;500;600;700&family=Manrope:wght@600;700;800&display=swap" rel="stylesheet"></noscript>
    @vite(['resources/css/app.css', 'resources/js/app.js'])
</head>
<body class="auth-body">
    <a href="#main-content" class="skip-link">Skip to registration form</a>

    <header class="auth-topbar">
        <a href="{{ route('landing') }}" class="logo">
            <span class="logo-mark"><x-icon name="logo" :size="23" /></span>
            <span>SoilSense</span>
        </a>
        <a href="{{ route('landing') }}" class="btn btn-ghost">Back to overview</a>
    </header>

    <main class="auth-main" id="main-content" tabindex="-1">
        <section class="auth-shell" aria-label="SoilSense account registration">
            <div class="auth-aside">
                <div>
                    <span class="section-kicker">New researcher workspace</span>
                    <h1>Track every sample, plot coordinate, and sensor probe accurately.</h1>
                    <p>Create your personal SoilSense account so soil samples, fertilizer schedules, and IoT device records remain isolated to your workspace.</p>

                    <div class="auth-points">
                        <div class="auth-point">
                            <x-icon name="check" :size="16" />
                            <span>Isolated sample history, comparison tools, and UTF-8 CSV exports.</span>
                        </div>
                        <div class="auth-point">
                            <x-icon name="check" :size="16" />
                            <span>Automatic GPS and town geocoding paired with seasonal climate context.</span>
                        </div>
                        <div class="auth-point">
                            <x-icon name="check" :size="16" />
                            <span>Transparent calibration checks flagging raw sensor readings clearly.</span>
                        </div>
                    </div>
                </div>

                <div class="auth-aside-note">
                    Passwords require at least 8 characters and are stored with strong one-way hashing.
                </div>
            </div>

            <div class="auth-panel">
                <div class="auth-panel-head">
                    <h2>Create your SoilSense account</h2>
                    <p>Set up your profile to access the SoilSense field workspace.</p>
                </div>

                @if($errors->any())
                    <div class="notice error" role="alert">
                        <x-icon name="alert" :size="18" />
                        <div>
                            <b>Please review the form errors below:</b>
                            <ul>
                                @foreach($errors->all() as $error)
                                    <li>{{ $error }}</li>
                                @endforeach
                            </ul>
                        </div>
                    </div>
                @endif

                @php
                    $registerAction = \Illuminate\Support\Facades\Route::has('register.store') ? route('register.store') : url('/register');
                    $loginHref = \Illuminate\Support\Facades\Route::has('login') ? route('login') : url('/login');
                    $roles = ['Agricultural Researcher', 'Agronomist', 'Farmer', 'Soil Scientist', 'Student', 'Laboratory Technician', 'Extension Officer'];
                    $regions = [
                        'CALABARZON', 'Central Luzon', 'Ilocos Region', 'Cagayan Valley',
                        'Bicol Region', 'Western Visayas', 'Central Visayas', 'Eastern Visayas',
                        'Davao Region', 'Northern Mindanao', 'SOCCSKSARGEN', 'Caraga',
                        'BARMM', 'Cordillera Administrative Region (CAR)', 'National Capital Region (NCR)',
                    ];
                @endphp

                <form method="POST" action="{{ $registerAction }}" class="auth-form" id="registerForm" data-submit-lock="Creating account...">
                    @csrf

                    <label class="auth-field" for="registerName">
                        <span>Full name <span class="required-mark">*</span></span>
                        <input
                            type="text"
                            id="registerName"
                            name="name"
                            value="{{ old('name') }}"
                            required
                            autofocus
                            autocomplete="name"
                            placeholder="Your full name"
                        >
                        @error('name') <span class="field-error">{{ $message }}</span> @enderror
                    </label>

                    <label class="auth-field" for="registerEmail">
                        <span>Email address <span class="required-mark">*</span></span>
                        <input
                            type="email"
                            id="registerEmail"
                            name="email"
                            value="{{ old('email') }}"
                            required
                            autocomplete="email"
                            placeholder="name@institution.edu.ph"
                        >
                        @error('email') <span class="field-error">{{ $message }}</span> @enderror
                    </label>

                    <div class="auth-row-2">
                        <label class="auth-field" for="registerRole">
                            <span>Role (optional)</span>
                            <select id="registerRole" name="role">
                                <option value="">Select a role</option>
                                @foreach($roles as $roleOption)
                                    <option value="{{ $roleOption }}" {{ old('role') === $roleOption ? 'selected' : '' }}>{{ $roleOption }}</option>
                                @endforeach
                            </select>
                            @error('role') <span class="field-error">{{ $message }}</span> @enderror
                        </label>

                        <label class="auth-field" for="registerRegion">
                            <span>Region (optional)</span>
                            <select id="registerRegion" name="region">
                                <option value="">Select region</option>
                                @foreach($regions as $regionOption)
                                    <option value="{{ $regionOption }}" {{ old('region') === $regionOption ? 'selected' : '' }}>{{ $regionOption }}</option>
                                @endforeach
                            </select>
                            @error('region') <span class="field-error">{{ $message }}</span> @enderror
                        </label>
                    </div>

                    <label class="auth-field" for="registerOrganization">
                        <span>Organization or farm name (optional)</span>
                        <input
                            type="text"
                            id="registerOrganization"
                            name="organization"
                            value="{{ old('organization') }}"
                            autocomplete="organization"
                            placeholder="e.g. University Research Farm"
                        >
                        @error('organization') <span class="field-error">{{ $message }}</span> @enderror
                    </label>

                    <div class="auth-row-2">
                        <label class="auth-field" for="registerPassword">
                            <span>Password <span class="required-mark">*</span></span>
                            <input
                                type="password"
                                id="registerPassword"
                                name="password"
                                required
                                minlength="8"
                                autocomplete="new-password"
                                placeholder="Minimum 8 characters"
                            >
                            @error('password') <span class="field-error">{{ $message }}</span> @enderror
                        </label>

                        <label class="auth-field" for="registerPasswordConfirm">
                            <span>Confirm password <span class="required-mark">*</span></span>
                            <input
                                type="password"
                                id="registerPasswordConfirm"
                                name="password_confirmation"
                                required
                                minlength="8"
                                autocomplete="new-password"
                                placeholder="Re-type password"
                            >
                        </label>
                    </div>

                    <button type="submit" class="btn btn-primary btn-block auth-submit" id="registerSubmitBtn">
                        Create SoilSense account
                    </button>
                </form>

                <div class="auth-footer">
                    <span>Already have an account?</span>
                    <a href="{{ $loginHref }}">Sign in instead</a>
                </div>
            </div>
        </section>
    </main>
</body>
</html>
