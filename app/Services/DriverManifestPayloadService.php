<?php

namespace App\Services;

use App\Http\Controllers\DriverOnboardingController;
use App\Models\Driver;
use App\Models\Manifest;
use Illuminate\Support\Collection;

class DriverManifestPayloadService
{
    /**
     * Ambil seluruh manifest aktif (IN_TRANSIT) milik supir beserta manifest fokus bila ada.
     *
     * @return Collection<int, Manifest>
     */
    public function getActiveManifestsForDriver(Driver $driver, string $type, ?Manifest $focusedManifest = null): Collection
    {
        $manifests = Manifest::withoutGlobalScope('expedition')
            ->with($this->relationsForType($type))
            ->where('driver_id', $driver->id)
            ->where('manifest_type', $type)
            ->where('status', 'IN_TRANSIT')
            ->orderByDesc('id')
            ->get();

        if ($focusedManifest && ! $manifests->contains('id', $focusedManifest->id)) {
            $focusedManifest->loadMissing($this->relationsForType($type));
            $manifests->prepend($focusedManifest);
        }

        return $manifests->values();
    }

    /**
     * Susun payload manifest & daftar titik jemput untuk DriverPickup.vue.
     *
     * @return array{manifest: array<string, mixed>, pickups: array<int, array<string, mixed>>}
     */
    public function buildPickupEntry(Manifest $manifest): array
    {
        $manifest->loadMissing($this->relationsForType('PICKUP'));

        $driver = $manifest->driver;
        $token = $manifest->magic_link_token;
        $expeditionName = $manifest->expedition?->name ?? 'Ekspedisi';
        $expeditionColor = $manifest->expedition?->theme_color ?? '#8B5A2B';

        $pickups = $manifest->kolis
            ->filter(fn ($k) => $k->shipment !== null)
            ->groupBy(fn ($koli) => $koli->shipment->sender_id)
            ->map(function ($kolis, $senderId) use ($manifest, $token, $expeditionName, $expeditionColor) {
                $sender = $kolis->first()->shipment->sender;
                $parts = array_filter([
                    $sender->address ?? null,
                    $sender->village ?? null,
                    $sender->district ?? null,
                    $sender->city ?? null,
                    $sender->province ?? null,
                ]);

                return [
                    'uid' => $manifest->id.'-'.$senderId,
                    'id' => $senderId,
                    'manifest_id' => $manifest->id,
                    'manifest_token' => $token,
                    'expedition_name' => $expeditionName,
                    'expedition_color' => $expeditionColor,
                    'nama_pengirim' => $sender ? ($sender->business_name ?? $sender->owner_name) : 'Tidak Diketahui',
                    'telepon' => $sender->phone ?? null,
                    'alamat' => count($parts) > 0 ? implode(', ', $parts) : 'Tidak ada alamat detail',
                    'maps_url' => $sender?->maps_url ?? null,
                    'latitude' => $sender?->latitude !== null ? (float) $sender->latitude : null,
                    'longitude' => $sender?->longitude !== null ? (float) $sender->longitude : null,
                    'village' => $sender?->village ?? null,
                    'district' => $sender?->district ?? null,
                    'city' => $sender?->city ?? null,
                    'province' => $sender?->province ?? null,
                    'total_koli' => $kolis->count(),
                    'koli_barcodes' => $kolis->pluck('barcode_id')->filter()->values()->all(),
                    'shipments' => $kolis->groupBy(fn ($k) => $k->shipment->tracking_number)
                        ->map(function ($shipmentKolis, $resi) {
                            $items = $shipmentKolis->pluck('description')->map(function ($desc) {
                                return trim((string) preg_replace('/(\s+#.*|\s+\(Bagian.*)/', '', (string) $desc));
                            })->unique()->implode(', ');

                            return [
                                'resi' => $resi,
                                'total_koli' => $shipmentKolis->count(),
                                'items' => $items,
                                'status' => $shipmentKolis->first()->shipment->current_status,
                            ];
                        })->values()->all(),
                ];
            })->values()->all();

        $manifestPayload = [
            'id' => $manifest->id,
            'status' => $manifest->status,
            'driver_name' => $driver?->name ?? 'Supir',
            'driver_photo_url' => DriverOnboardingController::resolvePublicPhotoUrl($driver?->avatar_path ?: $driver?->selfie_photo_path),
            'driver_block' => [
                'is_blocked' => (bool) ($driver?->is_blocked ?? false),
                'reason' => $driver?->blocked_reason,
                'blocked_at' => $driver?->blocked_at ? $driver->blocked_at->format('d/m/Y H:i') : null,
            ],
            'vehicle_name' => $manifest->vehicle_name ?: ($driver?->vehicle_name ?? null),
            'expedition_id' => $manifest->expedition_id,
            'expedition_name' => $expeditionName,
            'expedition_color' => $expeditionColor,
            'token' => $token,
        ];

        return [
            'manifest' => $manifestPayload,
            'pickups' => $pickups,
        ];
    }

    /**
     * Susun payload manifest & daftar antaran untuk DriverLintas.vue.
     *
     * @return array{manifest: array<string, mixed>, deliveries: array<int, array<string, mixed>>}
     */
    public function buildDeliveryEntry(Manifest $manifest): array
    {
        $manifest->loadMissing($this->relationsForType('DELIVERY'));

        $driver = $manifest->driver;
        $token = $manifest->magic_link_token;
        $expeditionName = $manifest->expedition?->name ?? 'Ekspedisi';
        $expeditionColor = $manifest->expedition?->theme_color ?? '#8B5A2B';

        $deliveries = $manifest->kolis
            ->filter(fn ($k) => $k->shipment !== null)
            ->groupBy('shipment_id')
            ->map(function ($kolis) use ($manifest, $token, $expeditionName, $expeditionColor) {
                $shipment = $kolis->first()->shipment;
                $cityName = is_array($shipment->destination_city)
                    ? ($shipment->destination_city['name'] ?? '-')
                    : ($shipment->destination_city ?? '-');

                $districtName = is_array($shipment->destination_district)
                    ? ($shipment->destination_district['name'] ?? '-')
                    : ($shipment->destination_district ?? '-');

                return [
                    'id' => $shipment->id,
                    'manifest_id' => $manifest->id,
                    'manifest_token' => $token,
                    'expedition_name' => $expeditionName,
                    'expedition_color' => $expeditionColor,
                    'is_warehouse_drop' => (bool) $manifest->destination_warehouse_id,
                    'route_order' => $shipment->route_order,
                    'resi' => $shipment->tracking_number,
                    'penerima' => $shipment->recipient_name,
                    'telepon' => $shipment->recipient_phone,
                    'tujuan' => $cityName.', '.$districtName,
                    'alamat_lengkap' => $shipment->recipient_address,
                    'maps_url' => $shipment->recipient_maps_url ?? null,
                    'latitude' => $shipment->latitude !== null ? (float) $shipment->latitude : null,
                    'longitude' => $shipment->longitude !== null ? (float) $shipment->longitude : null,
                    'village' => $shipment->destination_village ?? null,
                    'district' => $districtName !== '-' ? $districtName : null,
                    'city' => $cityName !== '-' ? $cityName : null,
                    'province' => is_array($shipment->destination_province) ? ($shipment->destination_province['name'] ?? null) : ($shipment->destination_province ?? null),
                    'status' => $shipment->current_status,
                    'isCod' => $shipment->payment_type === 'COD' && (float) $shipment->total_cod > 0,
                    'tagihanCod' => (float) ($shipment->total_cod ?? 0),
                    'payment_status' => $shipment->payment_status,
                    'payment_method' => $shipment->payment_method,
                    'kolis' => $kolis->map(fn ($k) => [
                        'id' => $k->id,
                        'barcode' => $k->barcode_id,
                        'deskripsi' => $k->description,
                        'physical_status' => $k->physical_status,
                    ])->values()->all(),
                ];
            })
            ->sortBy(fn ($d) => [$d['route_order'] ?? PHP_INT_MAX, $d['id']])
            ->values()
            ->all();

        $manifestPayload = [
            'id' => $manifest->id,
            'status' => $manifest->status,
            'driver_name' => $driver?->name ?? 'Supir',
            'driver_photo_url' => DriverOnboardingController::resolvePublicPhotoUrl($driver?->avatar_path ?: $driver?->selfie_photo_path),
            'driver_block' => [
                'is_blocked' => (bool) ($driver?->is_blocked ?? false),
                'reason' => $driver?->blocked_reason,
                'blocked_at' => $driver?->blocked_at ? $driver->blocked_at->format('d/m/Y H:i') : null,
            ],
            'vehicle_name' => $manifest->vehicle_name ?: ($driver?->vehicle_name ?? null),
            'expedition_id' => $manifest->expedition_id,
            'expedition_name' => $expeditionName,
            'expedition_color' => $expeditionColor,
            'token' => $token,
            'origin_warehouse' => $manifest->originWarehouse ? [
                'id' => $manifest->originWarehouse->id,
                'name' => $manifest->originWarehouse->name,
                'city' => $manifest->originWarehouse->city,
            ] : null,
            'destination_warehouse' => $manifest->destinationWarehouse ? [
                'id' => $manifest->destinationWarehouse->id,
                'name' => $manifest->destinationWarehouse->name,
                'city' => $manifest->destinationWarehouse->city,
                'address' => $manifest->destinationWarehouse->address,
                'phone' => $manifest->destinationWarehouse->phone,
                'maps_url' => $manifest->destinationWarehouse->maps_url,
                'latitude' => $manifest->destinationWarehouse->latitude !== null ? (float) $manifest->destinationWarehouse->latitude : null,
                'longitude' => $manifest->destinationWarehouse->longitude !== null ? (float) $manifest->destinationWarehouse->longitude : null,
            ] : null,
        ];

        return [
            'manifest' => $manifestPayload,
            'deliveries' => $deliveries,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    protected function relationsForType(string $type): array
    {
        $base = [
            'driver' => fn ($q) => $q->withoutGlobalScope('expedition')->with('user'),
            'expedition',
            'kolis' => fn ($q) => $q->withoutGlobalScope('expedition')->with([
                'shipment' => fn ($sq) => $sq->withoutGlobalScope('expedition')->with('sender'),
            ]),
        ];

        if ($type === 'DELIVERY') {
            $base['originWarehouse'] = fn ($q) => $q->withoutGlobalScope('expedition');
            $base['destinationWarehouse'] = fn ($q) => $q->withoutGlobalScope('expedition');
        }

        return $base;
    }
}
