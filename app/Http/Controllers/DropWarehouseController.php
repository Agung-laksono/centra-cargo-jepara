<?php

namespace App\Http\Controllers;

use App\Events\ShipmentDelivered;
use App\Models\Koli;
use App\Models\Manifest;
use App\Models\Shipment;
use App\Models\Warehouse;
use App\Services\FcmService;
use App\Services\TrackingService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

class DropWarehouseController extends Controller
{
    public function index(Request $request): Response|RedirectResponse
    {
        $user = auth()->user();

        if ($user && $user->isMainWarehouseStaff()) {
            return redirect()->route('inbound');
        }

        $dropWarehouses = Warehouse::where('type', Warehouse::TYPE_DROP)
            ->orderBy('id')
            ->get();

        $requestedWarehouseId = $request->query('warehouse_id') ? (int) $request->query('warehouse_id') : null;
        $targetWarehouseId = $user?->warehouse_id
            ?: ($requestedWarehouseId && $dropWarehouses->contains('id', $requestedWarehouseId)
                ? $requestedWarehouseId
                : $dropWarehouses->first()?->id);

        $activeWarehouse = $targetWarehouseId ? Warehouse::find($targetWarehouseId) : null;

        $incomingManifests = collect();
        $stockShipments = collect();
        $completedManifestsToday = collect();
        $completedSelfPickupsToday = collect();

        if ($targetWarehouseId) {
            $incomingManifests = Manifest::with([
                'driver',
                'originWarehouse',
                'destinationWarehouse',
                'kolis.shipment.sender',
            ])
                ->where('manifest_type', 'DELIVERY')
                ->where('destination_warehouse_id', $targetWarehouseId)
                ->whereIn('status', ['PREPARING', 'IN_TRANSIT'])
                ->orderByDesc('created_at')
                ->get()
                ->map(function (Manifest $m): array {
                    $koliIds = $m->kolis->pluck('id')->values();
                    $scannedCount = $m->kolis->where('physical_status', Koli::STATUS_DI_GUDANG)->count();

                    return [
                        'id' => $m->id,
                        'token' => $m->magic_link_token,
                        'status' => $m->status,
                        'driver_name' => $m->driver?->name ?? ($m->vendor_name ? 'Vendor: '.$m->vendor_name : 'Armada Lintas'),
                        'vehicle_name' => $m->vehicle_name ?: ($m->driver?->vehicle_name ?? '-'),
                        'origin_warehouse_name' => $m->originWarehouse?->name ?? 'Gudang Utama',
                        'destination_warehouse_id' => $m->destination_warehouse_id,
                        'destination_warehouse_name' => $m->destinationWarehouse?->name ?? 'Gudang Drop',
                        'created_at' => $m->created_at?->format('d/m/Y H:i'),
                        'koli_ids' => $koliIds,
                        'total_koli' => $koliIds->count(),
                        'scanned_koli_count' => $scannedCount,
                        'kolis' => $m->kolis->map(function (Koli $k): array {
                            $shipment = $k->shipment;

                            return [
                                'id' => $k->id,
                                'barcode_id' => $k->barcode_id,
                                'koli_number' => $k->koli_number,
                                'total_koli' => $k->total_koli,
                                'description' => $k->description,
                                'physical_status' => $k->physical_status,
                                'shipment_id' => $k->shipment_id,
                                'tracking_number' => $shipment?->tracking_number ?? '-',
                                'sender' => $shipment?->sender
                                    ? ($shipment->sender->business_name ?? $shipment->sender->owner_name)
                                    : 'Tidak Diketahui',
                                'recipient_name' => $shipment?->recipient_name ?? '-',
                            ];
                        })->values(),
                    ];
                })->values();

            $stockShipments = Shipment::with(['sender', 'kolis', 'currentWarehouse'])
                ->where('current_warehouse_id', $targetWarehouseId)
                ->whereIn('current_status', [
                    'Di Gudang',
                    'DI_GUDANG',
                    'Sebagian di Gudang',
                    'SEBAGIAN_DI_GUDANG',
                ])
                ->orderByDesc('updated_at')
                ->get()
                ->map(fn (Shipment $s): array => $this->formatStockShipment($s))
                ->values();

            $completedManifestsToday = Manifest::with(['driver', 'originWarehouse', 'destinationWarehouse', 'kolis'])
                ->where('manifest_type', 'DELIVERY')
                ->where('destination_warehouse_id', $targetWarehouseId)
                ->where('status', 'COMPLETED')
                ->where('updated_at', '>=', now()->startOfDay())
                ->orderByDesc('updated_at')
                ->take(20)
                ->get()
                ->map(fn (Manifest $m): array => [
                    'id' => $m->id,
                    'driver_name' => $m->driver?->name ?? ($m->vendor_name ? 'Vendor: '.$m->vendor_name : 'Armada Lintas'),
                    'vehicle_name' => $m->vehicle_name ?: ($m->driver?->vehicle_name ?? '-'),
                    'origin_warehouse_name' => $m->originWarehouse?->name ?? 'Gudang Utama',
                    'total_koli' => $m->kolis->count(),
                    'completed_at' => $m->updated_at?->format('d/m/Y H:i'),
                ])->values();

            $completedSelfPickupsToday = Shipment::with(['sender', 'kolis'])
                ->where('current_warehouse_id', $targetWarehouseId)
                ->whereIn('current_status', ['Selesai', 'SELESAI'])
                ->where('delivered_at', '>=', now()->startOfDay())
                ->orderByDesc('delivered_at')
                ->take(20)
                ->get()
                ->map(fn (Shipment $s): array => [
                    'id' => $s->id,
                    'tracking_number' => $s->tracking_number,
                    'recipient_name' => $s->recipient_name,
                    'received_by_name' => $s->received_by_name,
                    'delivered_at' => $s->delivered_at?->format('H:i'),
                    'pod_photo_url' => $s->pod_photo_path ? Storage::url($s->pod_photo_path) : null,
                    'payment_type' => $s->payment_type,
                    'total_cod' => (float) $s->total_cod,
                    'payment_method' => $s->payment_method,
                    'total_koli' => $s->kolis->count(),
                ])->values();
        }

        return Inertia::render('InboundDrop', [
            'activeWarehouse' => $activeWarehouse ? [
                'id' => $activeWarehouse->id,
                'name' => $activeWarehouse->name,
                'city' => $activeWarehouse->city,
                'type' => $activeWarehouse->type,
            ] : null,
            'dropWarehouses' => $dropWarehouses->map(fn (Warehouse $w): array => [
                'id' => $w->id,
                'name' => $w->name,
                'city' => $w->city,
            ])->values(),
            'incomingManifests' => $incomingManifests,
            'stockShipments' => $stockShipments,
            'completedManifestsToday' => $completedManifestsToday,
            'completedSelfPickupsToday' => $completedSelfPickupsToday,
        ]);
    }

    public function selfPickup(Request $request, TrackingService $trackingService): JsonResponse
    {
        $user = auth()->user();
        abort_unless(
            $user && ($user->isWarehouseStaff() || in_array($user->role, ['ADMIN', 'SUPER_ADMIN', 'OWNER'], true)),
            403,
            'Anda tidak memiliki izin melakukan serah terima gudang drop.'
        );

        $validated = $request->validate([
            'shipment_id' => 'required|integer|exists:shipments,id',
            'received_by_name' => 'required|string|max:255',
            'pod_photo' => 'nullable|image|max:5120',
            'pod_photo_base64' => 'nullable|string',
            'payment_method' => 'nullable|in:CASH_OFFICE,TRANSFER_BOSS,TEMPO',
            'payment_proof' => 'nullable|image|max:5120',
            'payment_proof_base64' => 'nullable|string',
            'payment_notes' => 'nullable|string|max:1000',
        ]);

        $shipment = Shipment::with(['kolis', 'currentWarehouse'])->findOrFail($validated['shipment_id']);

        if ($user->warehouse_id && (int) $shipment->current_warehouse_id !== (int) $user->warehouse_id) {
            abort(403, 'Resi ini tidak berada di gudang Anda.');
        }

        if (in_array($shipment->current_status, ['Selesai', 'SELESAI', 'Terkirim', 'Batal'], true)) {
            throw ValidationException::withMessages([
                'shipment_id' => 'Resi ini sudah diselesaikan sebelumnya.',
            ]);
        }

        if (! in_array($shipment->current_status, ['Di Gudang', 'DI_GUDANG'], true)) {
            throw ValidationException::withMessages([
                'shipment_id' => 'Semua koli resi ini harus sudah berstatus Di Gudang sebelum diserahkan ke penerima.',
            ]);
        }

        $podPhotoPath = $this->storePhoto($request, 'pod_photo', 'pod_photo_base64', 'pod', 'pod_drop_'.$shipment->id);
        if (! $podPhotoPath) {
            throw ValidationException::withMessages([
                'pod_photo' => 'Foto bukti serah terima (POD) wajib dilampirkan.',
            ]);
        }

        $needsCod = $shipment->payment_type === 'COD'
            && (float) $shipment->total_cod > 0
            && $shipment->payment_status !== Shipment::PAYMENT_PAID;

        $needsRecipientFreight = $shipment->freight_payer === Shipment::FREIGHT_PAYER_RECIPIENT
            && (float) $shipment->freight_fee > 0
            && $shipment->freight_status !== Shipment::FREIGHT_PAID;

        $paymentMethod = $validated['payment_method'] ?? null;
        if (($needsCod || $needsRecipientFreight) && ! $paymentMethod) {
            throw ValidationException::withMessages([
                'payment_method' => 'Metode pembayaran wajib dipilih untuk resi COD / ongkir bayar tujuan.',
            ]);
        }

        $paymentProofPath = $this->storePhoto(
            $request,
            'payment_proof',
            'payment_proof_base64',
            'payment_proofs',
            'proof_drop_'.$shipment->id
        );

        DB::transaction(function () use (
            $shipment,
            $validated,
            $podPhotoPath,
            $paymentMethod,
            $paymentProofPath,
            $needsCod,
            $needsRecipientFreight,
            $user,
            $trackingService
        ): void {
            $receiverName = trim($validated['received_by_name']);
            $warehouseName = $shipment->currentWarehouse?->name ?? 'Gudang Drop';
            $notes = ! empty($validated['payment_notes']) ? trim($validated['payment_notes']) : null;

            $updatePayload = [
                'current_status' => 'Selesai',
                'received_by_name' => $receiverName,
                'delivered_at' => now(),
                'pod_photo_path' => $podPhotoPath,
            ];

            $paymentLogNote = '';

            if ($needsCod && $paymentMethod) {
                $updatePayload['payment_method'] = $paymentMethod;
                if ($paymentProofPath) {
                    $updatePayload['payment_proof_path'] = $paymentProofPath;
                }
                if ($notes) {
                    $updatePayload['payment_notes'] = $notes;
                }

                if ($paymentMethod === 'CASH_OFFICE') {
                    $updatePayload['payment_status'] = Shipment::PAYMENT_PENDING_VERIFICATION;
                    $updatePayload['driver_collected_at'] = now();
                    $updatePayload['driver_collected_by'] = $user->id;
                    $paymentLogNote = " Pembayaran COD diterima tunai di {$warehouseName} oleh {$user->name} (menunggu verifikasi Keuangan).";
                } elseif ($paymentMethod === 'TRANSFER_BOSS') {
                    $updatePayload['payment_status'] = Shipment::PAYMENT_PENDING_VERIFICATION;
                    $paymentLogNote = ' Pembayaran COD via transfer rekening (menunggu verifikasi mutasi Keuangan).';
                } else {
                    $updatePayload['payment_status'] = Shipment::PAYMENT_UNPAID;
                    $suffix = $notes ? " ({$notes})" : '';
                    $paymentLogNote = " Pembayaran COD belum diterima / tempo{$suffix}.";
                }
            }

            if ($needsRecipientFreight && $paymentMethod) {
                if (in_array($paymentMethod, ['CASH_OFFICE', 'TRANSFER_BOSS'], true)) {
                    $updatePayload['freight_payment_method'] = $paymentMethod;
                    $updatePayload['freight_status'] = Shipment::FREIGHT_PENDING_VERIFICATION;
                    if ($paymentProofPath && ! $needsCod) {
                        $updatePayload['freight_proof_path'] = $paymentProofPath;
                    }
                    if ($notes) {
                        $updatePayload['freight_notes'] = $notes;
                    }
                    if ($paymentLogNote === '') {
                        $paymentLogNote = $paymentMethod === 'CASH_OFFICE'
                            ? " Ongkir tujuan dibayar tunai di {$warehouseName} (menunggu verifikasi Keuangan)."
                            : ' Ongkir tujuan via transfer rekening (menunggu verifikasi Keuangan).';
                    }
                } else {
                    $updatePayload['freight_status'] = Shipment::FREIGHT_UNPAID;
                    if ($notes) {
                        $updatePayload['freight_notes'] = $notes;
                    }
                }
            }

            $shipment->update($updatePayload);

            $shipment->kolis()->update([
                'physical_status' => Koli::STATUS_TERKIRIM,
            ]);

            $trackingService->logStatus(
                $shipment->id,
                'Selesai',
                "Barang diambil langsung di {$warehouseName} oleh {$receiverName} (diserahkan oleh {$user->name}).{$paymentLogNote}"
            );
        });

        try {
            $shipment->refresh();
            broadcast(new ShipmentDelivered($shipment));
            if ($shipment->expedition_id) {
                app(FcmService::class)->sendToExpeditionAdmins(
                    $shipment->expedition_id,
                    'Paket Diambil di Gudang Drop',
                    "Resi {$shipment->tracking_number} diambil langsung oleh {$validated['received_by_name']}.",
                    ['url' => '/dashboard', 'type' => 'shipment_delivered']
                );
            }
        } catch (\Throwable $e) {
            Log::warning('Drop self-pickup broadcast/FCM error: '.$e->getMessage());
        }

        return response()->json([
            'status' => 'success',
            'message' => "Resi {$shipment->tracking_number} berhasil diserahkan ke {$validated['received_by_name']}.",
        ]);
    }

    private function formatStockShipment(Shipment $shipment): array
    {
        $cityName = is_array($shipment->destination_city)
            ? ($shipment->destination_city['name'] ?? '-')
            : ($shipment->destination_city ?? '-');
        $districtName = is_array($shipment->destination_district)
            ? ($shipment->destination_district['name'] ?? '')
            : ($shipment->destination_district ?? '');

        $needsCod = $shipment->payment_type === 'COD'
            && (float) $shipment->total_cod > 0
            && $shipment->payment_status !== Shipment::PAYMENT_PAID;

        $needsFreight = $shipment->freight_payer === Shipment::FREIGHT_PAYER_RECIPIENT
            && (float) $shipment->freight_fee > 0
            && $shipment->freight_status !== Shipment::FREIGHT_PAID;

        return [
            'id' => $shipment->id,
            'tracking_number' => $shipment->tracking_number,
            'sender' => $shipment->sender
                ? ($shipment->sender->business_name ?? $shipment->sender->owner_name)
                : 'Tidak Diketahui',
            'recipient_name' => $shipment->recipient_name,
            'recipient_phone' => $shipment->recipient_phone,
            'recipient_address' => $shipment->recipient_address,
            'destination' => trim($cityName.($districtName ? ', '.$districtName : ''), ', '),
            'current_status' => $shipment->current_status,
            'current_warehouse_id' => $shipment->current_warehouse_id,
            'current_warehouse_name' => $shipment->currentWarehouse?->name,
            'total_koli' => $shipment->kolis->count(),
            'payment_type' => $shipment->payment_type,
            'total_cod' => (float) $shipment->total_cod,
            'payment_status' => $shipment->payment_status,
            'freight_payer' => $shipment->freight_payer ?? Shipment::FREIGHT_PAYER_SENDER,
            'freight_fee' => (float) $shipment->freight_fee,
            'freight_status' => $shipment->freight_status,
            'needs_cod_payment' => $needsCod,
            'needs_freight_payment' => $needsFreight,
            'kolis' => $shipment->kolis->map(fn (Koli $k): array => [
                'id' => $k->id,
                'barcode_id' => $k->barcode_id,
                'koli_number' => $k->koli_number,
                'total_koli' => $k->total_koli,
                'description' => $k->description,
                'physical_status' => $k->physical_status,
            ])->values(),
        ];
    }

    private function storePhoto(
        Request $request,
        string $fileField,
        string $base64Field,
        string $folder,
        string $prefix
    ): ?string {
        if ($request->hasFile($fileField)) {
            return $request->file($fileField)->store($folder, 'public');
        }

        $rawBase64 = $request->input($base64Field);
        if (! is_string($rawBase64) || trim($rawBase64) === '') {
            return null;
        }

        $cleaned = preg_replace('#^data:image/\w+;base64,#i', '', $rawBase64);
        $decoded = base64_decode((string) $cleaned, true);
        if ($decoded === false || $decoded === '') {
            return null;
        }

        $path = $folder.'/'.$prefix.'_'.time().'.png';
        Storage::disk('public')->put($path, $decoded);

        return $path;
    }
}
