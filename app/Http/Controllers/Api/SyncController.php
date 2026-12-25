<?php

namespace App\Http\Controllers\Api;

use App\Events\PickupCompleted;
use App\Events\ShipmentDelivered;
use App\Http\Controllers\Controller;
use App\Http\Controllers\DriverOnboardingController;
use App\Models\Koli;
use App\Models\Manifest;
use App\Models\Sender;
use App\Models\Shipment;
use App\Services\FcmService;
use App\Services\TrackingService;
use App\Services\WarehouseInboundService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;

class SyncController extends Controller
{
    public function __construct(
        protected TrackingService $trackingService,
        protected WarehouseInboundService $warehouseInboundService,
    ) {}

    /**
     * Menerima antrean sinkronisasi dari supir (DriverLintas)
     */
    public function driverSync(Request $request)
    {
        try {
            $authUser = auth()->user();
            if ($authUser) {
                $authDriver = DriverOnboardingController::findDriverForUser($authUser);
                if ($authDriver && $authDriver->isBlocked()) {
                    return response()->json([
                        'status' => 'error',
                        'message' => 'Akun supir Anda sedang diblokir oleh admin.',
                    ], 403);
                }
            }

            $action = $request->input('action');
            $data = $request->input('data');

            Log::info('Driver Sync Received: '.$action, $data ?? []);

            DB::beginTransaction();

            if ($action === 'update_route_order') {
                if (! empty($data['order']) && is_array($data['order'])) {
                    foreach ($data['order'] as $index => $shipmentId) {
                        Shipment::withoutGlobalScope('expedition')->where('id', $shipmentId)->update(['route_order' => $index + 1]);
                    }
                }
            } elseif ($action === 'lapor_kendala') {
                $shipmentId = $data['id'] ?? null;
                $alasan = $data['alasan'] ?? 'Kendala pengantaran';

                if ($shipmentId) {
                    $shipment = Shipment::withoutGlobalScope('expedition')->find($shipmentId);
                    if ($shipment) {
                        $shipment->update([
                            'current_status' => 'Kendala',
                        ]);
                        $this->trackingService->logStatus($shipmentId, 'Kendala', 'Kendala pengantaran: '.$alasan);
                        if ($shipment->expedition_id) {
                            try {
                                app(FcmService::class)->sendToExpeditionAdmins(
                                    $shipment->expedition_id,
                                    'Kendala Pengantaran',
                                    "Resi {$shipment->tracking_number}: {$alasan}",
                                    ['url' => '/dashboard', 'type' => 'shipment_issue']
                                );
                            } catch (\Throwable $e) {
                                Log::warning('FCM kendala failed: '.$e->getMessage());
                            }
                        }
                    }
                }
            } elseif ($action === 'selesaikan_antaran') {
                $shipmentId = $data['id'] ?? null;
                $filename = null;
                $paymentProofPath = null;

                if (! empty($data['fotoBase64'])) {
                    try {
                        $image = base64_decode(preg_replace('#^data:image/\w+;base64,#i', '', $data['fotoBase64']));
                        $filename = 'pod_'.$shipmentId.'_'.time().'.png';
                        Storage::disk('public')->put('pod/'.$filename, $image);
                    } catch (\Exception $e) {
                        Log::warning('Failed to save POD image: '.$e->getMessage());
                    }
                }

                if (! empty($data['payment_proof_base64'])) {
                    try {
                        $proofImage = base64_decode(preg_replace('#^data:image/\w+;base64,#i', '', $data['payment_proof_base64']));
                        $proofName = 'proof_'.$shipmentId.'_'.time().'.png';
                        Storage::disk('public')->put('payment_proofs/'.$proofName, $proofImage);
                        $paymentProofPath = 'payment_proofs/'.$proofName;
                    } catch (\Exception $e) {
                        Log::warning('Failed to save payment proof image: '.$e->getMessage());
                    }
                }

                if ($shipmentId) {
                    $shipment = Shipment::withoutGlobalScope('expedition')->find($shipmentId);
                    if ($shipment) {
                        $receiverLabel = ! empty($data['recipient_received_by'])
                            ? trim((string) $data['recipient_received_by'])
                            : $shipment->recipient_name;

                        $updatePayload = [
                            'current_status' => 'Selesai',
                            'received_by_name' => $receiverLabel,
                            'delivered_at' => now(),
                        ];

                        if ($filename) {
                            $updatePayload['pod_photo_path'] = 'pod/'.$filename;
                        }

                        $paymentLogNote = '';
                        if ($shipment->payment_type === 'COD' && (float) $shipment->total_cod > 0) {
                            $method = strtoupper((string) ($data['payment_method'] ?? 'CASH_DRIVER'));
                            if (! in_array($method, ['CASH_DRIVER', 'TRANSFER_BOSS', 'TEMPO'], true)) {
                                $method = 'CASH_DRIVER';
                            }

                            $updatePayload['payment_method'] = $method;
                            if ($paymentProofPath) {
                                $updatePayload['payment_proof_path'] = $paymentProofPath;
                            }
                            if (! empty($data['payment_note'])) {
                                $updatePayload['payment_notes'] = trim((string) $data['payment_note']);
                            }

                            if ($method === 'CASH_DRIVER') {
                                $updatePayload['payment_status'] = Shipment::PAYMENT_COLLECTED_BY_DRIVER;
                                $updatePayload['driver_collected_at'] = now();
                                $updatePayload['driver_collected_by'] = auth()->id();
                                $paymentLogNote = ' Pembayaran COD diterima tunai oleh kurir (menunggu setoran ke Keuangan).';
                            } elseif ($method === 'TRANSFER_BOSS') {
                                $updatePayload['payment_status'] = Shipment::PAYMENT_PENDING_VERIFICATION;
                                if ($shipment->freight_payer === Shipment::FREIGHT_PAYER_RECIPIENT) {
                                    $updatePayload['freight_status'] = Shipment::FREIGHT_PENDING_VERIFICATION;
                                }
                                $paymentLogNote = ' Penerima memilih transfer ke rekening Bos/Ekspedisi (menunggu verifikasi mutasi Keuangan).';
                            } else {
                                $updatePayload['payment_status'] = Shipment::PAYMENT_UNPAID;
                                $noteSuffix = ! empty($data['payment_note']) ? ' ('.$data['payment_note'].')' : '';
                                $paymentLogNote = ' Pembayaran COD belum diterima / tempo'.$noteSuffix.'.';
                            }
                        }

                        $shipment->update($updatePayload);

                        // Update seluruh koli shipment ini menjadi TERKIRIM
                        $shipment->kolis()->update([
                            'physical_status' => Koli::STATUS_TERKIRIM,
                        ]);

                        $this->trackingService->logStatus(
                            $shipmentId,
                            'Selesai',
                            'Barang telah diterima oleh '.$receiverLabel.'.'.$paymentLogNote
                        );

                        try {
                            broadcast(new ShipmentDelivered($shipment));
                            if ($shipment->expedition_id) {
                                app(FcmService::class)->sendToExpeditionAdmins(
                                    $shipment->expedition_id,
                                    'Resi Telah Terkirim',
                                    "Resi {$shipment->tracking_number} telah diterima oleh {$shipment->recipient_name}.",
                                    ['url' => '/dashboard', 'type' => 'shipment_delivered']
                                );
                            }
                        } catch (\Throwable $e) {
                            Log::warning('Broadcast ShipmentDelivered error: '.$e->getMessage());
                        }
                    }
                }
            }

            DB::commit();

            return response()->json(['status' => 'success', 'message' => 'Synced']);
        } catch (\Exception $e) {
            DB::rollBack();
            Log::error('Driver Sync Error: '.$e->getMessage());

            return response()->json(['status' => 'error', 'message' => $e->getMessage()], 500);
        }
    }

    /**
     * Menerima antrean sinkronisasi dari Petugas Gudang (Inbound)
     */
    public function inboundSync(Request $request)
    {
        try {
            $action = $request->input('action');

            if ($action === 'inbound_scan') {
                $koliIds = $request->input('koli_ids', []);
                $warehouseId = $request->input('warehouse_id') ? (int) $request->input('warehouse_id') : null;
                $manifestId = $request->input('manifest_id') ? (int) $request->input('manifest_id') : null;
                Log::info('Inbound Sync Received. Koli IDs: '.implode(',', $koliIds));

                if (! empty($koliIds)) {
                    $result = $this->warehouseInboundService->receiveKolis(
                        $koliIds,
                        $warehouseId,
                        $manifestId,
                        auth()->user()?->name
                    );

                    return response()->json([
                        'status' => 'success',
                        'message' => 'Synced',
                        'completed_manifests' => $result['completed_manifests'],
                    ]);
                }
            }

            return response()->json(['status' => 'success', 'message' => 'Synced']);
        } catch (\Exception $e) {
            DB::rollBack();
            Log::error('Inbound Sync Error: '.$e->getMessage());

            return response()->json(['status' => 'error', 'message' => $e->getMessage()], 500);
        }
    }

    /**
     * Menerima antrean sinkronisasi dari Supir Penjemputan (DriverPickup)
     */
    public function pickupSync(Request $request)
    {
        try {
            $action = $request->input('action');
            $data = $request->input('data', []);

            Log::info('Pickup Sync Received: '.$action, $data);

            if ($action === 'selesaikan_pickup') {
                $token = $data['token'] ?? null;
                $senderId = $data['sender_id'] ?? null;
                $scannedBarcodes = $data['scanned_barcodes'] ?? [];
                $isForce = (bool) ($data['force'] ?? false);
                $forceReason = $data['force_reason'] ?? null;

                if (! $token || ! $senderId) {
                    return response()->json(['status' => 'error', 'message' => 'Token & Sender ID wajib diisi'], 422);
                }

                $manifest = Manifest::withoutGlobalScope('expedition')
                    ->where('magic_link_token', $token)
                    ->with(['driver' => fn ($q) => $q->withoutGlobalScope('expedition')])
                    ->first();
                if (! $manifest) {
                    return response()->json(['status' => 'error', 'message' => 'Surat Jalan tidak ditemukan'], 404);
                }
                if ($manifest->driver && $manifest->driver->isBlocked()) {
                    return response()->json([
                        'status' => 'error',
                        'message' => 'Akun supir Anda sedang diblokir oleh admin.',
                    ], 403);
                }

                DB::beginTransaction();

                // Temukan koli yang terkait manifest ini dan milik sender_id
                $kolisQuery = $manifest->kolis()->whereHas('shipment', function ($q) use ($senderId) {
                    $q->withoutGlobalScope('expedition')->where('sender_id', $senderId);
                });
                $koliIds = $kolisQuery->pluck('kolis.id');

                // Update physical_status koli menjadi DI_ANGKUT
                Koli::whereIn('id', $koliIds)->update([
                    'physical_status' => Koli::STATUS_DI_ANGKUT,
                ]);

                // Temukan shipment yang berelasi
                $shipmentIds = Koli::whereIn('id', $koliIds)->pluck('shipment_id')->unique();
                Shipment::withoutGlobalScope('expedition')->whereIn('id', $shipmentIds)->update([
                    'current_status' => 'Diterima',
                ]);

                // Log audit ke manifest
                $scannedCount = count($scannedBarcodes);
                $totalKoli = $koliIds->count();
                $driverName = $manifest->driver ? $manifest->driver->name : 'Armada Penjemputan';

                $notes = $isForce
                    ? "[PAKSA SELESAI] Ter-scan: {$scannedCount}/{$totalKoli} koli. Alasan: ".($forceReason ?? 'Tidak disebutkan')
                    : "[SELESAI NORMAL] Semua {$scannedCount} koli ter-scan dan diverifikasi.";

                $manifest->update([
                    'is_force_completed' => $isForce,
                    'scanned_koli_count' => $scannedCount,
                    'pickup_notes' => ($manifest->pickup_notes ? $manifest->pickup_notes."\n" : '').now()->format('d/m/Y H:i').' — Sender #'.$senderId.': '.$notes,
                ]);

                foreach ($shipmentIds as $shipmentId) {
                    $this->trackingService->logStatus(
                        $shipmentId,
                        'Diterima',
                        "Barang telah dijemput dan dimuat oleh supir penjemputan ({$driverName})."
                    );
                }

                DB::commit();

                try {
                    $sender = Sender::withoutGlobalScope('expedition')->find($senderId);
                    broadcast(new PickupCompleted($manifest, (int) $senderId, (int) $scannedCount, (bool) $isForce, $sender?->business_name ?? $sender?->owner_name));
                } catch (\Throwable $e) {
                    Log::warning('Broadcast PickupCompleted error: '.$e->getMessage());
                }
            }

            return response()->json(['status' => 'success', 'message' => 'Synced']);
        } catch (\Exception $e) {
            DB::rollBack();
            Log::error('Pickup Sync Error: '.$e->getMessage());

            return response()->json(['status' => 'error', 'message' => $e->getMessage()], 500);
        }
    }
}
