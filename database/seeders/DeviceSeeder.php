<?php

namespace Database\Seeders;

use App\Models\IotDevice;
use App\Models\User;
use Illuminate\Database\Seeder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;

class DeviceSeeder extends Seeder
{
    public function run(): void
    {
        $user = User::where('email', 'juan@example.edu.ph')->first() ?? User::first();

        $devices = [
            [
                'device_uid' => 'ESP32-01',
                'name' => 'Primary soil station',
                'status' => 'online',
                'location' => 'Demo Plot A, Laguna',
                'is_demo' => true,
                'env_key' => 'DEMO_ESP32_01_TOKEN',
                'last_seen_at' => Carbon::now()->subMinutes(2),
            ],
            [
                'device_uid' => 'ESP32-02',
                'name' => 'Field Station 02',
                'status' => 'offline',
                'location' => 'North Field',
                'is_demo' => true,
                'env_key' => 'DEMO_ESP32_02_TOKEN',
                'last_seen_at' => Carbon::now()->subDays(3),
            ],
        ];

        foreach ($devices as $def) {
            $envKey = $def['env_key'];
            $plainToken = trim((string) env($envKey, ''));

            if ($plainToken === '' && app()->environment(['local', 'testing'])) {
                $plainToken = Str::random(32);
                $this->command?->warn("DeviceSeeder: generated temporary {$def['device_uid']} token (set {$envKey} in .env to persist): {$plainToken}");
            }

            $device = IotDevice::firstOrNew(['device_uid' => $def['device_uid']]);
            $device->user_id = $user?->id;
            $device->name = $def['name'];
            $device->status = $def['status'];
            $device->location = $def['location'];
            $device->is_demo = $def['is_demo'];
            $device->last_seen_at = $def['last_seen_at'];

            if ($plainToken !== '') {
                // Matches App\Models\IotDevice::hashToken() without requiring api_token_hash in $fillable
                $device->api_token_hash = hash_hmac('sha256', $plainToken, (string) config('app.key'));
            }

            $device->save();
        }
    }
}
