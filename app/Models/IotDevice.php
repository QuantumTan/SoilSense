<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;

class IotDevice extends Model
{
    use HasFactory;

    protected $table = 'iot_devices';

    protected $fillable = [
        'user_id',
        'device_uid',
        'name',
        'status',
        'location',
        'is_demo',
        'last_seen_at',
    ];

    protected $hidden = [
        'api_token_hash',
    ];

    protected $casts = [
        'is_demo' => 'boolean',
        'last_seen_at' => 'datetime',
    ];

    /**
     * Hash a plain device API token with the application key (HMAC-SHA256).
     */
    public static function hashToken(string $plainToken): string
    {
        return hash_hmac('sha256', $plainToken, (string) config('app.key'));
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class, 'user_id');
    }

    public function soilSamples(): HasMany
    {
        return $this->hasMany(SoilSample::class, 'device_id');
    }

    public function sensorReadings(): HasMany
    {
        return $this->hasMany(SensorReading::class, 'device_id');
    }

    public function latestReading(): HasOne
    {
        return $this->hasOne(SensorReading::class, 'device_id')->latestOfMany('recorded_at');
    }

    public function scopeOnline($query)
    {
        return $query->where('status', 'online');
    }

    public function scopePrototypes($query)
    {
        return $query->where('is_demo', true);
    }
}
