<?php

namespace App\Models;

use App\Traits\BelongsToExpedition;
use Illuminate\Database\Eloquent\Collection;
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
        'last_lat',
        'last_lng',
        'last_location_update',
    ];

    protected function casts(): array
    {
        return [
            'is_blocked' => 'boolean',
            'blocked_at' => 'datetime',
            'last_lat' => 'float',
            'last_lng' => 'float',
            'last_location_update' => 'datetime',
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

    public function manifests()
    {
        return $this->hasMany(Manifest::class);
    }

    /**
     * Ambil daftar supir yang sedang menjalankan manifest aktif (IN_TRANSIT)
     * sesuai cakupan ekspedisi admin (termasuk supir mitra lintas ekspedisi).
     *
     * @return Collection<int, self>
     */
    public static function visibleLocationsFor(?User $user, bool $onlyWithCoordinates = false): Collection
    {
        if (! $user) {
            return new Collection;
        }

        $query = static::withoutGlobalScope('expedition')
            ->where('is_blocked', false)
            ->whereHas('manifests', function ($q) use ($user) {
                $q->withoutGlobalScope('expedition')
                    ->where('status', 'IN_TRANSIT');

                if ($user->expedition_id !== null) {
                    $q->where('expedition_id', $user->expedition_id);
                }
            });

        if ($onlyWithCoordinates) {
            $query->whereNotNull('last_lat')->whereNotNull('last_lng');
        }

        return $query
            ->orderByRaw('last_location_update IS NULL ASC')
            ->orderByDesc('last_location_update')
            ->orderBy('name')
            ->get();
    }

    public function partnerExpeditions()
    {
        return $this->belongsToMany(Expedition::class, 'driver_expeditions')
            ->withPivot(['status', 'role', 'partnered_at'])
            ->withTimestamps();
    }
}
