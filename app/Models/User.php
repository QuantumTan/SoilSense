<?php

namespace App\Models;

// use Illuminate\Contracts\Auth\MustVerifyEmail;
use Database\Factories\UserFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;
use Laravel\Sanctum\HasApiTokens;

class User extends Authenticatable
{
    /** @use HasFactory<UserFactory> */
    use HasApiTokens, HasFactory, Notifiable;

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

    /**
     * The attributes that are mass assignable.
     *
     * @var list<string>
     */
    protected $fillable = [
        'name',
        'email',
        'password',
        'role',
        'organization',
        'region',
        'phone',
        'avatar_url',
        'preferences',
    ];

    /**
     * The attributes that should be hidden for serialization.
     *
     * @var list<string>
     */
    protected $hidden = [
        'password',
        'remember_token',
    ];

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'email_verified_at' => 'datetime',
            'password' => 'hashed',
            'preferences' => 'array',
        ];
    }

    /**
     * Calculate 2-letter uppercase initials from user's full name
     */
    public function getInitialsAttribute(): string
    {
        $words = preg_split('/\s+/', trim($this->name ?? 'User'));
        if (count($words) >= 2) {
            return strtoupper(mb_substr($words[0], 0, 1) . mb_substr($words[count($words) - 1], 0, 1));
        }

        return strtoupper(mb_substr($this->name ?? 'US', 0, 2));
    }

    /**
     * Retrieve a specific user preference with an optional default
     */
    public function getPreference(string $key, mixed $default = null): mixed
    {
        $prefs = $this->preferences ?? [];
        return $prefs[$key] ?? $default;
    }

    /**
     * Set a preference key-value pair and persist to preferences JSON
     */
    public function setPreference(string $key, mixed $value): void
    {
        $prefs = $this->preferences ?? [];
        $prefs[$key] = $value;
        $this->preferences = $prefs;
    }

    public function soilSamples(): HasMany
    {
        return $this->hasMany(SoilSample::class, 'user_id');
    }

    public function iotDevices(): HasMany
    {
        return $this->hasMany(IotDevice::class, 'user_id');
    }
}
