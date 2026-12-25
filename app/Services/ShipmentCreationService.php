<?php

namespace App\Services;

use App\Events\ShipmentCreated;
use App\Models\Koli;
use App\Models\Recipient;
use App\Models\Sender;
use App\Models\Shipment;
use App\Models\ShipmentItem;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

class ShipmentCreationService
{
    public function __construct(protected TrackingService $trackingService) {}

    /**
     * Membuat resi baru beserta item barang, koli, tracking log awal, dan broadcast event.
     *
     * @param  array<string, mixed>  $validated
     */
    public function create(array $validated, ?User $actor = null, string $source = 'web'): Shipment
    {
        $expeditionId = $actor?->expedition_id;
        if (! $expeditionId) {
            $sender = Sender::withoutGlobalScope('expedition')->find($validated['sender_id']);
            $expeditionId = $sender?->expedition_id;
        }

        $shipment = DB::transaction(function () use ($validated, $actor, $expeditionId, $source) {
            $trackingNumber = $this->trackingService->generateTrackingNumber($expeditionId);

            $paymentType = $validated['payment_type'];
            $freightFee = (float) $validated['freight_fee'];
            $goodsValue = $paymentType === 'PREPAID' ? 0.0 : (float) ($validated['goods_value'] ?? 0);
            $freightPayer = $paymentType === 'PREPAID'
                ? Shipment::FREIGHT_PAYER_SENDER
                : (($validated['freight_payer'] ?? Shipment::FREIGHT_PAYER_SENDER) === Shipment::FREIGHT_PAYER_RECIPIENT
                    ? Shipment::FREIGHT_PAYER_RECIPIENT
                    : Shipment::FREIGHT_PAYER_SENDER);

            $totalCod = $paymentType === 'COD'
                ? ($freightPayer === Shipment::FREIGHT_PAYER_RECIPIENT ? ($goodsValue + $freightFee) : $goodsValue)
                : 0.0;

            $paymentStatus = ($paymentType === 'COD' && $totalCod > 0)
                ? Shipment::PAYMENT_UNPAID
                : Shipment::PAYMENT_NOT_APPLICABLE;

            $disbursementStatus = $goodsValue > 0
                ? Shipment::DISBURSEMENT_UNPAID_TO_SENDER
                : Shipment::DISBURSEMENT_NOT_APPLICABLE;

            $isPickup = ($validated['metode_pickup'] ?? 'PICKUP') === 'PICKUP';
            $pickupType = $isPickup ? 'Minta Dijemput Armada' : 'Diantar Pengirim';
            $koliStatus = $isPickup ? Koli::STATUS_MENUNGGU_PICKUP : Koli::STATUS_MENUNGGU_DROPOFF;

            $province = $this->normalizeRegion($validated['destination_province'] ?? null, 'Jawa');
            $city = $this->normalizeRegion($validated['destination_city'] ?? null, 'Kota');
            $district = $this->normalizeRegion($validated['destination_district'] ?? null, 'Kecamatan');
            $village = $validated['destination_village'] ?? null;
            $recipientName = trim($validated['recipient_name']);
            $recipientPhone = trim($validated['recipient_phone']);
            $recipientAddress = trim((string) ($validated['recipient_address'] ?? ''));
            $recipientMapsUrl = filled($validated['recipient_maps_url'] ?? null) ? trim((string) $validated['recipient_maps_url']) : null;

            $recipientRecord = $this->resolveOrCreateRecipient(
                expeditionId: $expeditionId,
                recipientId: $validated['recipient_id'] ?? null,
                name: $recipientName,
                phone: $recipientPhone,
                address: $recipientAddress,
                mapsUrl: $recipientMapsUrl,
                province: $province,
                city: $city,
                district: $district,
                village: $village,
            );

            $shipment = Shipment::create([
                'expedition_id' => $expeditionId,
                'tracking_number' => $trackingNumber,
                'sender_id' => $validated['sender_id'],
                'recipient_id' => $recipientRecord?->id,
                'recipient_name' => $recipientName,
                'recipient_phone' => $recipientPhone,
                'recipient_address' => $recipientAddress,
                'recipient_maps_url' => $recipientMapsUrl,
                'destination_province' => $province,
                'destination_city' => $city,
                'destination_district' => $district,
                'destination_village' => $village,
                'payment_type' => $paymentType,
                'freight_payer' => $freightPayer,
                'goods_value' => $goodsValue,
                'freight_fee' => $freightFee,
                'total_cod' => $totalCod,
                'payment_status' => $paymentStatus,
                'freight_status' => Shipment::FREIGHT_UNPAID,
                'disbursement_status' => $disbursementStatus,
                'current_status' => 'MENUNGGU_BARANG',
                'pickup_type' => $pickupType,
                'current_warehouse_id' => $actor?->warehouse_id,
            ]);

            $totalKoli = 0;
            foreach ($validated['items'] as $item) {
                $totalKoli += (int) $item['koli_per_item'];
            }

            $currentKoliNumber = 1;
            foreach ($validated['items'] as $item) {
                $itemName = trim($item['name']);
                $itemUnit = trim((string) ($item['unit'] ?? ''));
                $itemQty = (int) $item['qty'];
                $koliPerItem = (int) $item['koli_per_item'];

                ShipmentItem::create([
                    'shipment_id' => $shipment->id,
                    'name' => $itemName,
                    'unit' => $itemUnit,
                    'qty' => $itemQty,
                    'koli_per_item' => $koliPerItem,
                ]);

                for ($i = 1; $i <= $koliPerItem; $i++) {
                    $description = $itemQty.' '.$itemName;
                    if ($itemUnit !== '') {
                        $description .= ' ('.$itemUnit.')';
                    }
                    if ($koliPerItem > 1) {
                        $description .= " (Bagian $i/$koliPerItem)";
                    }

                    do {
                        $randomSuffix = strtoupper(Str::random(3));
                        $barcodeId = $trackingNumber.'-'.$randomSuffix;
                    } while (Koli::where('barcode_id', $barcodeId)->exists());

                    Koli::create([
                        'shipment_id' => $shipment->id,
                        'koli_number' => $currentKoliNumber,
                        'total_koli' => $totalKoli,
                        'barcode_id' => $barcodeId,
                        'description' => $description,
                        'physical_status' => $koliStatus,
                    ]);

                    $currentKoliNumber++;
                }
            }

            $sourcePrefix = $source === 'api' ? 'Resi dibuat via Mobile App. ' : 'Resi dibuat. ';
            $logMsg = $isPickup
                ? $sourcePrefix.'Menunggu armada pick-up.'
                : $sourcePrefix.'Menunggu pengirim mengantar barang ke gudang (Drop-off).';

            $this->trackingService->logStatus($shipment->id, 'MENUNGGU_BARANG', $logMsg);

            return $shipment;
        });

        try {
            $createdShipment = Shipment::withoutGlobalScope('expedition')->find($shipment->id);
            if ($createdShipment) {
                broadcast(new ShipmentCreated($createdShipment));
            }
        } catch (\Throwable $e) {
            Log::warning('Broadcast ShipmentCreated failed: '.$e->getMessage());
        }

        return $shipment->load(['kolis', 'sender', 'items']);
    }

    protected function resolveOrCreateRecipient(
        ?int $expeditionId,
        ?int $recipientId,
        string $name,
        string $phone,
        string $address,
        ?string $mapsUrl,
        array $province,
        array $city,
        array $district,
        ?string $village,
    ): ?Recipient {
        if ($recipientId) {
            $existingById = Recipient::withoutGlobalScope('expedition')->find($recipientId);
            if ($existingById && (! $expeditionId || $existingById->expedition_id === $expeditionId)) {
                $updates = [];
                if ($mapsUrl && ! $existingById->maps_url) {
                    $updates['maps_url'] = $mapsUrl;
                }
                if ($updates !== []) {
                    $existingById->update($updates);
                } else {
                    $existingById->touch();
                }

                return $existingById;
            }
        }

        $normPhone = Recipient::normalizePhone($phone);
        $addrHash = Recipient::computeAddressHash($address, $district, $city);

        $existing = null;
        if ($normPhone !== '') {
            $existing = Recipient::withoutGlobalScope('expedition')
                ->where('expedition_id', $expeditionId)
                ->where('normalized_phone', $normPhone)
                ->where('address_hash', $addrHash)
                ->first();
        } else {
            $existing = Recipient::withoutGlobalScope('expedition')
                ->where('expedition_id', $expeditionId)
                ->whereRaw('LOWER(name) = ?', [mb_strtolower($name)])
                ->where('address_hash', $addrHash)
                ->first();
        }

        if ($existing) {
            $updates = [];
            if ($address !== '' && ! $existing->address) {
                $updates['address'] = $address;
            }
            if ($mapsUrl && ! $existing->maps_url) {
                $updates['maps_url'] = $mapsUrl;
            }
            if ($village && ! $existing->destination_village) {
                $updates['destination_village'] = $village;
            }
            if ($updates !== []) {
                $existing->update($updates);
            } else {
                $existing->touch();
            }

            return $existing;
        }

        return Recipient::withoutGlobalScope('expedition')->create([
            'expedition_id' => $expeditionId,
            'name' => $name,
            'phone' => $phone,
            'normalized_phone' => $normPhone,
            'address' => $address,
            'address_hash' => $addrHash,
            'maps_url' => $mapsUrl,
            'destination_province' => $province,
            'destination_city' => $city,
            'destination_district' => $district,
            'destination_village' => $village,
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    protected function normalizeRegion(mixed $region, string $fallback): array
    {
        if (is_array($region)) {
            return $region;
        }

        $name = is_string($region) && trim($region) !== '' ? trim($region) : $fallback;

        return ['name' => $name];
    }
}
