<?php

namespace App\Models;

use App\Http\Controllers\DriverOnboardingController;
use App\Services\RouteGeocodingService;
use App\Traits\BelongsToExpedition;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Collection as SupportCollection;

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

    public function locationLogs()
    {
        return $this->hasMany(DriverLocationLog::class)->orderBy('recorded_at');
    }

    /**
     * Format nomor WhatsApp dan telepon untuk aksi kontak cepat admin.
     *
     * @return array{wa_url: string|null, tel_url: string|null}
     */
    public static function formatContactUrls(?string $phone): array
    {
        $digits = preg_replace('/\D/', '', (string) $phone);
        if (! $digits) {
            return ['wa_url' => null, 'tel_url' => null];
        }

        if (str_starts_with($digits, '0')) {
            $waDigits = '62'.substr($digits, 1);
            $telDigits = '0'.substr($digits, 1);
        } elseif (str_starts_with($digits, '62')) {
            $waDigits = $digits;
            $telDigits = '+'.$digits;
        } else {
            $waDigits = $digits;
            $telDigits = $digits;
        }

        return [
            'wa_url' => "https://wa.me/{$waDigits}",
            'tel_url' => "tel:{$telDigits}",
        ];
    }

    private static function isManifestShipmentDone(Manifest $manifest, SupportCollection $kolis, ?Shipment $shipment): bool
    {
        if ($manifest->manifest_type === 'PICKUP') {
            return $kolis->every(fn ($k) => $k->physical_status !== Koli::STATUS_MENUNGGU_PICKUP)
                || ($shipment && $shipment->current_status === 'Diterima');
        }

        if ($manifest->destination_warehouse_id) {
            return $kolis->every(fn ($k) => $k->physical_status === Koli::STATUS_DI_GUDANG);
        }

        return ($shipment && in_array($shipment->current_status, ['Selesai', 'SELESAI', 'Terkirim'], true))
            || $kolis->every(fn ($k) => $k->physical_status === Koli::STATUS_TERKIRIM);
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
            ->with([
                'manifests' => function ($q) use ($user) {
                    $q->withoutGlobalScope('expedition')
                        ->where('status', 'IN_TRANSIT')
                        ->when($user->expedition_id !== null, fn ($mq) => $mq->where('expedition_id', $user->expedition_id))
                        ->with([
                            'kolis' => fn ($kq) => $kq->withoutGlobalScope('expedition')->with([
                                'shipment' => fn ($sq) => $sq->withoutGlobalScope('expedition'),
                            ]),
                        ]);
                },
            ])
            ->orderByRaw('last_location_update IS NULL ASC')
            ->orderByDesc('last_location_update')
            ->orderBy('name')
            ->get()
            ->each(function (self $driver): void {
                $activeManifests = $driver->manifests;
                $progressTotal = 0;
                $progressCompleted = 0;
                $totalCodActive = 0.0;
                $taskTypes = [];

                foreach ($activeManifests as $manifest) {
                    $taskTypes[] = $manifest->manifest_type;
                    $grouped = $manifest->kolis
                        ->filter(fn ($koli) => $koli->shipment !== null)
                        ->groupBy('shipment_id');

                    foreach ($grouped as $kolis) {
                        $shipment = $kolis->first()->shipment;
                        $progressTotal++;
                        if (self::isManifestShipmentDone($manifest, $kolis, $shipment)) {
                            $progressCompleted++;
                        }
                        if ($shipment->payment_type === 'COD' && ! self::isManifestShipmentDone($manifest, $kolis, $shipment)) {
                            $totalCodActive += (float) ($shipment->total_cod ?? 0);
                        }
                    }
                }

                $contacts = self::formatContactUrls($driver->phone_number);

                $driver->setAttribute(
                    'avatar_url',
                    DriverOnboardingController::resolvePublicPhotoUrl($driver->avatar_path ?: $driver->selfie_photo_path)
                );
                $driver->setAttribute('active_manifests_count', $activeManifests->count());
                $driver->setAttribute('task_types', array_values(array_unique($taskTypes)));
                $driver->setAttribute('progress_completed', $progressCompleted);
                $driver->setAttribute('progress_total', $progressTotal);
                $driver->setAttribute('total_cod_active', $totalCodActive);
                $driver->setAttribute('wa_url', $contacts['wa_url']);
                $driver->setAttribute('tel_url', $contacts['tel_url']);
                $driver->unsetRelation('manifests');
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

    /**
     * Ambil titik tujuan (pin peta) & riwayat jejak perjalanan (trail) untuk supir yang dipilih.
     *
     * @return array{stops: array<int, array<string, mixed>>, trail: array<int, array<string, mixed>>}
     */
    public static function routeContextFor(?User $user, int $driverId, RouteGeocodingService $geocodingService): array
    {
        if (! $user) {
            return ['stops' => [], 'trail' => []];
        }

        $manifests = Manifest::withoutGlobalScope('expedition')
            ->with([
                'destinationWarehouse',
                'kolis' => fn ($q) => $q->withoutGlobalScope('expedition')->with([
                    'shipment' => fn ($sq) => $sq->withoutGlobalScope('expedition')->with('sender'),
                ]),
            ])
            ->where('driver_id', $driverId)
            ->where('status', 'IN_TRANSIT')
            ->when($user->expedition_id !== null, fn ($q) => $q->where('expedition_id', $user->expedition_id))
            ->orderBy('id')
            ->get();

        $rawStops = [];

        foreach ($manifests as $manifest) {
            if ($manifest->manifest_type === 'PICKUP') {
                $bySender = $manifest->kolis
                    ->filter(fn ($koli) => $koli->shipment !== null)
                    ->groupBy(fn ($koli) => $koli->shipment->sender_id);

                foreach ($bySender as $senderId => $kolis) {
                    $sender = $kolis->first()->shipment->sender;
                    $completed = $kolis->every(fn ($k) => $k->physical_status !== Koli::STATUS_MENUNGGU_PICKUP);

                    $rawStops[] = [
                        'stopKey' => "pickup-{$manifest->id}-{$senderId}",
                        'kind' => 'pickup',
                        'entity_id' => $senderId,
                        'manifest_id' => $manifest->id,
                        'title' => $sender?->business_name ?? $sender?->owner_name ?? 'Pengirim',
                        'subtitle' => $sender?->city ?? $sender?->address ?? 'Titik Penjemputan',
                        'koli_count' => $kolis->count(),
                        'completed' => $completed,
                        'lat' => $sender?->latitude,
                        'lng' => $sender?->longitude,
                        'maps_url' => $sender?->maps_url,
                        'village' => $sender?->village,
                        'district' => $sender?->district,
                        'city' => $sender?->city,
                        'province' => $sender?->province,
                        'address' => $sender?->address,
                    ];
                }

                continue;
            }

            if ($manifest->destination_warehouse_id && $manifest->destinationWarehouse) {
                $wh = $manifest->destinationWarehouse;
                $totalKolis = $manifest->kolis->count();
                $scannedKolis = $manifest->kolis->where('physical_status', Koli::STATUS_DI_GUDANG)->count();

                $rawStops[] = [
                    'stopKey' => "wh-{$manifest->id}-{$wh->id}",
                    'kind' => 'warehouse_drop',
                    'entity_id' => $wh->id,
                    'manifest_id' => $manifest->id,
                    'title' => $wh->name,
                    'subtitle' => $wh->city ?? $wh->address ?? 'Gudang Tujuan',
                    'koli_count' => $totalKolis,
                    'completed' => $totalKolis > 0 && $scannedKolis >= $totalKolis,
                    'lat' => $wh->latitude,
                    'lng' => $wh->longitude,
                    'maps_url' => $wh->maps_url ?? null,
                    'city' => $wh->city,
                    'address' => $wh->address,
                ];

                continue;
            }

            $byShipment = $manifest->kolis
                ->filter(fn ($koli) => $koli->shipment !== null)
                ->groupBy('shipment_id')
                ->sortBy(function ($kolis) {
                    $shipment = $kolis->first()->shipment;

                    return [$shipment->route_order ?? PHP_INT_MAX, $shipment->id];
                });

            foreach ($byShipment as $shipmentId => $kolis) {
                $shipment = $kolis->first()->shipment;
                $cityName = is_array($shipment->destination_city)
                    ? ($shipment->destination_city['name'] ?? null)
                    : $shipment->destination_city;
                $districtName = is_array($shipment->destination_district)
                    ? ($shipment->destination_district['name'] ?? null)
                    : $shipment->destination_district;
                $provinceName = is_array($shipment->destination_province)
                    ? ($shipment->destination_province['name'] ?? null)
                    : $shipment->destination_province;
                $completed = self::isManifestShipmentDone($manifest, $kolis, $shipment);

                $rawStops[] = [
                    'stopKey' => "del-{$manifest->id}-{$shipmentId}",
                    'kind' => 'delivery',
                    'entity_id' => $shipment->id,
                    'manifest_id' => $manifest->id,
                    'title' => $shipment->recipient_name ?: $shipment->tracking_number,
                    'subtitle' => trim(($shipment->tracking_number ?? '').' · '.($cityName ?? $shipment->recipient_address ?? ''), ' ·'),
                    'koli_count' => $kolis->count(),
                    'completed' => $completed,
                    'lat' => $shipment->latitude,
                    'lng' => $shipment->longitude,
                    'maps_url' => $shipment->recipient_maps_url,
                    'village' => $shipment->destination_village,
                    'district' => $districtName,
                    'city' => $cityName,
                    'province' => $provinceName,
                    'address' => $shipment->recipient_address,
                ];
            }
        }

        $resolvedStops = [];
        if (! empty($rawStops)) {
            $rawByKey = collect(array_slice($rawStops, 0, 50))->keyBy('stopKey');
            $geocoded = $geocodingService->resolveStops($rawByKey->values()->all());
            $resolvedStops = array_map(function (array $item) use ($rawByKey): array {
                $orig = $rawByKey->get($item['stopKey'] ?? '');

                return [
                    ...$item,
                    'kind' => $orig['kind'] ?? null,
                    'manifest_id' => $orig['manifest_id'] ?? null,
                    'title' => $orig['title'] ?? 'Titik Tujuan',
                    'subtitle' => $orig['subtitle'] ?? '',
                    'koli_count' => $orig['koli_count'] ?? 0,
                    'completed' => (bool) ($orig['completed'] ?? false),
                ];
            }, $geocoded);
        }

        $manifestIds = $manifests->pluck('id')->all();
        $trail = [];

        if (! empty($manifestIds)) {
            $trail = DriverLocationLog::where('driver_id', $driverId)
                ->whereIn('manifest_id', $manifestIds)
                ->orderBy('recorded_at')
                ->orderBy('id')
                ->limit(300)
                ->get()
                ->map(fn (DriverLocationLog $log): array => [
                    'lat' => (float) $log->lat,
                    'lng' => (float) $log->lng,
                    'recorded_at' => $log->recorded_at?->toIso8601String(),
                    'time_label' => $log->recorded_at?->format('H:i'),
                ])
                ->values()
                ->all();
        }

        return [
            'stops' => $resolvedStops,
            'trail' => $trail,
        ];
    }

    public function partnerExpeditions()
    {
        return $this->belongsToMany(Expedition::class, 'driver_expeditions')
            ->withPivot(['status', 'role', 'partnered_at'])
            ->withTimestamps();
    }
}
