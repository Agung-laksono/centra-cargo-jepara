<?php

namespace App\Models;

use App\Traits\BelongsToExpedition;
use Illuminate\Database\Eloquent\Model;

class Driver extends Model
{
    use BelongsToExpedition;

    protected $fillable = [
        'name',
        'vehicle_name',
        'phone_number',
        'nik',
        'ktp_photo_path',
        'selfie_photo_path',
        'kyc_status',
        'is_blocked',
        'blocked_at',
        'blocked_reason',
        'blocked_by',
        'avatar_path',
        'expedition_id',
        'user_id',
    ];

    protected function casts(): array
    {
        return [
            'is_blocked' => 'boolean',
            'blocked_at' => 'datetime',
        ];
    }

    public function user()
    {
        return $this->belongsTo(User::class);
    }

    public function blockedByUser()
    {
        return $this->belongsTo(User::class, 'blocked_by');
    }

    public function isBlocked(): bool
    {
        return (bool) $this->is_blocked;
    }

    public function vehicles()
    {
        return $this->hasMany(DriverVehicle::class)
            ->orderByDesc('is_active')
            ->orderBy('id');
    }

    public function activeVehicle()
    {
        return $this->hasOne(DriverVehicle::class)->where('is_active', true);
    }

    /**
     * Ensure driver has at least one row in driver_vehicles synced with vehicle_name.
     */
    public function syncInitialVehicle(): void
    {
        if ($this->vehicles()->count() === 0 && filled($this->vehicle_name)) {
            $this->vehicles()->create([
                'user_id' => $this->user_id,
                'name' => $this->vehicle_name,
                'is_active' => true,
            ]);
        }
    }

    public function partnerships()
    {
        return $this->hasMany(DriverExpedition::class);
    }

    public function partnerExpeditions()
    {
        return $this->belongsToMany(Expedition::class, 'driver_expeditions')
            ->withPivot(['status', 'role', 'partnered_at'])
            ->withTimestamps();
    }
}
