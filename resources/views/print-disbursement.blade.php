<!DOCTYPE html>
<html lang="id">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Bukti Pencairan Tagihan - {{ $disbursement->reference_number }}</title>
    <style>
        body { font-family: Arial, Helvetica, sans-serif; color: #111827; margin: 0; padding: 24px; background: #f3f4f6; }
        .sheet { max-width: 820px; margin: 0 auto; background: #fff; padding: 28px; border: 1px solid #e5e7eb; border-radius: 10px; }
        .header { display: flex; justify-content: space-between; align-items: flex-start; border-bottom: 2px solid #111827; padding-bottom: 14px; margin-bottom: 18px; }
        .company { font-size: 20px; font-weight: 800; text-transform: uppercase; }
        .doc-title { text-align: right; }
        .doc-title h1 { margin: 0; font-size: 16px; text-transform: uppercase; }
        .doc-title p { margin: 4px 0 0; font-size: 12px; color: #4b5563; font-family: monospace; }
        .grid { display: grid; grid-template-columns: 1fr 1fr; gap: 16px; margin-bottom: 20px; font-size: 13px; }
        .box { border: 1px solid #e5e7eb; padding: 12px; border-radius: 6px; background: #f9fafb; }
        .box-title { font-size: 11px; text-transform: uppercase; color: #6b7280; font-weight: 700; margin-bottom: 6px; }
        table { width: 100%; border-collapse: collapse; font-size: 12px; margin-bottom: 18px; }
        th, td { border: 1px solid #d1d5db; padding: 8px 10px; text-align: left; }
        th { background: #f3f4f6; font-weight: 700; text-transform: uppercase; font-size: 11px; }
        .text-right { text-align: right; }
        .summary { width: 340px; margin-left: auto; font-size: 13px; }
        .summary-row { display: flex; justify-content: space-between; padding: 5px 0; }
        .summary-total { border-top: 2px solid #111827; margin-top: 6px; padding-top: 8px; font-weight: 800; font-size: 15px; }
        .signatures { display: grid; grid-template-columns: 1fr 1fr; gap: 40px; margin-top: 40px; text-align: center; font-size: 12px; }
        .sig-line { margin-top: 56px; border-top: 1px solid #374151; padding-top: 6px; font-weight: 700; }
        .actions { max-width: 820px; margin: 0 auto 14px; display: flex; justify-content: flex-end; gap: 8px; }
        .btn { padding: 8px 14px; border-radius: 6px; border: 1px solid #d1d5db; background: #fff; font-weight: 700; cursor: pointer; font-size: 13px; }
        .btn-primary { background: #111827; color: #fff; border-color: #111827; }
        @media print {
            body { background: #fff; padding: 0; }
            .actions { display: none; }
            .sheet { border: none; padding: 0; }
        }
    </style>
</head>
<body>
    <div class="actions">
        <button class="btn" onclick="window.close()">Tutup</button>
        <button class="btn btn-primary" onclick="window.print()">Cetak Bukti</button>
    </div>

    <div class="sheet">
        <div class="header">
            <div>
                <div class="company">{{ $companyName }}</div>
                <div style="font-size: 12px; color: #4b5563; margin-top: 4px;">Bukti Penerusan / Pencairan Dana Tagihan Pengirim</div>
            </div>
            <div class="doc-title">
                <h1>Slip Pencairan</h1>
                <p>{{ $disbursement->reference_number }}</p>
            </div>
        </div>

        <div class="grid">
            <div class="box">
                <div class="box-title">Diteruskan Kepada (Pengirim)</div>
                <div style="font-weight: 700; font-size: 14px;">{{ $disbursement->sender?->business_name ?? '-' }}</div>
                <div>{{ $disbursement->sender?->owner_name ?? '' }} {{ $disbursement->sender?->phone ? '· '.$disbursement->sender->phone : '' }}</div>
                @if($disbursement->sender?->bank_account_number)
                    <div style="margin-top: 4px; color: #374151;">
                        Rekening: {{ $disbursement->sender->bank_name }} - {{ $disbursement->sender->bank_account_number }} (a.n. {{ $disbursement->sender->bank_account_name }})
                    </div>
                @endif
            </div>
            <div class="box">
                <div class="box-title">Detail Transaksi</div>
                <div><strong>Tanggal:</strong> {{ $disbursement->disbursed_at?->format('d/m/Y H:i') }}</div>
                <div><strong>Metode:</strong> {{ $disbursement->method === 'CASH' ? 'Tunai' : 'Transfer Bank' }}</div>
                <div><strong>Petugas Keuangan:</strong> {{ $disbursement->disburser?->name ?? '-' }}</div>
                @if($disbursement->is_advance)
                    <div style="color: #b45309; font-weight: 700; margin-top: 4px;">Catatan: Pencairan Talangan (Sebagian COD belum clear)</div>
                @endif
            </div>
        </div>

        <table>
            <thead>
                <tr>
                    <th>No</th>
                    <th>No. Resi</th>
                    <th>Penerima</th>
                    <th class="text-right">Tagihan Barang</th>
                    <th class="text-right">Potong Ongkir</th>
                    <th class="text-right">Netto Resi</th>
                </tr>
            </thead>
            <tbody>
                @foreach($disbursement->items as $idx => $item)
                <tr>
                    <td>{{ $idx + 1 }}</td>
                    <td style="font-family: monospace; font-weight: 700;">{{ $item->shipment?->tracking_number ?? '-' }}</td>
                    <td>{{ $item->shipment?->recipient_name ?? '-' }}</td>
                    <td class="text-right">Rp {{ number_format($item->goods_value, 0, ',', '.') }}</td>
                    <td class="text-right">Rp {{ number_format($item->freight_deducted, 0, ',', '.') }}</td>
                    <td class="text-right" style="font-weight: 700;">Rp {{ number_format($item->net_amount, 0, ',', '.') }}</td>
                </tr>
                @endforeach
            </tbody>
        </table>

        <div class="summary">
            <div class="summary-row">
                <span>Total Tagihan Pengirim ({{ $disbursement->items->count() }} Resi)</span>
                <span>Rp {{ number_format($disbursement->total_goods_value, 0, ',', '.') }}</span>
            </div>
            @if($disbursement->freight_deduction > 0)
            <div class="summary-row">
                <span>Potong Ongkos Kirim</span>
                <span>- Rp {{ number_format($disbursement->freight_deduction, 0, ',', '.') }}</span>
            </div>
            @endif
            @if($disbursement->other_adjustment > 0)
            <div class="summary-row">
                <span>Potongan / Penyesuaian Lain</span>
                <span>- Rp {{ number_format($disbursement->other_adjustment, 0, ',', '.') }}</span>
            </div>
            @endif
            <div class="summary-row summary-total">
                <span>Total Diteruskan (Netto)</span>
                <span>Rp {{ number_format($disbursement->net_amount, 0, ',', '.') }}</span>
            </div>
        </div>

        @if($disbursement->notes)
            <div style="margin-top: 16px; font-size: 12px; color: #374151;">
                <strong>Catatan:</strong> {{ $disbursement->notes }}
            </div>
        @endif

        <div class="signatures">
            <div>
                <div>Diserahkan Oleh (Keuangan),</div>
                <div class="sig-line">{{ $disbursement->disburser?->name ?? 'Bagian Keuangan' }}</div>
            </div>
            <div>
                <div>Diterima Oleh (Pengirim),</div>
                <div class="sig-line">{{ $disbursement->sender?->owner_name ?? $disbursement->sender?->business_name ?? 'Pengirim' }}</div>
            </div>
        </div>
    </div>
</body>
</html>
