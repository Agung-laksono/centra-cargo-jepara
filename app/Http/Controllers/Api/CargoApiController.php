<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Koli;
use App\Models\Sender;
use App\Models\Shipment;
use App\Services\ShipmentCreationService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class CargoApiController extends Controller
{
    /**
     * Ringkasan Dashboard & Metrik Operasional
     */
    public function dashboard()
    {
        $today = now()->startOfDay();

        $menungguPickup = Shipment::where('current_status', 'MENUNGGU_BARANG')->count();
        $diGudang = Shipment::where('current_status', 'DI_GUDANG')->count();
        $dalamPerjalanan = Shipment::where('current_status', 'DALAM_PENGIRIMAN')->count();
        $terkirimBulanIni = Shipment::where('current_status', 'SELESAI')
            ->whereMonth('created_at', now()->month)
            ->count();

        $totalKoliHariIni = Koli::whereDate('created_at', today())->count();
        $activeResiCount = Shipment::where('current_status', '!=', 'SELESAI')->count();

        $recentShipments = Shipment::with(['sender', 'kolis'])
            ->orderBy('created_at', 'desc')
            ->limit(10)
            ->get();

        return response()->json([
            'status' => 'success',
            'data' => [
                'stats' => [
                    'menunggu_pickup' => $menungguPickup,
                    'di_gudang' => $diGudang,
                    'dalam_perjalanan' => $dalamPerjalanan,
                    'terkirim_bulan_ini' => $terkirimBulanIni,
                    'total_koli_hari_ini' => $totalKoliHariIni,
                    'resi_aktif' => $activeResiCount,
                    'uang_cod_di_supir' => 3500000,
                    'omset_bulan_ini' => 15450000,
                ],
                'recent_shipments' => $recentShipments,
            ],
        ]);
    }

    /**
     * Daftar Resi Pengiriman
     */
    public function getShipments(Request $request)
    {
        $query = Shipment::with(['sender', 'kolis', 'items'])->orderBy('created_at', 'desc');

        if ($request->has('search') && ! empty($request->search)) {
            $s = trim($request->search);
            $query->where(function ($q) use ($s) {
                $q->where('tracking_number', 'like', "%{$s}%")
                    ->orWhere('recipient_name', 'like', "%{$s}%")
                    ->orWhere('recipient_phone', 'like', "%{$s}%");
            });
        }

        if ($request->has('status') && ! empty($request->status) && $request->status !== 'Semua') {
            $query->where('current_status', $request->status);
        }

        $shipments = $query->paginate($request->get('limit', 20));

        return response()->json([
            'status' => 'success',
            'data' => $shipments,
        ]);
    }

    /**
     * Buat Resi Baru (REST API)
     */
    public function storeShipment(Request $request, ShipmentCreationService $shipmentCreationService): JsonResponse
    {
        $validated = $request->validate([
            'sender_id' => 'required|exists:senders,id',
            'metode_pickup' => 'required|in:DROP_OFF,PICKUP',
            'recipient_name' => 'required|string|max:255',
            'recipient_phone' => 'required|string|max:50',
            'destination_province' => 'nullable',
            'destination_city' => 'nullable',
            'destination_district' => 'nullable',
            'destination_village' => 'nullable|string|max:255',
            'recipient_address' => 'nullable|string|max:1000',
            'recipient_maps_url' => 'nullable|string|max:1000',
            'payment_type' => 'required|in:COD,PREPAID',
            'freight_payer' => 'nullable|in:SENDER,RECIPIENT',
            'goods_value' => 'nullable|numeric|min:0',
            'freight_fee' => 'required|numeric|min:0',
            'items' => 'required|array|min:1',
            'items.*.name' => 'required|string|max:255',
            'items.*.unit' => 'nullable|string|max:100',
            'items.*.qty' => 'required|integer|min:1',
            'items.*.koli_per_item' => 'required|integer|min:1',
        ]);

        foreach ($validated['items'] as &$item) {
            if (empty($item['unit'])) {
                $item['unit'] = 'Pcs';
            }
        }
        unset($item);

        $shipment = $shipmentCreationService->create($validated, $request->user(), 'api');

        return response()->json([
            'status' => 'success',
            'message' => 'Resi berhasil dibuat!',
            'data' => $shipment,
        ], 201);
    }

    /**
     * Master Data Pengirim (Senders)
     */
    public function getSenders()
    {
        $senders = Sender::orderBy('business_name', 'asc')->get();

        return response()->json([
            'status' => 'success',
            'data' => $senders,
        ]);
    }

    /**
     * Riwayat Pelanggan / Penerima (Recipients)
     */
    public function getRecipients()
    {
        $recipients = Shipment::select('recipient_name', 'recipient_phone', 'recipient_address', 'recipient_maps_url', 'destination_city', 'destination_district', 'destination_village', 'destination_province')
            ->whereNotNull('recipient_name')
            ->groupBy('recipient_phone', 'recipient_name', 'recipient_address', 'recipient_maps_url', 'destination_city', 'destination_district', 'destination_village', 'destination_province')
            ->orderBy('recipient_name', 'asc')
            ->limit(50)
            ->get();

        return response()->json([
            'status' => 'success',
            'data' => $recipients,
        ]);
    }

    /**
     * Lacak Resi Publik / Internal
     */
    public function trackResi($resi)
    {
        $cleanResi = trim(strtoupper($resi));
        $shipment = Shipment::with(['sender', 'kolis', 'items', 'trackingLogs'])
            ->where('tracking_number', $cleanResi)
            ->first();

        if (! $shipment) {
            return response()->json([
                'status' => 'error',
                'message' => "Nomor resi {$cleanResi} tidak ditemukan.",
            ], 404);
        }

        return response()->json([
            'status' => 'success',
            'data' => $shipment,
        ]);
    }
}
