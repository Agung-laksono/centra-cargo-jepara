<?php

namespace App\Models;

use App\Http\Controllers\DriverOnboardingController;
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
            ->withCount([
                'manifests as active_manifests_count' => function ($q) use ($user) {
                    $q->withoutGlobalScope('expedition')
                        ->where('status', 'IN_TRANSIT');

                    if ($user->expedition_id !== null) {
                        $q->where('expedition_id', $user->expedition_id);
                    }
                },
            ])
            ->orderByRaw('last_location_update IS NULL ASC')
            ->orderByDesc('last_location_update')
            ->orderBy('name')
            ->get()
            ->each(function (self $driver): void {
                $driver->setAttribute(
                    'avatar_url',
                    DriverOnboardingController::resolvePublicPhotoUrl($driver->avatar_path ?: $driver->selfie_photo_path)
                );
            });
    }

    /**
     * Ambil detail manifes aktif (IN_TRANSIT) milik supir sesuai cakupan ekspedisi admin.
     *
     * @return array<int, array<string, mixed>>
     */
    public static function activeManifestDetailsFor(?User $user, int $driverId): array
    {
        if (! $user) {
            return [];
        }

        $manifests = Manifest::withoutGlobalScope('expedition')
            ->with([
                'expedition',
                'originWarehouse',
                'destinationWarehouse',
                'kolis' => fn ($q) => $q->withoutGlobalScope('expedition')->with([
                    'shipment' => fn ($sq) => $sq->withoutGlobalScope('expedition')->with('sender'),
                ]),
            ])
            ->where('driver_id', $driverId)
            ->where('status', 'IN_TRANSIT')
            ->when($user->expedition_id !== null, fn ($q) => $q->where('expedition_id', $user->expedition_id))
            ->orderByDesc('id')
            ->get();

        return $manifests->map(function (Manifest $manifest): array {
            $shipments = $manifest->kolis
                ->filter(fn ($koli) => $koli->shipment !== null)
                ->groupBy('shipment_id')
                ->map(function ($kolis) use ($manifest): array {
                    $shipment = $kolis->first()->shipment;
                    $cityName = is_array($shipment->destination_city)
                        ? ($shipment->destination_city['name'] ?? '-')
                        : ($shipment->destination_city ?: '-');

                    $partyName = $manifest->manifest_type === 'PICKUP'
                        ? ($shipment->sender?->business_name ?? $shipment->sender?->owner_name ?? 'Pengirim')
                        : ($shipment->recipient_name ?: 'Penerima');

                    return [
                        'id' => $shipment->id,
                        'tracking_number' => $shipment->tracking_number,
                        'party_name' => $partyName,
                        'destination' => $cityName,
                        'koli_count' => $kolis->count(),
                        'status' => $shipment->current_status ?: 'Dalam Perjalanan',
                        'payment_type' => $shipment->payment_type,
                        'payment_status' => $shipment->payment_status,
                        'total_cod' => (float) ($shipment->total_cod ?? 0),
                    ];
                })
                ->values()
                ->all();

            return [
                'id' => $manifest->id,
                'manifest_type' => $manifest->manifest_type,
                'manifest_type_label' => $manifest->manifest_type === 'PICKUP' ? 'Penjemputan' : 'Pengantaran',
                'status' => $manifest->status,
                'expedition_name' => $manifest->expedition?->name ?? 'Ekspedisi',
                'vehicle_name' => $manifest->vehicle_name ?: '-',
                'origin_name' => $manifest->originWarehouse?->name,
                'destination_name' => $manifest->destinationWarehouse?->name,
                'total_kolis' => $manifest->kolis->count(),
                'total_shipments' => count($shipments),
                'total_cod' => (float) collect($shipments)
                    ->where('payment_type', 'COD')
                    ->sum('total_cod'),
                'created_at' => $manifest->created_at?->format('d/m/Y H:i'),
                'updated_at' => $manifest->updated_at?->format('d/m/Y H:i'),
                'print_url' => route('manifest.print', $manifest->id),
                'shipments' => $shipments,
            ];
        })->values()->all();
    }

    public function partnerExpeditions()
    {
        return $this->belongsToMany(Expedition::class, 'driver_expeditions')
            ->withPivot(['status', 'role', 'partnered_at'])
            ->withTimestamps();
    }
}
