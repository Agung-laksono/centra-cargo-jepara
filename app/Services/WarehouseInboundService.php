<?php

namespace App\Services;

use App\Events\KoliInboundScanned;
use App\Events\ManifestUpdated;
use App\Models\Koli;
use App\Models\Manifest;
use App\Models\Shipment;
use App\Models\Warehouse;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

class WarehouseInboundService
{
    public function __construct(protected TrackingService $trackingService) {}

    /**
     * Proses penerimaan fisik koli masuk ke gudang (baik gudang awal maupun gudang drop cabang),
     * memperbarui lokasi gudang resi, dan menutup surat jalan tujuan gudang bila semua koli sudah diterima.
     *
     * @param  array<int, int>  $koliIds
     * @return array{affected_shipments: array<int, array<string, mixed>>, completed_manifests: array<int, int>}
     */
    public function receiveKolis(array $koliIds, ?int $warehouseId = null, ?int $manifestId = null, ?string $actorName = null): array
    {
        $cleanIds = array_values(array_unique(array_filter(array_map('intval', $koliIds))));
        if (empty($cleanIds)) {
            return ['affected_shipments' => [], 'completed_manifests' => []];
        }

        $explicitManifest = $manifestId
            ? Manifest::withoutGlobalScope('expedition')->find($manifestId)
            : null;

        $targetWarehouseId = $warehouseId ?: $explicitManifest?->destination_warehouse_id;
        $targetWarehouse = $targetWarehouseId
            ? Warehouse::withoutGlobalScope('expedition')->find($targetWarehouseId)
            : null;

        $affectedShipments = [];
        $completedManifests = [];

        DB::transaction(function () use ($cleanIds, $targetWarehouse, $targetWarehouseId, $explicitManifest, $actorName, &$affectedShipments, &$completedManifests) {
            Koli::whereIn('id', $cleanIds)->update([
                'physical_status' => Koli::STATUS_DI_GUDANG,
            ]);

            $shipmentIds = Koli::whereIn('id', $cleanIds)
                ->pluck('shipment_id')
                ->unique();

            $warehouseLabel = $targetWarehouse ? "Gudang {$targetWarehouse->name}" : 'Gudang Utama';

            foreach ($shipmentIds as $shipmentId) {
                $shipment = Shipment::withoutGlobalScope('expedition')->with('kolis')->find($shipmentId);
                if (! $shipment) {
                    continue;
                }

                $isArrivingFromDrop = $explicitManifest !== null
                    || $shipment->current_status === 'Dalam Perjalanan ke Gudang';

                $allInWarehouse = $shipment->kolis->every(function ($k) use ($isArrivingFromDrop) {
                    if ($isArrivingFromDrop) {
                        return $k->physical_status === Koli::STATUS_DI_GUDANG;
                    }

                    return in_array($k->physical_status, [
                        Koli::STATUS_DI_GUDANG,
                        Koli::STATUS_DALAM_PERJALANAN,
                        Koli::STATUS_TERKIRIM,
                    ]);
                });

                $newStatus = $allInWarehouse ? 'Di Gudang' : 'Sebagian di Gudang';
                $updateData = ['current_status' => $newStatus];
                if ($targetWarehouseId) {
                    $updateData['current_warehouse_id'] = $targetWarehouseId;
                }

                $shipment->update($updateData);

                $actorSuffix = $actorName ? " (Petugas: {$actorName})" : '';

                $this->trackingService->logStatus(
                    $shipmentId,
                    $newStatus,
                    "Barang telah tiba dan diverifikasi masuk {$warehouseLabel}{$actorSuffix}."
                );

                $affectedShipments[] = [
                    'id' => $shipmentId,
                    'status' => $newStatus,
                    'warehouse_id' => $targetWarehouseId,
                ];
            }

            // Tutup surat jalan DELIVERY tujuan gudang bila semua koli di manifest sudah masuk gudang
            $candidateManifests = Manifest::withoutGlobalScope('expedition')
                ->where('manifest_type', 'DELIVERY')
                ->whereIn('status', ['PREPARING', 'IN_TRANSIT'])
                ->where(function ($q) use ($cleanIds, $explicitManifest) {
                    $q->whereHas('kolis', fn ($kq) => $kq->whereIn('kolis.id', $cleanIds));
                    if ($explicitManifest) {
                        $q->orWhere('id', $explicitManifest->id);
                    }
                })
                ->with('kolis')
                ->get();

            foreach ($candidateManifests as $manifest) {
                $isExplicitTarget = $explicitManifest && $manifest->id === $explicitManifest->id;
                if (! $manifest->destination_warehouse_id && ! $isExplicitTarget) {
                    continue;
                }

                $allKolisReceived = $manifest->kolis->isNotEmpty()
                    && $manifest->kolis->every(fn ($k) => $k->physical_status === Koli::STATUS_DI_GUDANG);

                if ($allKolisReceived) {
                    $manifest->update(['status' => 'COMPLETED']);
                    $completedManifests[] = $manifest->id;
                }
            }
        });

        foreach ($affectedShipments as $aff) {
            try {
                broadcast(new KoliInboundScanned($aff['id'], $cleanIds, $aff['status']));
            } catch (\Throwable $e) {
                Log::warning('Broadcast KoliInboundScanned error: '.$e->getMessage());
            }
        }

        foreach ($completedManifests as $completedId) {
            try {
                $destLabel = $targetWarehouse ? "Gudang {$targetWarehouse->name}" : 'Gudang Tujuan';
                broadcast(new ManifestUpdated(
                    $completedId,
                    'completed',
                    "Surat Jalan #{$completedId} telah tiba & diterima di {$destLabel}."
                ));
            } catch (\Throwable $e) {
                Log::warning('Broadcast ManifestUpdated (completed) error: '.$e->getMessage());
            }
        }

        return [
            'affected_shipments' => $affectedShipments,
            'completed_manifests' => $completedManifests,
        ];
    }

    /**
     * Cari surat jalan pengantaran aktif berdasarkan token QR, #ID, atau kode SJ-/MNF-.
     */
    public function findIncomingDeliveryManifest(string $rawCode, ?int $expeditionId = null): ?Manifest
    {
        $clean = trim($rawCode);
        if (str_contains($clean, 'token=')) {
            $parsedUrl = parse_url($clean);
            parse_str($parsedUrl['query'] ?? '', $query);
            $clean = $query['token'] ?? $clean;
        }

        $numericId = preg_replace('/\D/', '', $clean);

        $query = Manifest::withoutGlobalScope('expedition')
            ->with(['driver', 'originWarehouse', 'destinationWarehouse', 'kolis.shipment.sender'])
            ->where('manifest_type', 'DELIVERY')
            ->whereIn('status', ['PREPARING', 'IN_TRANSIT']);

        if ($expeditionId !== null) {
            $query->where('expedition_id', $expeditionId);
        }

        return $query->where(function ($q) use ($clean, $numericId) {
            $q->where('magic_link_token', $clean);
            if ($numericId !== '') {
                $q->orWhere('id', (int) $numericId);
            }
        })->first();
    }
}
