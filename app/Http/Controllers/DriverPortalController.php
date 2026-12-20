<?php

namespace App\Http\Controllers;

use App\Models\Driver;
use App\Models\DriverExpedition;
use App\Models\Manifest;
use App\Models\PaymentSettlement;
use App\Models\Shipment;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Storage;

class DriverPortalController extends Controller
{
    /**
     * Ambil ringkasan log aktivitas supir lintas ekspedisi (kemitraan, tugas, pengantaran, & COD).
     */
    public function activityLogs(Request $request)
    {
        $user = Auth::user();
        if (! $user) {
            return response()->json(['status' => 'error', 'logs' => []], 401);
        }

        $driver = DriverOnboardingController::findDriverForUser($user);
        $limit = max(1, min(100, (int) $request->query('limit', 30)));
        $category = (string) $request->query('category', 'all');

        $logs = collect();

        if ($driver) {
            // 1. Log status kemitraan ekspedisi
            if ($category === 'all' || $category === 'partnership') {
                $partnerships = DriverExpedition::where('driver_id', $driver->id)
                    ->with('expedition')
                    ->latest('updated_at')
                    ->take(30)
                    ->get();

                foreach ($partnerships as $p) {
                    $expName = $p->expedition?->name ?? 'Ekspedisi Mitra';
                    $ts = $p->status === 'ACTIVE'
                        ? ($p->partnered_at ?? $p->updated_at ?? $p->created_at)
                        : ($p->updated_at ?? $p->created_at);

                    [$title, $subtitle, $badge, $tone] = match ($p->status) {
                        'ACTIVE' => [
                            "Kemitraan {$expName} Aktif",
                            'Akun disetujui dan siap mengambil surat tugas.',
                            'Aktif',
                            'emerald',
                        ],
                        'INACTIVE' => [
                            "Kemitraan {$expName} Dinonaktifkan",
                            'Akses surat tugas untuk mitra ini sementara dihentikan.',
                            'Nonaktif',
                            'amber',
                        ],
                        'REJECTED' => [
                            "Kemitraan {$expName} Ditolak",
                            'Permohonan kemitraan ditolak oleh admin gudang.',
                            'Ditolak',
                            'rose',
                        ],
                        default => [
                            "Mengajukan Kemitraan ke {$expName}",
                            'Menunggu verifikasi dan persetujuan admin gudang.',
                            'Menunggu',
                            'blue',
                        ],
                    };

                    $logs->push([
                        'id' => 'prt-'.$p->id.'-'.$p->status,
                        'category' => 'partnership',
                        'title' => $title,
                        'subtitle' => $subtitle,
                        'badge' => $badge,
                        'tone' => $tone,
                        'icon' => 'ri-building-2-line',
                        'timestamp' => $ts ? $ts->timestamp : 0,
                        'time_formatted' => $ts ? $ts->format('d/m/Y H:i') : '-',
                        'time_human' => $ts ? $ts->diffForHumans() : '-',
                    ]);
                }
            }

            // 2. Log surat tugas / manifest
            if ($category === 'all' || $category === 'manifest') {
                $manifests = Manifest::withoutGlobalScope('expedition')
                    ->with('expedition')
                    ->withCount('kolis')
                    ->where('driver_id', $driver->id)
                    ->latest('updated_at')
                    ->take(30)
                    ->get();

                foreach ($manifests as $m) {
                    $expName = $m->expedition?->name ?? 'Ekspedisi';
                    $typeLabel = $m->manifest_type === 'PICKUP' ? 'Penjemputan' : 'Pengantaran';
                    $isDone = in_array($m->status, ['SELESAI', 'COMPLETED'], true);
                    $isCancelled = $m->status === 'CANCELLED';
                    $ts = $m->updated_at ?? $m->created_at;

                    $title = $isDone
                        ? "Selesai Tugas {$typeLabel} #{$m->id}"
                        : ($isCancelled
                            ? "Tugas {$typeLabel} #{$m->id} Dibatalkan"
                            : "Tugas {$typeLabel} #{$m->id}");

                    $logs->push([
                        'id' => 'mnf-'.$m->id.'-'.$m->status,
                        'category' => 'manifest',
                        'title' => $title,
                        'subtitle' => "{$expName} · {$m->kolis_count} koli",
                        'badge' => $isDone ? 'Selesai' : ($isCancelled ? 'Batal' : ($m->status === 'IN_TRANSIT' ? 'Berjalan' : 'Siap')),
                        'tone' => $isDone ? 'emerald' : ($isCancelled ? 'rose' : 'blue'),
                        'icon' => $m->manifest_type === 'PICKUP' ? 'ri-inbox-unarchive-line' : 'ri-truck-line',
                        'timestamp' => $ts ? $ts->timestamp : 0,
                        'time_formatted' => $ts ? $ts->format('d/m/Y H:i') : '-',
                        'time_human' => $ts ? $ts->diffForHumans() : '-',
                    ]);
                }
            }

            // 3. Log penagihan & setoran COD
            if ($category === 'all' || $category === 'finance') {
                $collectedShipments = Shipment::withoutGlobalScope('expedition')
                    ->with('expedition')
                    ->where('driver_collected_by', $user->id)
                    ->whereNotNull('driver_collected_at')
                    ->latest('driver_collected_at')
                    ->take(20)
                    ->get();

                foreach ($collectedShipments as $s) {
                    $expName = $s->expedition?->name ?? 'Ekspedisi';
                    $amountText = 'Rp '.number_format((float) $s->total_cod, 0, ',', '.');
                    $isPaid = $s->payment_status === Shipment::PAYMENT_PAID;

                    $logs->push([
                        'id' => 'cod-col-'.$s->id,
                        'category' => 'finance',
                        'title' => "Terima COD {$amountText} ({$s->tracking_number})",
                        'subtitle' => "{$expName} · Penerima: ".($s->recipient_name ?: '-'),
                        'badge' => $isPaid ? 'Sudah Setor' : 'Pegang Tunai',
                        'tone' => $isPaid ? 'emerald' : 'amber',
                        'icon' => 'ri-hand-coin-line',
                        'timestamp' => $s->driver_collected_at ? $s->driver_collected_at->timestamp : 0,
                        'time_formatted' => $s->driver_collected_at ? $s->driver_collected_at->format('d/m/Y H:i') : '-',
                        'time_human' => $s->driver_collected_at ? $s->driver_collected_at->diffForHumans() : '-',
                    ]);
                }

                $settlements = PaymentSettlement::withoutGlobalScope('expedition')
                    ->with(['shipment', 'expedition'])
                    ->where('driver_id', $driver->id)
                    ->where('settlement_scope', 'COD')
                    ->latest('settled_at')
                    ->take(20)
                    ->get();

                foreach ($settlements as $st) {
                    $expName = $st->expedition?->name ?? 'Ekspedisi';
                    $resi = $st->shipment?->tracking_number ?? '-';
                    $amountText = 'Rp '.number_format((float) $st->amount, 0, ',', '.');
                    $ts = $st->settled_at ?? $st->created_at;

                    $logs->push([
                        'id' => 'cod-stl-'.$st->id,
                        'category' => 'finance',
                        'title' => "Setoran COD {$amountText} Lunas ({$resi})",
                        'subtitle' => "{$expName} · Metode: ".($st->method === 'TRANSFER_BOSS' ? 'Transfer' : 'Tunai Kasir'),
                        'badge' => 'Terverifikasi',
                        'tone' => 'emerald',
                        'icon' => 'ri-checkbox-circle-line',
                        'timestamp' => $ts ? $ts->timestamp : 0,
                        'time_formatted' => $ts ? $ts->format('d/m/Y H:i') : '-',
                        'time_human' => $ts ? $ts->diffForHumans() : '-',
                    ]);
                }
            }
        }

        $sorted = $logs->sortByDesc('timestamp')->take($limit)->values();

        return response()->json([
            'status' => 'success',
            'logs' => $sorted,
        ]);
    }

    /**
     * Riwayat surat jalan & pengiriman / penjemputan milik supir lintas ekspedisi.
     */
    public function history(Request $request)
    {
        $user = Auth::user();
        if (! $user) {
            return response()->json(['status' => 'error'], 401);
        }

        $driver = DriverOnboardingController::findDriverForUser($user);
        if (! $driver) {
            return response()->json([
                'status' => 'success',
                'summary' => [
                    'total_manifests' => 0,
                    'completed_manifests' => 0,
                    'active_manifests' => 0,
                    'total_shipments' => 0,
                    'total_kolis' => 0,
                ],
                'manifests' => [],
            ]);
        }

        $typeFilter = strtoupper((string) $request->query('type', 'ALL'));
        $statusFilter = strtoupper((string) $request->query('status', 'ALL'));

        $allManifests = Manifest::withoutGlobalScope('expedition')
            ->with([
                'expedition',
                'originWarehouse',
                'destinationWarehouse',
                'kolis' => fn ($q) => $q->withoutGlobalScope('expedition')->with([
                    'shipment' => fn ($sq) => $sq->withoutGlobalScope('expedition')->with('sender'),
                ]),
            ])
            ->where('driver_id', $driver->id)
            ->orderByDesc('id')
            ->take(60)
            ->get();

        $summary = [
            'total_manifests' => $allManifests->count(),
            'completed_manifests' => $allManifests->whereIn('status', ['SELESAI', 'COMPLETED'])->count(),
            'active_manifests' => $allManifests->where('status', 'IN_TRANSIT')->count(),
            'total_kolis' => $allManifests->sum(fn (Manifest $m) => $m->kolis->count()),
            'total_shipments' => $allManifests->sum(fn (Manifest $m) => $m->kolis->pluck('shipment_id')->filter()->unique()->count()),
        ];

        $filtered = $allManifests->filter(function (Manifest $m) use ($typeFilter, $statusFilter) {
            if ($typeFilter !== 'ALL' && $m->manifest_type !== $typeFilter) {
                return false;
            }
            if ($statusFilter === 'COMPLETED' && ! in_array($m->status, ['SELESAI', 'COMPLETED'], true)) {
                return false;
            }
            if ($statusFilter === 'ACTIVE' && $m->status !== 'IN_TRANSIT') {
                return false;
            }

            return true;
        });

        $mapped = $filtered->map(function (Manifest $m) {
            $shipments = $m->kolis
                ->filter(fn ($k) => $k->shipment !== null)
                ->groupBy('shipment_id')
                ->map(function ($kolis) use ($m) {
                    $s = $kolis->first()->shipment;
                    $cityName = is_array($s->destination_city)
                        ? ($s->destination_city['name'] ?? '-')
                        : ($s->destination_city ?? '-');
                    $partyName = $m->manifest_type === 'PICKUP'
                        ? ($s->sender?->business_name ?? $s->sender?->owner_name ?? 'Pengirim')
                        : ($s->recipient_name ?? 'Penerima');

                    return [
                        'id' => $s->id,
                        'tracking_number' => $s->tracking_number,
                        'party_name' => $partyName,
                        'destination' => $cityName,
                        'koli_count' => $kolis->count(),
                        'status' => $s->current_status,
                        'total_cod' => (float) ($s->total_cod ?? 0),
                        'payment_status' => $s->payment_status,
                        'delivered_at' => $s->delivered_at?->format('d/m/Y H:i'),
                        'pod_photo_url' => $s->pod_photo_path ? Storage::url($s->pod_photo_path) : null,
                    ];
                })
                ->values();

            $isCompleted = in_array($m->status, ['SELESAI', 'COMPLETED'], true);

            return [
                'id' => $m->id,
                'manifest_type' => $m->manifest_type,
                'manifest_type_label' => $m->manifest_type === 'PICKUP' ? 'Penjemputan' : 'Pengantaran',
                'status' => $m->status,
                'is_completed' => $isCompleted,
                'expedition_name' => $m->expedition?->name ?? 'Ekspedisi',
                'vehicle_name' => $m->vehicle_name ?: '-',
                'origin_name' => $m->originWarehouse?->name,
                'destination_name' => $m->destinationWarehouse?->name,
                'total_kolis' => $m->kolis->count(),
                'total_shipments' => $shipments->count(),
                'created_at' => $m->created_at?->format('d/m/Y H:i'),
                'updated_at' => $m->updated_at?->format('d/m/Y H:i'),
                'shipments' => $shipments,
            ];
        })->values();

        return response()->json([
            'status' => 'success',
            'summary' => $summary,
            'manifests' => $mapped,
        ]);
    }

    /**
     * Ringkasan keuangan COD & setoran tunai supir lintas ekspedisi.
     */
    public function finance(Request $request)
    {
        $user = Auth::user();
        if (! $user) {
            return response()->json(['status' => 'error'], 401);
        }

        $driver = DriverOnboardingController::findDriverForUser($user);

        // 1. Tagihan COD yang masih dipegang supir atau menunggu verifikasi transfer
        $unsettledShipments = Shipment::withoutGlobalScope('expedition')
            ->with(['expedition', 'sender'])
            ->where('driver_collected_by', $user->id)
            ->whereIn('payment_status', [
                Shipment::PAYMENT_COLLECTED_BY_DRIVER,
                Shipment::PAYMENT_PENDING_VERIFICATION,
            ])
            ->orderByDesc('driver_collected_at')
            ->get();

        $cashOnHandList = $unsettledShipments->where('payment_status', Shipment::PAYMENT_COLLECTED_BY_DRIVER);
        $pendingVerifyList = $unsettledShipments->where('payment_status', Shipment::PAYMENT_PENDING_VERIFICATION);

        $todayCollected = (float) Shipment::withoutGlobalScope('expedition')
            ->where('driver_collected_by', $user->id)
            ->whereDate('driver_collected_at', now()->toDateString())
            ->sum('total_cod');

        // 2. Riwayat setoran COD yang sudah diverifikasi keuangan
        $settlementsQuery = PaymentSettlement::withoutGlobalScope('expedition')
            ->with(['shipment', 'expedition', 'verifier'])
            ->where('settlement_scope', 'COD');

        if ($driver) {
            $settlementsQuery->where(function ($q) use ($driver, $user) {
                $q->where('driver_id', $driver->id)
                    ->orWhereHas('shipment', fn ($sq) => $sq->withoutGlobalScope('expedition')->where('driver_collected_by', $user->id));
            });
        } else {
            $settlementsQuery->whereHas('shipment', fn ($sq) => $sq->withoutGlobalScope('expedition')->where('driver_collected_by', $user->id));
        }

        $settlements = $settlementsQuery
            ->orderByDesc('settled_at')
            ->take(50)
            ->get();

        $unsettledMapped = $unsettledShipments->map(function (Shipment $s) {
            return [
                'id' => $s->id,
                'tracking_number' => $s->tracking_number,
                'recipient_name' => $s->recipient_name ?: '-',
                'sender_name' => $s->sender?->business_name ?? $s->sender?->owner_name ?? '-',
                'expedition_name' => $s->expedition?->name ?? 'Ekspedisi',
                'total_cod' => (float) ($s->total_cod ?? 0),
                'payment_status' => $s->payment_status,
                'payment_method' => $s->payment_method,
                'driver_collected_at' => $s->driver_collected_at?->format('d/m/Y H:i'),
            ];
        })->values();

        $settlementsMapped = $settlements->map(function (PaymentSettlement $st) {
            return [
                'id' => $st->id,
                'tracking_number' => $st->shipment?->tracking_number ?? '-',
                'recipient_name' => $st->shipment?->recipient_name ?? '-',
                'expedition_name' => $st->expedition?->name ?? 'Ekspedisi',
                'amount' => (float) ($st->amount ?? 0),
                'method' => $st->method,
                'method_label' => $st->method === 'TRANSFER_BOSS' ? 'Transfer Rekening' : 'Tunai ke Kasir',
                'verifier_name' => $st->verifier?->name ?? 'Admin Keuangan',
                'notes' => $st->notes,
                'settled_at' => $st->settled_at?->format('d/m/Y H:i'),
            ];
        })->values();

        return response()->json([
            'status' => 'success',
            'summary' => [
                'cash_on_hand' => (float) $cashOnHandList->sum('total_cod'),
                'cash_on_hand_count' => $cashOnHandList->count(),
                'pending_verification' => (float) $pendingVerifyList->sum('total_cod'),
                'pending_verification_count' => $pendingVerifyList->count(),
                'total_settled' => (float) $settlements->sum('amount'),
                'total_settled_count' => $settlements->count(),
                'today_collected' => $todayCollected,
            ],
            'unsettled_cod' => $unsettledMapped,
            'settlements' => $settlementsMapped,
        ]);
    }
}
