<?php

use App\Http\Controllers\AuthController;
use App\Http\Controllers\LocationController;
use App\Http\Controllers\SettingsController;
use App\Http\Controllers\SoilSenseController;
use Illuminate\Support\Facades\Route;

/*
|--------------------------------------------------------------------------
| SoilSense Web Routes
|--------------------------------------------------------------------------
*/

Route::get('/', [SoilSenseController::class, 'landing'])->name('landing');

Route::middleware('guest')->group(function () {
    Route::get('/login', [AuthController::class, 'showLogin'])->name('login');
    Route::post('/login', [AuthController::class, 'login'])
        ->middleware('throttle:5,1,web-login')
        ->name('login.attempt');
    Route::get('/register', [AuthController::class, 'showRegister'])->name('register');
    Route::post('/register', [AuthController::class, 'register'])
        ->middleware('throttle:10,1,web-register')
        ->name('register.store');
});

Route::middleware(['auth'])->group(function () {
    Route::post('/logout', [AuthController::class, 'logout'])->name('logout');

    Route::get('/dashboard', [SoilSenseController::class, 'dashboard'])->name('dashboard');
    Route::get('/analysis', [SoilSenseController::class, 'analysis'])->name('analysis');
    Route::post('/analysis', [SoilSenseController::class, 'storeSample'])->name('sample.store');

    Route::get('/locations/search', [LocationController::class, 'search'])
        ->middleware('throttle:30,1,web-locations-search')
        ->name('locations.search');
    Route::get('/locations/reverse', [LocationController::class, 'reverse'])
        ->middleware('throttle:30,1,web-locations-reverse')
        ->name('locations.reverse');

    Route::get('/crops', [SoilSenseController::class, 'crops'])->name('crops');
    Route::post('/crops/location', [LocationController::class, 'updateLatestLocation'])->name('crops.location.update');
    Route::get('/crops/{name}', [SoilSenseController::class, 'cropDetail'])->name('crop.detail');

    Route::get('/report/{id?}', [SoilSenseController::class, 'report'])->name('report');
    Route::post('/report/{id}/fertilizer', [SoilSenseController::class, 'refreshFertilizer'])
        ->middleware('throttle:20,1,web-report-fert')
        ->name('report.fertilizer.refresh');
    Route::post('/report/{id}/crop', [SoilSenseController::class, 'refreshCropRecommendation'])
        ->middleware('throttle:20,1,web-report-crop')
        ->name('report.crop.refresh');

    Route::get('/history', [SoilSenseController::class, 'history'])->name('history');
    Route::get('/reports', [SoilSenseController::class, 'reports'])->name('reports');
    Route::get('/device', [SoilSenseController::class, 'device'])->name('device');
    Route::post('/device/simulate', [SoilSenseController::class, 'simulateDevice'])
        ->middleware('throttle:30,1,web-device-simulate')
        ->name('device.simulate');

    // Settings Module Routes
    Route::get('/settings', [SettingsController::class, 'index'])->name('settings');
    Route::post('/settings/profile', [SettingsController::class, 'updateProfile'])
        ->middleware('throttle:10,1,web-settings-profile')
        ->name('settings.profile');
    Route::post('/settings/security', [SettingsController::class, 'updateSecurity'])
        ->middleware('throttle:5,1,web-settings-security')
        ->name('settings.security');
    Route::post('/settings/preferences', [SettingsController::class, 'updatePreferences'])
        ->middleware('throttle:20,1,web-settings-preferences')
        ->name('settings.preferences');
    Route::get('/settings/export/samples', [SettingsController::class, 'exportSamples'])
        ->middleware('throttle:10,1,web-export-samples')
        ->name('settings.export.samples');
    Route::get('/settings/export/crops', [SettingsController::class, 'exportCrops'])
        ->middleware('throttle:10,1,web-export-crops')
        ->name('settings.export.crops');
});
