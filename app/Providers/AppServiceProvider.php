<?php

namespace App\Providers;

use App\Models\IotDevice;
use App\Models\User;
use Illuminate\Support\Facades\View;
use Illuminate\Support\ServiceProvider;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        //
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        View::composer(['layouts.app', 'report'], function ($view): void {
            $attributes = app()->bound('request') ? request()->attributes : null;

            $user = $view->offsetExists('currentUser')
                ? $view->getData()['currentUser']
                : null;

            if (!$view->offsetExists('currentUser')) {
                if ($attributes && $attributes->has('soilsense.current_user')) {
                    $user = $attributes->get('soilsense.current_user');
                } else {
                    try {
                        $user = User::first();
                    } catch (\Throwable) {
                        $user = null;
                    }
                    $attributes?->set('soilsense.current_user', $user);
                }
                $view->with('currentUser', $user);
            }

            if (!$view->offsetExists('sidebarDevice')) {
                if ($attributes && $attributes->has('soilsense.sidebar_device')) {
                    $device = $attributes->get('soilsense.sidebar_device');
                } else {
                    try {
                        $device = IotDevice::orderByRaw("CASE WHEN device_uid = 'ESP32-01' THEN 0 ELSE 1 END")
                            ->orderBy('id')
                            ->first();
                    } catch (\Throwable) {
                        $device = null;
                    }
                    $attributes?->set('soilsense.sidebar_device', $device);
                }
                $view->with('sidebarDevice', $device);
            }
        });
    }
}
