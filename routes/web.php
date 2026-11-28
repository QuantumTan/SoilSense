<?php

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
Route::get('/dashboard', [SoilSenseController::class, 'dashboard'])->name('dashboard');
Route::get('/analysis', [SoilSenseController::class, 'analysis'])->name('analysis');
Route::post('/analysis', [SoilSenseController::class, 'storeSample'])->name('sample.store');
Route::get('/locations/search', [LocationController::class, 'search'])
    ->middleware('throttle:30,1')
    ->name('locations.search');
Route::get('/locations/reverse', [LocationController::class, 'reverse'])
    ->middleware('throttle:30,1')
    ->name('locations.reverse');
Route::get('/crops', [SoilSenseController::class, 'crops'])->name('crops');
Route::post('/crops/location', [LocationController::class, 'updateLatestLocation'])->name('crops.location.update');
Route::get('/crops/{name}', [SoilSenseController::class, 'cropDetail'])->name('crop.detail');
Route::get('/report/{id?}', [SoilSenseController::class, 'report'])->name('report');
Route::post('/report/{id}/fertilizer', [SoilSenseController::class, 'refreshFertilizer'])->name('report.fertilizer.refresh');
Route::post('/report/{id}/crop', [SoilSenseController::class, 'refreshCropRecommendation'])->name('report.crop.refresh');
Route::get('/history', [SoilSenseController::class, 'history'])->name('history');
Route::get('/reports', [SoilSenseController::class, 'reports'])->name('reports');
Route::get('/device', [SoilSenseController::class, 'device'])->name('device');

// Settings Module Routes
Route::get('/settings', [SettingsController::class, 'index'])->name('settings');
Route::post('/settings/profile', [SettingsController::class, 'updateProfile'])->name('settings.profile');
Route::post('/settings/security', [SettingsController::class, 'updateSecurity'])->name('settings.security');
Route::post('/settings/preferences', [SettingsController::class, 'updatePreferences'])->name('settings.preferences');
Route::get('/settings/export/samples', [SettingsController::class, 'exportSamples'])->name('settings.export.samples');
Route::get('/settings/export/crops', [SettingsController::class, 'exportCrops'])->name('settings.export.crops');
