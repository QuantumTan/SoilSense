<?php

use App\Http\Controllers\Api\MobileApiController;
use App\Http\Controllers\Api\MobileAuthController;
use App\Http\Controllers\Api\SensorReadingApiController;
use App\Http\Middleware\AuthenticateDevice;
use Illuminate\Support\Facades\Route;

/*
|--------------------------------------------------------------------------
| API Routes - SoilSense IoT Telemetry Ingestion & Mobile API
|--------------------------------------------------------------------------
|
| Version 1 routes for ESP32 microcontroller communication and data ingestion,
| as well as Sanctum-authenticated REST API endpoints consumed by the Flutter
| mobile application.
|
*/

Route::prefix('v1')->group(function () {
    // ESP32 Telemetry Ingestion (Device token auth)
    Route::post('/readings', [SensorReadingApiController::class, 'store'])
        ->middleware([AuthenticateDevice::class, 'throttle:60,1,iot-readings'])
        ->name('api.v1.readings.store');

    // Flutter Mobile Application Endpoints
    Route::prefix('mobile')->group(function () {
        // Public Mobile Authentication Routes
        Route::post('/auth/login', [MobileAuthController::class, 'login'])
            ->middleware('throttle:10,1,mobile-auth-login')
            ->name('api.v1.mobile.auth.login');
        Route::post('/auth/register', [MobileAuthController::class, 'register'])
            ->middleware('throttle:10,1,mobile-auth-register')
            ->name('api.v1.mobile.auth.register');

        // Sanctum-Authenticated Mobile Endpoints
        Route::middleware(['auth:sanctum', 'throttle:120,1,mobile-api'])->group(function () {
            Route::post('/auth/logout', [MobileAuthController::class, 'logout'])
                ->name('api.v1.mobile.auth.logout');
            Route::get('/auth/me', [MobileAuthController::class, 'me'])
                ->name('api.v1.mobile.auth.me');

            Route::get('/dashboard', [MobileApiController::class, 'dashboard'])->name('api.v1.mobile.dashboard');
            Route::get('/telemetry/latest', [MobileApiController::class, 'latestTelemetry'])->name('api.v1.mobile.telemetry.latest');
            Route::get('/telemetry/history', [MobileApiController::class, 'telemetryHistory'])->name('api.v1.mobile.telemetry.history');
            Route::get('/crops', [MobileApiController::class, 'crops'])->name('api.v1.mobile.crops');
            Route::get('/crops/{name}', [MobileApiController::class, 'cropDetail'])->name('api.v1.mobile.crops.detail');
            Route::get('/samples', [MobileApiController::class, 'samples'])->name('api.v1.mobile.samples');
            Route::post('/samples', [MobileApiController::class, 'storeSample'])->name('api.v1.mobile.samples.store');
            Route::get('/assessments/{id}', [MobileApiController::class, 'showAssessment'])->name('api.v1.mobile.assessments.show');
            Route::get('/reports', [MobileApiController::class, 'reports'])->name('api.v1.mobile.reports');
            Route::get('/reports/{id}', [MobileApiController::class, 'showReport'])->name('api.v1.mobile.reports.show');
            Route::get('/devices', [MobileApiController::class, 'devices'])->name('api.v1.mobile.devices');
            Route::get('/devices/{id}', [MobileApiController::class, 'showDevice'])->name('api.v1.mobile.devices.show');

            Route::get('/samples/{id}/fertilizer', [MobileApiController::class, 'sampleFertilizer'])
                ->name('api.v1.mobile.samples.fertilizer');
            Route::post('/samples/{id}/fertilizer', [MobileApiController::class, 'storeSampleFertilizer'])
                ->middleware('throttle:20,1,mobile-fert-write')
                ->name('api.v1.mobile.samples.fertilizer.store');
            Route::get('/samples/{id}/crop-recommendation', [MobileApiController::class, 'sampleCropRecommendation'])
                ->name('api.v1.mobile.samples.crop');
            Route::post('/samples/{id}/crop-recommendation', [MobileApiController::class, 'storeSampleCropRecommendation'])
                ->middleware('throttle:20,1,mobile-crop-write')
                ->name('api.v1.mobile.samples.crop.store');
        });
    });
});
