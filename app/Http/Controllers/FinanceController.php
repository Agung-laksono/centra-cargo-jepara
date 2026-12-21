<?php

namespace App\Http\Controllers;

use App\Events\FinanceUpdated;
use App\Models\PaymentSettlement;
use App\Models\Sender;
use App\Models\SenderDisbursement;
use App\Models\SenderDisbursementItem;
use App\Models\Setting;
use App\Models\Shipment;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;
use Symfony\Component\HttpFoundation\StreamedResponse;

class FinanceController extends Controller
{
    protected function authorizeFinance(): void
    {
        $user = auth()->user();
        abort_unless(
            $user && in_array($user->role, ['ADMIN', 'SUPER_ADMIN', 'OWNER', 'KEUANGAN'], true),
            403,
            'Anda tidak memiliki akses ke modul Keuangan.'
        );
    }

    protected function buildFilteredQuery(Request $request)
    {
        $query = Shipment::with([
            'sender',
            'driverCollector.driver',
            'paymentVerifier',
            'freightVerifier',
            'disbursementItems.disbursement',
        ])->orderByDesc('created_at');

        if ($search = trim((string) $request->query('search', ''))) {
            $query->where(function ($q) use ($search) {
                $q->where('tracking_number', 'like', "%{$search}%")
                    ->orWhere('recipient_name', 'like', "%{$search}%")
                    ->orWhere('recipient_phone', 'like', "%{$search}%")
                    ->orWhereHas('sender', function ($sq) use ($search) {
                        $sq->where('business_name', 'like', "%{$search}%")
                            ->orWhere('owner_name', 'like', "%{$search}%");
                    });
            });
        }

        if ($codStatus = $request->query('cod_status')) {
            if ($codStatus !== 'ALL') {
                $query->where('payment_status', $codStatus);
            }
        }

        if ($freightStatus = $request->query('freight_status')) {
            if ($freightStatus !== 'ALL') {
                $query->where('freight_status', $freightStatus);
            }
        }

        if ($disbursementStatus = $request->query('disbursement_status')) {
            if ($disbursementStatus !== 'ALL') {
                $query->where('disbursement_status', $disbursementStatus);
            }
        }

        if ($senderId = $request->query('sender_id')) {
            $query->where('sender_id', $senderId);
        }

        if ($dateFrom = $request->query('date_from')) {
            $query->whereDate('created_at', '>=', $dateFrom);
        }

        if ($dateTo = $request->query('date_to')) {
            $query->whereDate('created_at', '<=', $dateTo);
        }

        return $query;
    }

    protected function transformShipment(Shipment $shipment): array
    {
        $latestDisbItem = $shipment->disbursementItems->sortByDesc('id')->first();
        $disbursement = $latestDisbItem?->disbursement;

        return [
            'id' => $shipment->id,
            'tracking_number' => $shipment->tracking_number,
            'created_at' => $shipment->created_at?->format('d/m/Y H:i'),
            'created_date' => $shipment->created_at?->format('Y-m-d'),
            'current_status' => $shipment->current_status ?? 'MENUNGGU_BARANG',
            'pod_photo_url' => $shipment->pod_photo_path ? Storage::url($shipment->pod_photo_path) : null,
            'received_by_name' => $shipment->received_by_name,
            'delivered_at' => $shipment->delivered_at?->format('d/m/Y H:i'),
            'payment_type' => $shipment->payment_type,
            'freight_payer' => $shipment->freight_payer ?? Shipment::FREIGHT_PAYER_SENDER,
            'goods_value' => (float) $shipment->goods_value,
            'freight_fee' => (float) $shipment->freight_fee,
            'total_cod' => (float) $shipment->total_cod,
            'payment_status' => $shipment->payment_status,
            'payment_method' => $shipment->payment_method,
            'payment_proof_url' => $shipment->payment_proof_path ? Storage::url($shipment->payment_proof_path) : null,
            'payment_notes' => $shipment->payment_notes,
            'driver_collected_at' => $shipment->driver_collected_at?->format('d/m/Y H:i'),
            'driver_collector_name' => $shipment->driverCollector?->name,
            'payment_verified_at' => $shipment->payment_verified_at?->format('d/m/Y H:i'),
            'payment_verifier_name' => $shipment->paymentVerifier?->name,
            'freight_status' => $shipment->freight_status ?? Shipment::FREIGHT_UNPAID,
            'freight_payment_method' => $shipment->freight_payment_method,
            'freight_proof_url' => $shipment->freight_proof_path ? Storage::url($shipment->freight_proof_path) : null,
            'freight_paid_at' => $shipment->freight_paid_at?->format('d/m/Y H:i'),
            'freight_verifier_name' => $shipment->freightVerifier?->name,
            'freight_notes' => $shipment->freight_notes,
            'disbursement_status' => $shipment->disbursement_status ?? Shipment::DISBURSEMENT_NOT_APPLICABLE,
            'disbursement_reference' => $disbursement?->reference_number,
            'disbursement_id' => $disbursement?->id,
            'disbursed_at' => $disbursement?->disbursed_at?->format('d/m/Y H:i'),
            'recipient_name' => $shipment->recipient_name,
            'recipient_phone' => $shipment->recipient_phone,
            'sender' => $shipment->sender ? [
                'id' => $shipment->sender->id,
                'business_name' => $shipment->sender->business_name,
                'owner_name' => $shipment->sender->owner_name,
                'phone' => $shipment->sender->phone,
                'bank_name' => $shipment->sender->bank_name,
                'bank_account_number' => $shipment->sender->bank_account_number,
                'bank_account_name' => $shipment->sender->bank_account_name,
            ] : null,
        ];
    }

    protected function formatWaPhone(?string $phone): ?string
    {
        if (! $phone) {
            return null;
        }
        $clean = preg_replace('/\D/', '', $phone);
        if (! $clean) {
            return null;
        }
        if (str_starts_with($clean, '0')) {
            $clean = '62'.substr($clean, 1);
        } elseif (! str_starts_with($clean, '62')) {
            $clean = '62'.$clean;
        }

        return $clean;
    }

    protected function buildDisbursementWaUrl(SenderDisbursement $disbursement): ?string
    {
        $phone = $this->formatWaPhone($disbursement->sender?->phone);
        if (! $phone) {
            return null;
        }

        $lines = [
            "Halo *{$disbursement->sender->business_name}* 🙏",
            "Berikut rincian penerusan/pencairan dana tagihan resi Anda:",
            "No. Referensi: *{$disbursement->reference_number}*",
            'Tanggal: '.$disbursement->disbursed_at->format('d/m/Y H:i'),
            '',
            '*Daftar Resi:*',
        ];

        foreach ($disbursement->items as $idx => $item) {
            $resi = $item->shipment?->tracking_number ?? '-';
            $penerima = $item->shipment?->recipient_name ?? '-';
            $nominal = number_format((float) $item->goods_value, 0, ',', '.');
            $lines[] = ($idx + 1).". {$resi} ({$penerima}) : Rp {$nominal}";
        }

        $lines[] = '';
        $lines[] = 'Total Tagihan Barang: Rp '.number_format((float) $disbursement->total_goods_value, 0, ',', '.');
        if ((float) $disbursement->freight_deduction > 0) {
            $lines[] = 'Potong Ongkos Kirim: -Rp '.number_format((float) $disbursement->freight_deduction, 0, ',', '.');
        }
        if ((float) $disbursement->other_adjustment > 0) {
            $lines[] = 'Potongan/Penyesuaian Lain: -Rp '.number_format((float) $disbursement->other_adjustment, 0, ',', '.');
        }
        $lines[] = '*Total Diteruskan (Netto): Rp '.number_format((float) $disbursement->net_amount, 0, ',', '.').'*';
        $lines[] = 'Metode: '.($disbursement->method === 'CASH' ? 'Tunai' : 'Transfer Bank');
        if ($disbursement->notes) {
            $lines[] = 'Catatan: '.$disbursement->notes;
        }

        return 'https://wa.me/'.$phone.'?text='.urlencode(implode("\n", $lines));
    }

    public function index(Request $request): Response
    {
        $this->authorizeFinance();

        $paginator = $this->buildFilteredQuery($request)->paginate(15)->withQueryString();
        $paginator->getCollection()->transform(fn (Shipment $s) => $this->transformShipment($s));

        $summary = [
            'cod_unpaid_amount' => (float) Shipment::where('payment_status', Shipment::PAYMENT_UNPAID)->sum('total_cod'),
            'cod_unpaid_count' => Shipment::where('payment_status', Shipment::PAYMENT_UNPAID)->count(),
            'cod_with_driver_amount' => (float) Shipment::where('payment_status', Shipment::PAYMENT_COLLECTED_BY_DRIVER)->sum('total_cod'),
            'cod_with_driver_count' => Shipment::where('payment_status', Shipment::PAYMENT_COLLECTED_BY_DRIVER)->count(),
            'cod_pending_amount' => (float) Shipment::where('payment_status', Shipment::PAYMENT_PENDING_VERIFICATION)->sum('total_cod'),
            'cod_pending_count' => Shipment::where('payment_status', Shipment::PAYMENT_PENDING_VERIFICATION)->count(),
            'cod_cleared_amount' => (float) Shipment::where('payment_status', Shipment::PAYMENT_PAID)->sum('total_cod'),
            'cod_cleared_count' => Shipment::where('payment_status', Shipment::PAYMENT_PAID)->count(),
            'freight_unpaid_amount' => (float) Shipment::where('freight_status', '!=', Shipment::FREIGHT_PAID)->sum('freight_fee'),
            'freight_unpaid_count' => Shipment::where('freight_status', '!=', Shipment::FREIGHT_PAID)->count(),
            'freight_cleared_amount' => (float) Shipment::where('freight_status', Shipment::FREIGHT_PAID)->sum('freight_fee'),
            'freight_cleared_count' => Shipment::where('freight_status', Shipment::FREIGHT_PAID)->count(),
            'disbursement_pending_amount' => (float) Shipment::where('disbursement_status', Shipment::DISBURSEMENT_UNPAID_TO_SENDER)->sum('goods_value'),
            'disbursement_pending_count' => Shipment::where('disbursement_status', Shipment::DISBURSEMENT_UNPAID_TO_SENDER)->count(),
            'disbursement_done_amount' => (float) Shipment::where('disbursement_status', Shipment::DISBURSEMENT_DISBURSED)->sum('goods_value'),
            'disbursement_done_count' => Shipment::where('disbursement_status', Shipment::DISBURSEMENT_DISBURSED)->count(),
        ];

        $driverCashShipments = Shipment::with(['sender', 'driverCollector'])
            ->where('payment_status', Shipment::PAYMENT_COLLECTED_BY_DRIVER)
            ->orderByDesc('driver_collected_at')
            ->get();

        $driverCollections = $driverCashShipments
            ->groupBy(fn (Shipment $s) => $s->driver_collected_by ?: 0)
            ->map(function ($group, $userId) {
                $collector = $group->first()->driverCollector;

                return [
                    'collector_user_id' => $userId ?: null,
                    'collector_name' => $collector?->name ?? 'Kurir Lapangan',
                    'collector_phone' => $collector?->phone,
                    'total_amount' => (float) $group->sum('total_cod'),
                    'count' => $group->count(),
                    'shipments' => $group->map(fn (Shipment $s) => $this->transformShipment($s))->values(),
                ];
            })
            ->values();

        $pendingTransfers = Shipment::with(['sender', 'driverCollector'])
            ->where(function ($q) {
                $q->where('payment_status', Shipment::PAYMENT_PENDING_VERIFICATION)
                    ->orWhere('freight_status', Shipment::FREIGHT_PENDING_VERIFICATION);
            })
            ->orderByDesc('updated_at')
            ->get()
            ->map(fn (Shipment $s) => $this->transformShipment($s))
            ->values();

        $unpaidFreights = Shipment::with('sender')
            ->where('freight_status', '!=', Shipment::FREIGHT_PAID)
            ->where('freight_fee', '>', 0)
            ->orderByDesc('created_at')
            ->limit(100)
            ->get()
            ->map(fn (Shipment $s) => $this->transformShipment($s))
            ->values();

        $payableShipments = Shipment::with('sender')
            ->where('disbursement_status', Shipment::DISBURSEMENT_UNPAID_TO_SENDER)
            ->where('goods_value', '>', 0)
            ->orderBy('created_at')
            ->get();

        $senderPayables = $payableShipments
            ->groupBy('sender_id')
            ->map(function ($group) {
                $sender = $group->first()->sender;
                $clearedCount = $group->filter(fn (Shipment $s) => $s->payment_status === Shipment::PAYMENT_PAID || $s->payment_status === Shipment::PAYMENT_NOT_APPLICABLE)->count();

                return [
                    'sender_id' => $sender?->id,
                    'business_name' => $sender?->business_name ?? 'Pengirim',
                    'owner_name' => $sender?->owner_name,
                    'phone' => $sender?->phone,
                    'bank_name' => $sender?->bank_name,
                    'bank_account_number' => $sender?->bank_account_number,
                    'bank_account_name' => $sender?->bank_account_name,
                    'total_goods_value' => (float) $group->sum('goods_value'),
                    'total_unpaid_freight' => (float) $group->where('freight_status', '!=', Shipment::FREIGHT_PAID)->sum('freight_fee'),
                    'cleared_count' => $clearedCount,
                    'uncleared_count' => $group->count() - $clearedCount,
                    'shipments' => $group->map(fn (Shipment $s) => $this->transformShipment($s))->values(),
                ];
            })
            ->sortByDesc('total_goods_value')
            ->values();

        $settlements = PaymentSettlement::with(['shipment.sender', 'verifier', 'driver'])
            ->orderByDesc('settled_at')
            ->limit(50)
            ->get()
            ->map(fn (PaymentSettlement $st) => [
                'id' => $st->id,
                'tracking_number' => $st->shipment?->tracking_number,
                'sender_name' => $st->shipment?->sender?->business_name,
                'settlement_scope' => $st->settlement_scope,
                'method' => $st->method,
                'amount' => (float) $st->amount,
                'proof_url' => $st->proof_path ? Storage::url($st->proof_path) : null,
                'notes' => $st->notes,
                'verifier_name' => $st->verifier?->name,
                'settled_at' => $st->settled_at?->format('d/m/Y H:i'),
            ])
            ->values();

        $disbursements = SenderDisbursement::with(['sender', 'disburser', 'items.shipment'])
            ->orderByDesc('disbursed_at')
            ->limit(50)
            ->get()
            ->map(fn (SenderDisbursement $d) => [
                'id' => $d->id,
                'reference_number' => $d->reference_number,
                'sender_id' => $d->sender_id,
                'sender_name' => $d->sender?->business_name ?? 'Pengirim',
                'sender_phone' => $d->sender?->phone,
                'total_goods_value' => (float) $d->total_goods_value,
                'freight_deduction' => (float) $d->freight_deduction,
                'other_adjustment' => (float) $d->other_adjustment,
                'net_amount' => (float) $d->net_amount,
                'method' => $d->method,
                'is_advance' => (bool) $d->is_advance,
                'proof_url' => $d->proof_path ? Storage::url($d->proof_path) : null,
                'notes' => $d->notes,
                'disburser_name' => $d->disburser?->name,
                'disbursed_at' => $d->disbursed_at?->format('d/m/Y H:i'),
                'items_count' => $d->items->count(),
                'tracking_numbers' => $d->items->map(fn ($i) => $i->shipment?->tracking_number)->filter()->values(),
                'wa_url' => $this->buildDisbursementWaUrl($d),
                'print_url' => route('finance.disbursements.print', $d->id),
            ])
            ->values();

        $senders = Sender::orderBy('business_name')
            ->get(['id', 'business_name', 'owner_name', 'phone', 'bank_name', 'bank_account_number', 'bank_account_name']);

        return Inertia::render('Keuangan', [
            'summary' => $summary,
            'shipments' => $paginator,
            'driverCollections' => $driverCollections,
            'pendingTransfers' => $pendingTransfers,
            'unpaidFreights' => $unpaidFreights,
            'senderPayables' => $senderPayables,
            'settlements' => $settlements,
            'disbursements' => $disbursements,
            'senders' => $senders,
            'filters' => [
                'tab' => $request->query('tab', 'summary'),
                'search' => $request->query('search', ''),
                'cod_status' => $request->query('cod_status', 'ALL'),
                'freight_status' => $request->query('freight_status', 'ALL'),
                'disbursement_status' => $request->query('disbursement_status', 'ALL'),
                'sender_id' => $request->query('sender_id', ''),
                'date_from' => $request->query('date_from', ''),
                'date_to' => $request->query('date_to', ''),
            ],
        ]);
    }

    public function verifyCod(Request $request): RedirectResponse
    {
        $this->authorizeFinance();

        $validated = $request->validate([
            'shipment_ids' => 'required|array|min:1',
            'shipment_ids.*' => 'integer|exists:shipments,id',
            'method' => 'required|in:CASH_DRIVER_SETTLEMENT,TRANSFER_BOSS,CASH_OFFICE',
            'notes' => 'nullable|string|max:1000',
            'proof' => 'nullable|image|max:5120',
        ]);

        $proofPath = null;
        if ($request->hasFile('proof')) {
            $proofPath = $request->file('proof')->store('payment_proofs', 'public');
        }

        $verifiedCount = 0;

        DB::transaction(function () use ($validated, $proofPath, &$verifiedCount) {
            $shipments = Shipment::with('driverCollector.driver')
                ->whereIn('id', $validated['shipment_ids'])
                ->get();

            foreach ($shipments as $shipment) {
                if ((float) $shipment->total_cod <= 0 && $shipment->payment_type !== 'COD') {
                    continue;
                }

                $driverMethod = $validated['method'] === 'CASH_DRIVER_SETTLEMENT'
                    ? 'CASH_DRIVER'
                    : $validated['method'];

                $updateData = [
                    'payment_status' => Shipment::PAYMENT_PAID,
                    'payment_method' => $driverMethod,
                    'payment_verified_at' => now(),
                    'payment_verified_by' => auth()->id(),
                ];

                if ($proofPath) {
                    $updateData['payment_proof_path'] = $proofPath;
                }
                if (! empty($validated['notes'])) {
                    $updateData['payment_notes'] = $validated['notes'];
                }

                if ($shipment->freight_payer === Shipment::FREIGHT_PAYER_RECIPIENT && $shipment->freight_status !== Shipment::FREIGHT_PAID) {
                    $updateData['freight_status'] = Shipment::FREIGHT_PAID;
                    $updateData['freight_payment_method'] = 'COD_RECIPIENT';
                    $updateData['freight_paid_at'] = now();
                    $updateData['freight_verified_by'] = auth()->id();
                }

                $shipment->update($updateData);

                PaymentSettlement::create([
                    'expedition_id' => $shipment->expedition_id,
                    'shipment_id' => $shipment->id,
                    'settlement_scope' => 'COD',
                    'method' => $validated['method'],
                    'amount' => (float) $shipment->total_cod,
                    'proof_path' => $proofPath ?: $shipment->payment_proof_path,
                    'notes' => $validated['notes'] ?? null,
                    'driver_id' => $shipment->driverCollector?->driver?->id,
                    'verified_by' => auth()->id(),
                    'settled_at' => now(),
                ]);

                $verifiedCount++;
            }
        });

        try {
            broadcast(new FinanceUpdated('cod_verified', auth()->user()?->expedition_id, "{$verifiedCount} resi COD diverifikasi."));
        } catch (\Throwable $e) {
            Log::warning('Broadcast FinanceUpdated (verifyCod) failed: '.$e->getMessage());
        }

        return back()->with('success', "{$verifiedCount} resi berhasil diverifikasi masuk kas (Clear / Lunas).");
    }

    public function verifyFreight(Request $request): RedirectResponse
    {
        $this->authorizeFinance();

        $validated = $request->validate([
            'shipment_ids' => 'required|array|min:1',
            'shipment_ids.*' => 'integer|exists:shipments,id',
            'method' => 'required|in:CASH_OFFICE,TRANSFER_BOSS',
            'notes' => 'nullable|string|max:1000',
            'proof' => 'nullable|image|max:5120',
        ]);

        $proofPath = null;
        if ($request->hasFile('proof')) {
            $proofPath = $request->file('proof')->store('payment_proofs', 'public');
        }

        $verifiedCount = 0;

        DB::transaction(function () use ($validated, $proofPath, &$verifiedCount) {
            $shipments = Shipment::whereIn('id', $validated['shipment_ids'])->get();

            foreach ($shipments as $shipment) {
                $shipment->update([
                    'freight_status' => Shipment::FREIGHT_PAID,
                    'freight_payment_method' => $validated['method'],
                    'freight_proof_path' => $proofPath ?: $shipment->freight_proof_path,
                    'freight_paid_at' => now(),
                    'freight_verified_by' => auth()->id(),
                    'freight_notes' => $validated['notes'] ?? $shipment->freight_notes,
                ]);

                PaymentSettlement::create([
                    'expedition_id' => $shipment->expedition_id,
                    'shipment_id' => $shipment->id,
                    'settlement_scope' => 'FREIGHT',
                    'method' => $validated['method'],
                    'amount' => (float) $shipment->freight_fee,
                    'proof_path' => $proofPath,
                    'notes' => $validated['notes'] ?? null,
                    'verified_by' => auth()->id(),
                    'settled_at' => now(),
                ]);

                $verifiedCount++;
            }
        });

        try {
            broadcast(new FinanceUpdated('freight_verified', auth()->user()?->expedition_id, "Ongkos kirim {$verifiedCount} resi dilunaskan."));
        } catch (\Throwable $e) {
            Log::warning('Broadcast FinanceUpdated (verifyFreight) failed: '.$e->getMessage());
        }

        return back()->with('success', "Ongkos kirim {$verifiedCount} resi berhasil diverifikasi lunas.");
    }

    public function disburse(Request $request): RedirectResponse
    {
        $this->authorizeFinance();

        $validated = $request->validate([
            'sender_id' => 'required|exists:senders,id',
            'shipment_ids' => 'required|array|min:1',
            'shipment_ids.*' => 'integer|exists:shipments,id',
            'deduct_unpaid_freight' => 'nullable|boolean',
            'other_adjustment' => 'nullable|numeric|min:0',
            'method' => 'required|in:TRANSFER,CASH',
            'notes' => 'nullable|string|max:1000',
            'proof' => 'nullable|image|max:5120',
            'allow_advance' => 'nullable|boolean',
        ]);

        $sender = Sender::findOrFail($validated['sender_id']);
        $shipments = Shipment::whereIn('id', $validated['shipment_ids'])
            ->where('sender_id', $sender->id)
            ->where('disbursement_status', Shipment::DISBURSEMENT_UNPAID_TO_SENDER)
            ->where('goods_value', '>', 0)
            ->get();

        if ($shipments->count() !== count($validated['shipment_ids'])) {
            throw ValidationException::withMessages([
                'shipment_ids' => 'Sebagian resi tidak valid, bukan milik pengirim ini, atau sudah pernah dicairkan.',
            ]);
        }

        $uncleared = $shipments->filter(
            fn (Shipment $s) => $s->payment_status !== Shipment::PAYMENT_PAID && $s->payment_status !== Shipment::PAYMENT_NOT_APPLICABLE
        );

        $isAdvance = $uncleared->isNotEmpty();
        if ($isAdvance && ! $request->boolean('allow_advance')) {
            $codes = $uncleared->pluck('tracking_number')->implode(', ');
            throw ValidationException::withMessages([
                'allow_advance' => "Resi berikut uang COD-nya belum Clear di Keuangan: {$codes}. Centang opsi 'Talangi / Cairkan Duluan' jika tetap ingin mencairkan sekarang.",
            ]);
        }

        $proofPath = null;
        if ($request->hasFile('proof')) {
            $proofPath = $request->file('proof')->store('disbursement_proofs', 'public');
        }

        $deductFreight = $request->boolean('deduct_unpaid_freight');
        $otherAdjustment = (float) ($validated['other_adjustment'] ?? 0);

        $disbursement = DB::transaction(function () use ($sender, $shipments, $deductFreight, $otherAdjustment, $validated, $proofPath, $isAdvance) {
            $totalGoodsValue = (float) $shipments->sum('goods_value');
            $freightDeduction = 0.0;

            foreach ($shipments as $s) {
                if ($deductFreight && $s->freight_status !== Shipment::FREIGHT_PAID) {
                    $freightDeduction += (float) $s->freight_fee;
                }
            }

            $netAmount = max(0, $totalGoodsValue - $freightDeduction - $otherAdjustment);
            $ref = 'DISB-'.now()->format('Ymd').'-'.strtoupper(Str::random(4));

            $disbursement = SenderDisbursement::create([
                'expedition_id' => $sender->expedition_id ?? auth()->user()?->expedition_id,
                'sender_id' => $sender->id,
                'reference_number' => $ref,
                'total_goods_value' => $totalGoodsValue,
                'freight_deduction' => $freightDeduction,
                'other_adjustment' => $otherAdjustment,
                'net_amount' => $netAmount,
                'method' => $validated['method'],
                'proof_path' => $proofPath,
                'notes' => $validated['notes'] ?? null,
                'is_advance' => $isAdvance,
                'disbursed_by' => auth()->id(),
                'disbursed_at' => now(),
            ]);

            foreach ($shipments as $s) {
                $itemFreightDeducted = ($deductFreight && $s->freight_status !== Shipment::FREIGHT_PAID)
                    ? (float) $s->freight_fee
                    : 0.0;

                SenderDisbursementItem::create([
                    'sender_disbursement_id' => $disbursement->id,
                    'shipment_id' => $s->id,
                    'goods_value' => (float) $s->goods_value,
                    'freight_deducted' => $itemFreightDeducted,
                    'net_amount' => max(0, (float) $s->goods_value - $itemFreightDeducted),
                ]);

                $shipmentUpdate = [
                    'disbursement_status' => Shipment::DISBURSEMENT_DISBURSED,
                ];

                if ($itemFreightDeducted > 0) {
                    $shipmentUpdate['freight_status'] = Shipment::FREIGHT_PAID;
                    $shipmentUpdate['freight_payment_method'] = 'DEDUCTED_FROM_COD';
                    $shipmentUpdate['freight_paid_at'] = now();
                    $shipmentUpdate['freight_verified_by'] = auth()->id();
                    $shipmentUpdate['freight_notes'] = "Dipotong dari pencairan {$ref}";

                    PaymentSettlement::create([
                        'expedition_id' => $s->expedition_id,
                        'shipment_id' => $s->id,
                        'settlement_scope' => 'FREIGHT',
                        'method' => 'DEDUCTED_FROM_COD',
                        'amount' => $itemFreightDeducted,
                        'notes' => "Potong ongkir pada pencairan {$ref}",
                        'verified_by' => auth()->id(),
                        'settled_at' => now(),
                    ]);
                }

                $s->update($shipmentUpdate);
            }

            return $disbursement->load(['sender', 'items.shipment']);
        });

        try {
            broadcast(new FinanceUpdated('disbursed', $disbursement->expedition_id, "Pencairan {$disbursement->reference_number} dicatat."));
        } catch (\Throwable $e) {
            Log::warning('Broadcast FinanceUpdated (disburse) failed: '.$e->getMessage());
        }

        return back()->with([
            'success' => "Pencairan {$disbursement->reference_number} ke {$sender->business_name} sebesar Rp ".number_format($disbursement->net_amount, 0, ',', '.').' berhasil dicatat!',
            'wa_link' => $this->buildDisbursementWaUrl($disbursement),
            'print_url' => route('finance.disbursements.print', $disbursement->id),
        ]);
    }

    public function exportCsv(Request $request): StreamedResponse
    {
        $this->authorizeFinance();

        $shipments = $this->buildFilteredQuery($request)->get();
        $filename = 'laporan-keuangan-'.now()->format('Ymd-His').'.csv';

        return response()->streamDownload(function () use ($shipments) {
            $handle = fopen('php://output', 'w');
            // UTF-8 BOM agar Excel langsung membaca karakter dengan rapi
            fwrite($handle, "\xEF\xBB\xBF");

            fputcsv($handle, [
                'No Resi',
                'Tanggal',
                'Pengirim',
                'Penerima',
                'Status Barang',
                'Tipe Bayar',
                'Penanggung Ongkir',
                'Tagihan Pengirim (Rp)',
                'Total Tagih COD (Rp)',
                'Status Uang Masuk COD',
                'Metode Bayar COD',
                'Ongkos Kirim (Rp)',
                'Status Ongkir',
                'Status Teruskan ke Pengirim',
                'Ref Pencairan',
            ]);

            foreach ($shipments as $shipment) {
                $row = $this->transformShipment($shipment);
                fputcsv($handle, [
                    $row['tracking_number'],
                    $row['created_at'],
                    $row['sender']['business_name'] ?? '-',
                    $row['recipient_name'],
                    $row['current_status'],
                    $row['payment_type'],
                    $row['freight_payer'],
                    $row['goods_value'],
                    $row['total_cod'],
                    $row['payment_status'],
                    $row['payment_method'] ?? '-',
                    $row['freight_fee'],
                    $row['freight_status'],
                    $row['disbursement_status'],
                    $row['disbursement_reference'] ?? '-',
                ]);
            }

            fclose($handle);
        }, $filename, [
            'Content-Type' => 'text/csv; charset=UTF-8',
        ]);
    }

    public function printDisbursement(SenderDisbursement $disbursement)
    {
        $this->authorizeFinance();

        $disbursement->load(['sender', 'disburser', 'items.shipment']);
        $companyName = auth()->user()?->expedition?->name
            ?? Setting::where('key', 'company_name')->value('value')
            ?? 'CENTRA CARGO';

        return view('print-disbursement', compact('disbursement', 'companyName'));
    }
}
