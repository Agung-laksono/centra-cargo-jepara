<?php

namespace App\Http\Controllers;

use App\Models\Recipient;
use App\Models\Setting;
use App\Models\Shipment;
use App\Services\AiRecipientParserService;
use App\Services\ShipmentCreationService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

class ShipmentController extends Controller
{
    public function searchRecipients(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'q' => 'required|string|max:255',
            'type' => 'nullable|in:all,name,phone,address',
        ]);

        $q = trim($validated['q']);
        $type = $validated['type'] ?? 'all';

        if (mb_strlen($q) < 3) {
            return response()->json(['recipients' => []]);
        }

        $query = Recipient::query();

        if ($type === 'phone') {
            $digits = Recipient::normalizePhone($q);
            if (strlen($digits) < 4) {
                return response()->json(['recipients' => []]);
            }

            $rawDigits = preg_replace('/\D+/', '', $q);
            $variants = array_values(array_unique(array_filter([$digits, $rawDigits])));

            $query->where(function ($sub) use ($variants) {
                foreach ($variants as $variant) {
                    $sub->orWhere('normalized_phone', 'like', "%{$variant}%");
                }
            });
        } elseif ($type === 'address') {
            $words = array_values(array_filter(
                preg_split('/\s+/', $q) ?: [],
                fn ($w) => mb_strlen($w) >= 2
            ));

            if (empty($words)) {
                return response()->json(['recipients' => []]);
            }

            $query->whereNotNull('address')
                ->where('address', '!=', '');

            foreach ($words as $word) {
                $query->where('address', 'like', "%{$word}%");
            }
        } else {
            $norm = Recipient::normalizePhone($q);
            $query->where(function ($sub) use ($q, $norm) {
                $sub->where('name', 'like', "%{$q}%")
                    ->orWhere('phone', 'like', "%{$q}%")
                    ->orWhere('address', 'like', "%{$q}%");
                if (strlen($norm) >= 4) {
                    $sub->orWhere('normalized_phone', 'like', "%{$norm}%");
                }
            });
        }

        $recipients = $query
            ->orderByDesc('updated_at')
            ->limit(10)
            ->get()
            ->map(fn (Recipient $r) => $r->toOptionArray())
            ->values();

        return response()->json(['recipients' => $recipients]);
    }

    public function parseMessage(Request $request, AiRecipientParserService $aiParser): JsonResponse
    {
        $validated = $request->validate([
            'message' => 'required|string|max:2500',
        ]);

        try {
            $parsed = $aiParser->parseMessage($validated['message']);

            return response()->json([
                'status' => 'success',
                'data' => $parsed,
            ]);
        } catch (\Throwable $e) {
            return response()->json([
                'status' => 'error',
                'message' => $e->getMessage(),
            ], 422);
        }
    }

    public function store(Request $request, ShipmentCreationService $shipmentCreationService): RedirectResponse
    {
        $validated = $request->validate([
            'sender_id' => 'required|exists:senders,id',
            'recipient_id' => 'nullable|exists:recipients,id',
            'metode_pickup' => 'required|in:DROP_OFF,PICKUP',
            'recipient_name' => 'required|string|max:255',
            'recipient_phone' => 'required|string|max:50',
            'destination_province' => 'required|array',
            'destination_city' => 'required|array',
            'destination_district' => 'required|array',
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

        $shipment = $shipmentCreationService->create($validated, $request->user(), 'web');
        $trackingNumber = $shipment->tracking_number;

        return redirect()->route('buat-resi')->with([
            'success' => "Resi {$trackingNumber} telah berhasil dibuat!",
            'print_url' => route('shipments.print', ['trackingNumber' => $trackingNumber]),
            'tracking_number' => $trackingNumber,
        ]);
    }

    public function print(string $trackingNumber)
    {
        $shipment = Shipment::withoutGlobalScope('expedition')
            ->with([
                'sender' => function ($q) {
                    $q->withoutGlobalScope('expedition');
                },
                'kolis',
                'items',
            ])
            ->where('tracking_number', $trackingNumber)
            ->firstOrFail();

        $settingName = Setting::where('key', 'company_name')->first();
        $companyName = $settingName ? $settingName->value : 'GALANG FURNITURE CARGO';

        $settingTagline = Setting::where('key', 'company_tagline')->first();
        $companyTagline = $settingTagline ? $settingTagline->value : 'Layanan Pengiriman Cargo Terpercaya';

        return view('print-label', compact('shipment', 'companyName', 'companyTagline'));
    }
}
