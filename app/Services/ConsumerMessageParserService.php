<?php

namespace App\Services;

use App\Http\Controllers\WilayahController;
use App\Models\Sender;
use App\Models\Unit;
use App\Models\User;
use Illuminate\Support\Facades\DB;

class ConsumerMessageParserService
{
    /**
     * @var array<string, string>
     */
    private array $regionAliases = [
        'jaksel' => 'jakarta selatan',
        'jakbar' => 'jakarta barat',
        'jaktim' => 'jakarta timur',
        'jakut' => 'jakarta utara',
        'jakpus' => 'jakarta pusat',
        'tangsel' => 'tangerang selatan',
        'jateng' => 'jawa tengah',
        'jabar' => 'jawa barat',
        'jatim' => 'jawa timur',
        'diy' => 'yogyakarta',
        'jogja' => 'yogyakarta',
        'yogya' => 'yogyakarta',
        'sby' => 'surabaya',
        'bdg' => 'bandung',
        'smg' => 'semarang',
        'mks' => 'makassar',
        'mdn' => 'medan',
        'bjm' => 'banjarmasin',
        'bpp' => 'balikpapan',
        'dps' => 'denpasar',
        'plg' => 'palembang',
        'solo' => 'surakarta',
    ];

    /**
     * @var array<string, string>
     */
    private array $unitSynonyms = [
        'pcs' => 'Pcs',
        'pc' => 'Pcs',
        'buah' => 'Pcs',
        'bh' => 'Pcs',
        'biji' => 'Pcs',
        'unit' => 'Unit',
        'set' => 'Set',
        'ikat' => 'Ikat',
        'dus' => 'Dus',
        'kardus' => 'Dus',
        'box' => 'Box',
        'karung' => 'Karung',
        'krg' => 'Karung',
        'paket' => 'Paket',
        'pkt' => 'Paket',
        'lembar' => 'Lembar',
        'lbr' => 'Lembar',
        'batang' => 'Batang',
        'btg' => 'Batang',
        'pasang' => 'Pasang',
        'psg' => 'Pasang',
    ];

    /**
     * Mem-parsing pesan WhatsApp / chat konsumen menjadi data resi terstruktur.
     *
     * @return array<string, mixed>
     */
    public function parse(string $rawMessage, ?User $actor = null): array
    {
        $normalizedText = $this->normalizeRawMessage($rawMessage);
        $lines = array_values(array_filter(
            array_map('trim', explode("\n", $normalizedText)),
            fn (string $line): bool => $line !== ''
        ));

        $warnings = [];
        $extracted = $this->extractSections($lines, $normalizedText);

        $sender = $this->resolveSender(
            $extracted['sender_text'],
            $extracted['sender_phone'],
            $normalizedText,
            $actor
        );

        $wilayah = $this->resolveWilayah(
            $extracted['address_lines'],
            $extracted['region_hints'],
            $normalizedText
        );

        $cleanAddress = $this->buildCleanStreetAddress(
            $extracted['address_lines'],
            $wilayah
        );

        $items = $this->parseItems($extracted['item_lines'], $actor);

        if (empty($sender['id'])) {
            $warnings[] = 'Pengirim belum cocok otomatis dengan database — silakan pilih atau tambah pengirim.';
        }

        if ($extracted['recipient_name'] === null || $extracted['recipient_name'] === '') {
            $warnings[] = 'Nama penerima belum terdeteksi — mohon lengkapi manual.';
        }

        if ($extracted['recipient_phone'] === null || $extracted['recipient_phone'] === '') {
            $warnings[] = 'Nomor HP/WA penerima belum terdeteksi.';
        }

        if ($wilayah['confidence'] === 'none') {
            $warnings[] = 'Wilayah tujuan belum terdeteksi otomatis — silakan pilih Provinsi/Kota/Kecamatan.';
        } elseif ($wilayah['confidence'] === 'partial') {
            $warnings[] = 'Kecamatan belum terdeteksi lengkap — silakan lengkapi kecamatan tujuan.';
        }

        if (empty($items)) {
            $warnings[] = 'Daftar barang belum terdeteksi — silakan isi detail barang di Langkah 3.';
        }

        if ($extracted['freight_fee'] === null) {
            $warnings[] = 'Nominal ongkos kirim belum tercantum di pesan.';
        }

        return [
            'sender' => $sender,
            'metode_pickup' => $extracted['metode_pickup'],
            'recipient' => [
                'name' => $extracted['recipient_name'],
                'phone' => $extracted['recipient_phone'],
                'address' => $cleanAddress,
            ],
            'wilayah' => $wilayah,
            'items' => $items,
            'finance' => [
                'payment_type' => $extracted['payment_type'],
                'goods_value' => $extracted['goods_value'],
                'freight_fee' => $extracted['freight_fee'],
            ],
            'warnings' => $warnings,
        ];
    }

    /**
     * Memetakan data mentah penerima & wilayah (mis. hasil ekstraksi AI) ke ID wilayah resmi di database.
     *
     * @param  array<string, mixed>  $extracted
     * @return array<string, mixed>
     */
    public function resolveRecipientData(array $extracted): array
    {
        $rawName = trim((string) ($extracted['recipient_name'] ?? ''));
        $rawPhone = trim((string) ($extracted['recipient_phone'] ?? ''));
        $streetAddress = trim((string) ($extracted['street_address'] ?? ''));

        $regionHints = [
            'province' => trim((string) ($extracted['province'] ?? '')) ?: null,
            'city' => trim((string) ($extracted['city'] ?? '')) ?: null,
            'district' => trim((string) ($extracted['district'] ?? '')) ?: null,
            'village' => trim((string) ($extracted['village'] ?? '')) ?: null,
        ];

        $addressLines = $streetAddress !== '' ? [$streetAddress] : [];
        $contextParts = array_values(array_filter([
            $streetAddress,
            $regionHints['village'],
            $regionHints['district'],
            $regionHints['city'],
            $regionHints['province'],
        ], fn (?string $val): bool => $val !== null && $val !== ''));

        $wilayah = $this->resolveWilayah($addressLines, $regionHints, implode(', ', $contextParts));

        $cleanStreet = $streetAddress !== ''
            ? $this->buildCleanStreetAddress([$streetAddress], $wilayah)
            : '';

        $normalizedPhone = $rawPhone !== '' ? $this->normalizePhone($rawPhone) : '';
        $formattedName = $rawName !== '' ? $this->formatPersonName($rawName) : '';

        $warnings = [];
        if ($formattedName === '') {
            $warnings[] = 'Nama penerima tidak ditemukan di pesan.';
        }
        if ($normalizedPhone === '') {
            $warnings[] = 'Nomor HP/WA penerima tidak ditemukan di pesan.';
        }
        if ($wilayah['confidence'] === 'none') {
            $warnings[] = 'Wilayah tujuan belum cocok dengan database — silakan pilih manual.';
        } elseif ($wilayah['confidence'] === 'partial') {
            $warnings[] = 'Kecamatan belum terdeteksi — silakan pilih Kecamatan tujuan.';
        }

        return [
            'recipient' => [
                'name' => $formattedName,
                'phone' => $normalizedPhone,
                'address' => $cleanStreet,
            ],
            'wilayah' => $wilayah,
            'warnings' => $warnings,
        ];
    }

    protected function normalizeRawMessage(string $raw): string
    {
        $text = str_replace(["\r\n", "\r"], "\n", $raw);
        $text = preg_replace('/[\x{200B}-\x{200D}\x{FEFF}]/u', '', $text) ?? $text;
        // Hapus markdown WA (*bold*, _italic_, ~strike~, `code`) di sekitar teks
        $text = preg_replace('/[*_`~]/', '', $text) ?? $text;
        // Hapus emoji umum agar label & nama bersih
        $text = preg_replace('/[\x{1F300}-\x{1FAFF}\x{2600}-\x{27BF}]/u', ' ', $text) ?? $text;
        $text = preg_replace('/[ \t]+/', ' ', $text) ?? $text;

        return trim($text);
    }

    /**
     * @param  array<int, string>  $lines
     * @return array<string, mixed>
     */
    protected function extractSections(array $lines, string $fullText): array
    {
        $senderText = null;
        $senderPhone = null;
        $metodePickup = null;
        $recipientName = null;
        $recipientPhone = null;
        $addressLines = [];
        $regionHints = [
            'province' => null,
            'city' => null,
            'district' => null,
            'village' => null,
        ];
        $itemLines = [];
        $paymentType = null;
        $goodsValue = null;
        $freightFee = null;

        $currentSection = null;
        $unclassifiedLines = [];

        foreach ($lines as $line) {
            // Cek apakah baris berbentuk "Label: Value"
            if (preg_match('/^([a-zA-Z0-9\s\.\/\-]{2,32}?)\s*[:=]\s*(.*)$/u', $line, $m)) {
                $rawLabel = strtolower(trim($m[1]));
                $value = trim($m[2]);

                if ($this->matchesAnyLabel($rawLabel, ['pengirim', 'dari', 'toko', 'mebel', 'pengrajin', 'asal', 'nama toko'])) {
                    $currentSection = 'sender';
                    if ($value !== '') {
                        [$cleanSender, $foundPhone] = $this->splitNameAndPhone($value);
                        $senderText = $cleanSender ?: $value;
                        if ($foundPhone) {
                            $senderPhone = $foundPhone;
                        }
                    }

                    continue;
                }

                if ($this->matchesAnyLabel($rawLabel, ['metode', 'penyerahan', 'pengambilan', 'pickup', 'pick up', 'layanan jemput'])) {
                    $currentSection = null;
                    $detectedMethod = $this->detectPickupMethod($value);
                    if ($detectedMethod) {
                        $metodePickup = $detectedMethod;
                    }

                    continue;
                }

                if ($this->matchesAnyLabel($rawLabel, ['penerima', 'nama penerima', 'nama', 'kepada', 'kirim ke', 'yth', 'konsumen', 'pembeli'])) {
                    $currentSection = 'recipient';
                    if ($value !== '') {
                        [$cleanName, $foundPhone] = $this->splitNameAndPhone($value);
                        if ($cleanName !== '') {
                            $recipientName = $this->formatPersonName($cleanName);
                        }
                        if ($foundPhone && ! $recipientPhone) {
                            $recipientPhone = $foundPhone;
                        }
                    }

                    continue;
                }

                if ($this->matchesAnyLabel($rawLabel, ['no hp', 'no. hp', 'hp', 'no wa', 'no. wa', 'wa', 'telp', 'telepon', 'no telp', 'no. telp', 'nomor hp', 'kontak'])) {
                    $phone = $this->extractPhoneFromText($value);
                    if ($currentSection === 'sender' && ! $senderPhone) {
                        $senderPhone = $phone;
                    } elseif ($phone) {
                        $recipientPhone = $phone;
                    }

                    continue;
                }

                if ($this->matchesAnyLabel($rawLabel, ['alamat', 'almt', 'alamat lengkap', 'alamat tujuan', 'lokasi', 'tujuan'])) {
                    $currentSection = 'address';
                    if ($value !== '') {
                        $addressLines[] = $value;
                    }

                    continue;
                }

                if ($this->matchesAnyLabel($rawLabel, ['provinsi', 'prov'])) {
                    $regionHints['province'] = $value;
                    $addressLines[] = $value;

                    continue;
                }

                if ($this->matchesAnyLabel($rawLabel, ['kota', 'kab', 'kabupaten', 'kota/kab', 'kab/kota'])) {
                    $regionHints['city'] = $value;
                    $addressLines[] = $value;

                    continue;
                }

                if ($this->matchesAnyLabel($rawLabel, ['kecamatan', 'kec'])) {
                    $regionHints['district'] = $value;
                    $addressLines[] = $value;

                    continue;
                }

                if ($this->matchesAnyLabel($rawLabel, ['kelurahan', 'kel', 'desa', 'ds'])) {
                    $regionHints['village'] = $value;
                    $addressLines[] = $value;

                    continue;
                }

                if ($this->matchesAnyLabel($rawLabel, ['barang', 'detail barang', 'daftar barang', 'isi', 'isi paket', 'pesanan', 'order', 'item', 'muatan'])) {
                    $currentSection = 'items';
                    if ($value !== '') {
                        foreach ($this->splitInlineItems($value) as $part) {
                            $itemLines[] = $part;
                        }
                    }

                    continue;
                }

                if ($this->matchesAnyLabel($rawLabel, ['pembayaran', 'tipe pembayaran', 'metode bayar', 'metode pembayaran', 'bayar', 'status bayar'])) {
                    $currentSection = 'finance';
                    $detectedPayment = $this->detectPaymentType($value);
                    if ($detectedPayment) {
                        $paymentType = $detectedPayment;
                    }
                    $nom = $this->extractFirstNominal($value);
                    if ($nom !== null && $paymentType === 'COD' && $goodsValue === null) {
                        $goodsValue = $nom;
                    }

                    continue;
                }

                if ($this->matchesAnyLabel($rawLabel, ['tagihan', 'harga', 'harga barang', 'nilai barang', 'cod', 'nominal cod', 'total tagihan'])) {
                    $currentSection = 'finance';
                    if ($rawLabel === 'cod') {
                        $paymentType = 'COD';
                    }
                    $nom = $this->extractFirstNominal($value);
                    if ($nom !== null) {
                        $goodsValue = $nom;
                    }
                    if (preg_match('/\b(ongkir|ongkos\s*kirim|biaya\s*kirim)\b/i', $value)) {
                        $feeFromLine = $this->extractKeywordNominal($value, 'ongkir|ongkos\s*kirim|biaya\s*kirim');
                        if ($feeFromLine !== null) {
                            $freightFee = $feeFromLine;
                        }
                    }

                    continue;
                }

                if ($this->matchesAnyLabel($rawLabel, ['ongkir', 'ongkos kirim', 'biaya kirim', 'tarif', 'biaya'])) {
                    $currentSection = 'finance';
                    $nom = $this->extractFirstNominal($value);
                    if ($nom !== null) {
                        $freightFee = $nom;
                    }

                    continue;
                }
            }

            // Cek section continuation atau baris bebas
            if ($currentSection === 'items') {
                // Jika ternyata baris ini berisi info keuangan atau pembayaran, jangan anggap sebagai barang
                if ($this->looksLikeFinanceLine($line)) {
                    $currentSection = 'finance';
                    $this->parseFinanceLine($line, $paymentType, $goodsValue, $freightFee);

                    continue;
                }
                foreach ($this->splitInlineItems($line) as $part) {
                    $itemLines[] = $part;
                }

                continue;
            }

            if ($currentSection === 'address') {
                if ($this->looksLikeItemLine($line)) {
                    $currentSection = 'items';
                    $itemLines[] = $line;

                    continue;
                }
                if ($this->looksLikeFinanceLine($line)) {
                    $currentSection = 'finance';
                    $this->parseFinanceLine($line, $paymentType, $goodsValue, $freightFee);

                    continue;
                }
                if (! $recipientPhone && ($onlyPhone = $this->extractStandalonePhone($line))) {
                    $recipientPhone = $onlyPhone;

                    continue;
                }
                $addressLines[] = $line;

                continue;
            }

            if ($currentSection === 'recipient') {
                if (! $recipientPhone && ($onlyPhone = $this->extractStandalonePhone($line))) {
                    $recipientPhone = $onlyPhone;

                    continue;
                }
                if (! $recipientName && ! $this->looksLikeAddressLine($line) && ! $this->looksLikeItemLine($line) && ! $this->looksLikeFinanceLine($line)) {
                    [$cleanName, $foundPhone] = $this->splitNameAndPhone($line);
                    if ($cleanName !== '') {
                        $recipientName = $this->formatPersonName($cleanName);
                    }
                    if ($foundPhone) {
                        $recipientPhone = $foundPhone;
                    }

                    continue;
                }
                if ($this->looksLikeItemLine($line)) {
                    $currentSection = 'items';
                    $itemLines[] = $line;

                    continue;
                }
                if ($this->looksLikeFinanceLine($line)) {
                    $currentSection = 'finance';
                    $this->parseFinanceLine($line, $paymentType, $goodsValue, $freightFee);

                    continue;
                }
                $currentSection = 'address';
                $addressLines[] = $line;

                continue;
            }

            if ($currentSection === 'sender') {
                if (! $senderPhone && ($onlyPhone = $this->extractStandalonePhone($line))) {
                    $senderPhone = $onlyPhone;

                    continue;
                }
                if ($this->looksLikeItemLine($line)) {
                    $currentSection = 'items';
                    $itemLines[] = $line;

                    continue;
                }
                if ($this->looksLikeFinanceLine($line)) {
                    $currentSection = 'finance';
                    $this->parseFinanceLine($line, $paymentType, $goodsValue, $freightFee);

                    continue;
                }
            }

            $unclassifiedLines[] = $line;
        }

        // Proses baris-baris yang belum terklasifikasi (format pesan bebas tanpa label)
        foreach ($unclassifiedLines as $line) {
            if (! $metodePickup && ($method = $this->detectPickupMethod($line))) {
                $metodePickup = $method;
            }

            if ($this->looksLikeFinanceLine($line)) {
                $this->parseFinanceLine($line, $paymentType, $goodsValue, $freightFee);

                continue;
            }

            if ($this->looksLikeItemLine($line)) {
                foreach ($this->splitInlineItems($line) as $part) {
                    $itemLines[] = $part;
                }

                continue;
            }

            if (! $recipientPhone && ($onlyPhone = $this->extractStandalonePhone($line))) {
                $recipientPhone = $onlyPhone;

                continue;
            }

            if ($this->looksLikeAddressLine($line)) {
                $addressLines[] = $line;

                continue;
            }

            // Jika belum ada nama penerima dan baris tampak seperti nama orang
            if (! $recipientName && ! preg_match('/^(kirim ke|untuk|order|pesanan)\s*$/i', $line)) {
                [$cleanName, $foundPhone] = $this->splitNameAndPhone($line);
                if ($foundPhone && ! $recipientPhone) {
                    $recipientPhone = $foundPhone;
                }
                if ($cleanName !== '' && mb_strlen($cleanName) <= 60) {
                    $recipientName = $this->formatPersonName($cleanName);

                    continue;
                }
            }

            $addressLines[] = $line;
        }

        // Deteksi metode pickup dari seluruh teks jika belum ditemukan
        if (! $metodePickup) {
            $metodePickup = $this->detectPickupMethod($fullText);
        }

        // Deteksi payment type dari seluruh teks jika belum ditemukan
        if (! $paymentType) {
            $paymentType = $this->detectPaymentType($fullText);
        }

        // Jika masih ada nomor HP penerima belum ketemu, cek apakah ada nomor HP di dalam addressLines
        if (! $recipientPhone) {
            foreach ($addressLines as $idx => $addrLine) {
                if ($phone = $this->extractPhoneFromText($addrLine)) {
                    $recipientPhone = $phone;
                    $addressLines[$idx] = trim(preg_replace('/(?:\+?62|0)[\s\-]*8[0-9\s\-\.]{7,14}/', '', $addrLine) ?? $addrLine);
                    break;
                }
            }
            $addressLines = array_values(array_filter($addressLines, fn (string $l): bool => $l !== ''));
        }

        // Ekstrak hint kecamatan/kelurahan/kab dari addressLines
        $joinedAddress = implode(', ', $addressLines);
        if (! $regionHints['village'] && preg_match('/\b(?:kel(?:urahan)?|desa|ds)\.?\s*([a-zA-Z0-9\s\-]{3,35}?)(?=,|\bkec\b|\bkab\b|\bkota\b|\bprov|$)/i', $joinedAddress, $m)) {
            $regionHints['village'] = trim($m[1]);
        }
        if (! $regionHints['district'] && preg_match('/\b(?:kec(?:amatan)?)\.?\s*([a-zA-Z0-9\s\-]{3,35}?)(?=,|\bkab\b|\bkota\b|\bprov|$)/i', $joinedAddress, $m)) {
            $regionHints['district'] = trim($m[1]);
        }
        if (! $regionHints['city'] && preg_match('/\b((?:kab(?:upaten)?|kota)\.?\s+[a-zA-Z\s\-]{3,35}?)(?=,|\bprov|$)/i', $joinedAddress, $m)) {
            $regionHints['city'] = trim($m[1]);
        }

        return [
            'sender_text' => $senderText,
            'sender_phone' => $senderPhone,
            'metode_pickup' => $metodePickup,
            'recipient_name' => $recipientName,
            'recipient_phone' => $recipientPhone,
            'address_lines' => $addressLines,
            'region_hints' => $regionHints,
            'item_lines' => $itemLines,
            'payment_type' => $paymentType,
            'goods_value' => $goodsValue,
            'freight_fee' => $freightFee,
        ];
    }

    /**
     * @param  array<int, string>  $candidates
     */
    protected function matchesAnyLabel(string $label, array $candidates): bool
    {
        $clean = trim(preg_replace('/\s+/', ' ', $label) ?? $label);

        return in_array($clean, $candidates, true);
    }

    protected function detectPickupMethod(string $text): ?string
    {
        $lower = strtolower($text);
        if (preg_match('/\b(drop\s*off|dropoff|diantar\s*pengirim|antar\s*sendiri|antar\s*(?:ke\s*)?gudang)\b/i', $lower)) {
            return 'DROP_OFF';
        }
        if (preg_match('/\b(pick\s*up|pickup|dijemput|minta\s*jemput|jemput\s*armada)\b/i', $lower)) {
            return 'PICKUP';
        }

        return null;
    }

    protected function detectPaymentType(string $text): ?string
    {
        if (preg_match('/\b(non[\s\-]*cod|lunas|prepaid|sudah\s*bayar|sudah\s*lunas|transfer)\b/i', $text)) {
            return 'PREPAID';
        }
        if (preg_match('/\b(cod|bayar\s*di\s*tempat|bayar\s*ditempat|tagih\s*supir)\b/i', $text)) {
            return 'COD';
        }

        return null;
    }

    protected function looksLikeFinanceLine(string $line): bool
    {
        return (bool) preg_match('/\b(cod|lunas|prepaid|non[\s\-]*cod|ongkir|ongkos\s*kirim|biaya\s*kirim|tagihan|harga\s*barang|total\s*cod)\b/i', $line);
    }

    protected function parseFinanceLine(string $line, ?string &$paymentType, ?int &$goodsValue, ?int &$freightFee): void
    {
        $detected = $this->detectPaymentType($line);
        if ($detected) {
            $paymentType = $detected;
        }

        $ongkir = $this->extractKeywordNominal($line, 'ongkir|ongkos\s*kirim|biaya\s*kirim|tarif');
        if ($ongkir !== null) {
            $freightFee = $ongkir;
        }

        $codNom = $this->extractKeywordNominal($line, 'tagihan|harga\s*barang|nilai\s*barang|cod');
        if ($codNom !== null) {
            $goodsValue = $codNom;
        }

        if ($paymentType === 'PREPAID') {
            $goodsValue = 0;
        }
    }

    protected function extractKeywordNominal(string $text, string $keywordRegex): ?int
    {
        if (preg_match('/\b(?:'.$keywordRegex.')\b[\s:=\-]*(?:rp\.?\s*)?([0-9]+(?:[.,][0-9]+)*(?:\s*(?:jt|juta|rb|ribu|k))?)/i', $text, $m)) {
            return $this->parseNominal($m[1]);
        }

        return null;
    }

    protected function extractFirstNominal(string $text): ?int
    {
        if (preg_match('/(?:rp\.?\s*)?([0-9]+(?:[.,][0-9]+)*(?:\s*(?:jt|juta|rb|ribu|k))?)/i', $text, $m)) {
            return $this->parseNominal($m[1]);
        }

        return null;
    }

    public function parseNominal(string $raw): ?int
    {
        $clean = strtolower(trim($raw));
        if ($clean === '') {
            return null;
        }

        $multiplier = 1;
        if (preg_match('/(jt|juta)$/', $clean)) {
            $multiplier = 1000000;
            $clean = trim((string) preg_replace('/(jt|juta)$/', '', $clean));
        } elseif (preg_match('/(rb|ribu|k)$/', $clean)) {
            $multiplier = 1000;
            $clean = trim((string) preg_replace('/(rb|ribu|k)$/', '', $clean));
        }

        if ($multiplier > 1) {
            // Contoh: "2,5jt" atau "2.5jt" atau "500rb"
            if (preg_match('/^[0-9]{1,3}[.,][0-9]{1,2}$/', $clean)) {
                $num = (float) str_replace(',', '.', $clean);

                return (int) round($num * $multiplier);
            }
            $digits = preg_replace('/[^0-9]/', '', $clean);

            return $digits !== '' ? ((int) $digits * $multiplier) : null;
        }

        $digits = preg_replace('/[^0-9]/', '', $clean);

        return $digits !== '' ? (int) $digits : null;
    }

    /**
     * @return array{0: string, 1: ?string}
     */
    protected function splitNameAndPhone(string $value): array
    {
        $phone = $this->extractPhoneFromText($value);
        $name = $value;
        if ($phone !== null) {
            $name = preg_replace('/(?:\+?62|0)[\s\-]*8[0-9\s\-\.]{7,14}/', '', $name) ?? $name;
        }
        $name = trim($name, " \t\n\r\0\x0B()/-,|");

        return [$name, $phone];
    }

    protected function extractStandalonePhone(string $line): ?string
    {
        $stripped = preg_replace('/[\s\-\.\(\)]/', '', $line) ?? $line;
        if (preg_match('/^(?:\+?62|0)8[0-9]{7,13}$/', $stripped)) {
            return $this->normalizePhone($stripped);
        }

        return null;
    }

    protected function extractPhoneFromText(string $text): ?string
    {
        if (preg_match('/((?:\+?62|62|0)[\s\-]*8[0-9\s\-\.]{7,14})/', $text, $m)) {
            return $this->normalizePhone($m[1]);
        }

        return null;
    }

    protected function normalizePhone(string $raw): string
    {
        $digits = preg_replace('/\D/', '', $raw) ?? '';
        if (str_starts_with($digits, '62')) {
            return '0'.substr($digits, 2);
        }

        return $digits;
    }

    protected function formatPersonName(string $name): string
    {
        $clean = trim(preg_replace('/\s+/', ' ', $name) ?? $name);

        return mb_convert_case($clean, MB_CASE_TITLE, 'UTF-8');
    }

    protected function looksLikeAddressLine(string $line): bool
    {
        return (bool) preg_match('/\b(jl\.?|jalan|perum|perumahan|komp\.?|komplek|kp\.?|kampung|desa|ds\.?|kel\.?|kelurahan|kec\.?|kecamatan|kab\.?|kabupaten|kota|prov\.?|provinsi|dusun|dsn\.?|rt\.?\s*\d|rw\.?\s*\d|blok|gang|gg\.?|ruko|no\.?\s*\d)\b/i', $line);
    }

    protected function looksLikeItemLine(string $line): bool
    {
        if (preg_match('/^(?:[-*•]|(?:\d+[\.\)]))\s+/', $line) && ! $this->looksLikeAddressLine($line)) {
            return true;
        }
        if (preg_match('/\b(koli|kl)\b/i', $line)) {
            return true;
        }
        if (preg_match('/^\d+\s*x\s+[a-zA-Z]/i', $line)) {
            return true;
        }

        return false;
    }

    /**
     * Memecah beberapa item dalam satu baris jika dipisahkan koma atau titik koma (mis. "1 Meja (2 koli), 4 Kursi (1 koli)").
     *
     * @return array<int, string>
     */
    protected function splitInlineItems(string $line): array
    {
        $clean = trim((string) preg_replace('/^(?:[-*•]|(?:\d+[\.\)]))\s+/', '', $line));
        if ($clean === '') {
            return [];
        }

        if (str_contains($clean, ';')) {
            return array_values(array_filter(array_map('trim', explode(';', $clean))));
        }

        if (substr_count($clean, ',') >= 1 && preg_match('/\bkoli\b.*,/i', $clean)) {
            return array_values(array_filter(array_map('trim', explode(',', $clean))));
        }

        return [$clean];
    }

    /**
     * @return array<string, mixed>
     */
    protected function resolveSender(?string $senderText, ?string $senderPhone, string $fullText, ?User $actor = null): array
    {
        $query = Sender::query();
        if ($actor && $actor->expedition_id !== null) {
            $query->withoutGlobalScope('expedition')->where('expedition_id', $actor->expedition_id);
        }

        $senders = $query->get();

        // 1. Cocokkan nomor HP pengirim jika ada
        if ($senderPhone) {
            foreach ($senders as $sender) {
                $dbPhone = $this->normalizePhone((string) $sender->phone);
                if ($dbPhone !== '' && $dbPhone === $senderPhone) {
                    return [
                        'id' => $sender->id,
                        'business_name' => $sender->business_name,
                        'phone' => $sender->phone,
                        'raw_text' => $senderText,
                        'matched' => true,
                    ];
                }
            }
        }

        // 2. Cocokkan berdasarkan teks label Pengirim
        if ($senderText) {
            $needle = strtolower(trim($senderText));
            $bestMatch = null;
            $bestScore = 0;

            foreach ($senders as $sender) {
                $biz = strtolower((string) $sender->business_name);
                $owner = strtolower((string) ($sender->owner_name ?? ''));

                if ($biz === $needle || ($owner !== '' && $owner === $needle)) {
                    $bestMatch = $sender;
                    $bestScore = 100;
                    break;
                }
                if ($biz !== '' && (str_contains($needle, $biz) || str_contains($biz, $needle))) {
                    $score = strlen($biz);
                    if ($score > $bestScore) {
                        $bestScore = $score;
                        $bestMatch = $sender;
                    }
                }
            }

            if ($bestMatch) {
                return [
                    'id' => $bestMatch->id,
                    'business_name' => $bestMatch->business_name,
                    'phone' => $bestMatch->phone,
                    'raw_text' => $senderText,
                    'matched' => true,
                ];
            }
        }

        // 3. Fallback: cek apakah nama toko pengirim muncul di teks pesan
        $lowerFull = strtolower($fullText);
        foreach ($senders as $sender) {
            $biz = strtolower(trim((string) $sender->business_name));
            if (strlen($biz) >= 4 && preg_match('/\b'.preg_quote($biz, '/').'\b/i', $lowerFull)) {
                return [
                    'id' => $sender->id,
                    'business_name' => $sender->business_name,
                    'phone' => $sender->phone,
                    'raw_text' => $sender->business_name,
                    'matched' => true,
                ];
            }
        }

        return [
            'id' => null,
            'business_name' => null,
            'phone' => $senderPhone,
            'raw_text' => $senderText,
            'matched' => false,
        ];
    }

    /**
     * @param  array<int, string>  $addressLines
     * @param  array<string, ?string>  $regionHints
     * @return array<string, mixed>
     */
    protected function resolveWilayah(array $addressLines, array $regionHints, string $fullText): array
    {
        $emptyResult = [
            'province' => null,
            'city' => null,
            'district' => null,
            'village' => null,
            'confidence' => 'none',
            'matched_label' => null,
        ];

        // Pastikan database wilayah.sqlite siap
        app(WilayahController::class);

        try {
            $db = DB::connection('wilayah');
        } catch (\Throwable) {
            return $emptyResult;
        }

        $districtHint = $this->cleanRegionToken($regionHints['district'] ?? '');
        $villageHint = $this->cleanRegionToken($regionHints['village'] ?? '');
        $cityHint = $this->cleanRegionToken($regionHints['city'] ?? '');
        $provinceHint = $this->cleanRegionToken($regionHints['province'] ?? '');

        $normalizedAddress = $this->applyRegionAliases(implode(', ', $addressLines));
        $segments = array_values(array_filter(array_map(
            fn (string $s): string => $this->cleanRegionToken($s),
            preg_split('/[,\n]+/', $normalizedAddress) ?: []
        )));

        // 1. Jika ada districtHint, cari kecamatannya langsung di wilayah.sqlite
        if ($districtHint !== '') {
            $matchedDistrict = $this->findDistrictWithHierarchy($db, $districtHint, trim($cityHint.' '.$provinceHint.' '.$normalizedAddress));
            if ($matchedDistrict) {
                $village = $this->findVillageInDistrict($db, $matchedDistrict['district']['id'], $villageHint, $segments);

                return $this->formatWilayahResult(
                    $matchedDistrict['province'],
                    $matchedDistrict['city'],
                    $matchedDistrict['district'],
                    $village,
                    'exact'
                );
            }
        }

        // 2. Scan segmen alamat dari belakang ke depan untuk menemukan kecamatan
        $reversedSegments = array_reverse($segments);
        $cityHintClean = strtolower(trim((string) preg_replace('/^(kabupaten|kab\.?|kota)\s+/i', '', $this->applyRegionAliases($cityHint))));
        foreach ($reversedSegments as $segment) {
            if (strlen($segment) < 3 || preg_match('/\b(jl|jalan|perum|rt|rw|blok|no)\b/i', $segment)) {
                continue;
            }
            if ($cityHintClean !== '' && strtolower($this->applyRegionAliases($segment)) === $cityHintClean) {
                continue;
            }

            $matchedDistrict = $this->findDistrictWithHierarchy($db, $segment, trim($cityHint.' '.$provinceHint.' '.$normalizedAddress));
            if ($matchedDistrict) {
                if ($cityHintClean !== '' && ! str_contains(strtolower($matchedDistrict['city']['name']), $cityHintClean)) {
                    continue;
                }
                $village = $this->findVillageInDistrict($db, $matchedDistrict['district']['id'], $villageHint, $segments);

                return $this->formatWilayahResult(
                    $matchedDistrict['province'],
                    $matchedDistrict['city'],
                    $matchedDistrict['district'],
                    $village,
                    'exact'
                );
            }
        }

        // 3. Fallback: cocokkan minimal Kota/Kabupaten (partial match)
        $cityCandidates = array_filter(array_merge(
            $cityHint !== '' ? [$cityHint] : [],
            $reversedSegments
        ));
        foreach ($cityCandidates as $candidate) {
            if (strlen($candidate) < 4) {
                continue;
            }
            $matchedCity = $this->findCityWithProvince($db, $candidate, $provinceHint);
            if ($matchedCity) {
                return $this->formatWilayahResult(
                    $matchedCity['province'],
                    $matchedCity['city'],
                    null,
                    null,
                    'partial'
                );
            }
        }

        return $emptyResult;
    }

    /**
     * @return array<string, array{id: string, name: string}>|null
     */
    protected function findDistrictWithHierarchy($db, string $districtTerm, string $contextText): ?array
    {
        $cleanTerm = $this->applyRegionAliases($districtTerm);
        if (strlen($cleanTerm) < 3) {
            return null;
        }

        $candidates = $db->table('regions as d')
            ->join('regions as c', 'd.parent_id', '=', 'c.id')
            ->join('regions as p', 'c.parent_id', '=', 'p.id')
            ->where('d.type', 'district')
            ->whereRaw('LOWER(d.name) = ?', [strtolower($cleanTerm)])
            ->select(
                'd.id as district_id', 'd.name as district_name',
                'c.id as city_id', 'c.name as city_name',
                'p.id as province_id', 'p.name as province_name'
            )
            ->limit(15)
            ->get();

        if ($candidates->isEmpty()) {
            $candidates = $db->table('regions as d')
                ->join('regions as c', 'd.parent_id', '=', 'c.id')
                ->join('regions as p', 'c.parent_id', '=', 'p.id')
                ->where('d.type', 'district')
                ->whereRaw('LOWER(d.name) LIKE ?', ['%'.strtolower($cleanTerm).'%'])
                ->select(
                    'd.id as district_id', 'd.name as district_name',
                    'c.id as city_id', 'c.name as city_name',
                    'p.id as province_id', 'p.name as province_name'
                )
                ->limit(15)
                ->get();
        }

        if ($candidates->isEmpty()) {
            return null;
        }

        $lowerContext = strtolower($this->applyRegionAliases($contextText));
        $chosen = $candidates->first();
        $bestScore = -1;

        foreach ($candidates as $cand) {
            $score = 0;
            $cityCore = strtolower(trim((string) preg_replace('/^(kabupaten|kota)\s+/i', '', $cand->city_name)));
            $provCore = strtolower(trim((string) $cand->province_name));

            if ($cityCore !== '' && str_contains($lowerContext, $cityCore)) {
                $score += 10;
            }
            if ($provCore !== '' && str_contains($lowerContext, $provCore)) {
                $score += 5;
            }
            if (strtolower($cand->district_name) === strtolower($cleanTerm)) {
                $score += 3;
            }

            if ($score > $bestScore) {
                $bestScore = $score;
                $chosen = $cand;
            }
        }

        // Jika nama kecamatan muncul >1 di Indonesia dan konteks tidak menyebut kota/provinsi sama sekali,
        // tetap kembalikan kandidat exact match jika hanya 1, atau jika ada konteks kota.
        return [
            'province' => ['id' => (string) $chosen->province_id, 'name' => $chosen->province_name],
            'city' => ['id' => (string) $chosen->city_id, 'name' => $chosen->city_name],
            'district' => ['id' => (string) $chosen->district_id, 'name' => $chosen->district_name],
        ];
    }

    /**
     * @param  array<int, string>  $segments
     */
    protected function findVillageInDistrict($db, string $districtId, string $villageHint, array $segments): ?string
    {
        $villages = $db->table('regions')
            ->where('type', 'village')
            ->where('parent_id', $districtId)
            ->get(['name']);

        if ($villages->isEmpty()) {
            return null;
        }

        if ($villageHint !== '') {
            $hintLower = strtolower($villageHint);
            foreach ($villages as $v) {
                if (strtolower($v->name) === $hintLower || str_contains(strtolower($v->name), $hintLower)) {
                    return $v->name;
                }
            }
        }

        foreach ($segments as $seg) {
            $segLower = strtolower($seg);
            if (strlen($segLower) < 3) {
                continue;
            }
            foreach ($villages as $v) {
                if (strtolower($v->name) === $segLower) {
                    return $v->name;
                }
            }
        }

        return null;
    }

    /**
     * @return array<string, array{id: string, name: string}>|null
     */
    protected function findCityWithProvince($db, string $cityTerm, string $provinceHint): ?array
    {
        $cleanTerm = strtolower($this->applyRegionAliases($cityTerm));
        $cleanTermNoPrefix = trim((string) preg_replace('/^(kabupaten|kab\.?|kota)\s+/i', '', $cleanTerm));
        if (strlen($cleanTermNoPrefix) < 4) {
            return null;
        }

        $candidates = $db->table('regions as c')
            ->join('regions as p', 'c.parent_id', '=', 'p.id')
            ->where('c.type', 'regency')
            ->where(function ($q) use ($cleanTerm, $cleanTermNoPrefix) {
                $q->whereRaw('LOWER(c.name) = ?', [$cleanTerm])
                    ->orWhereRaw('LOWER(c.name) = ?', ['kota '.$cleanTermNoPrefix])
                    ->orWhereRaw('LOWER(c.name) = ?', ['kabupaten '.$cleanTermNoPrefix])
                    ->orWhereRaw('LOWER(c.name) LIKE ?', ['%'.$cleanTermNoPrefix.'%']);
            })
            ->select(
                'c.id as city_id', 'c.name as city_name',
                'p.id as province_id', 'p.name as province_name'
            )
            ->limit(10)
            ->get();

        if ($candidates->isEmpty()) {
            return null;
        }

        $chosen = $candidates->first();
        if ($provinceHint !== '') {
            $provLower = strtolower($this->applyRegionAliases($provinceHint));
            foreach ($candidates as $cand) {
                if (str_contains(strtolower($cand->province_name), $provLower)) {
                    $chosen = $cand;
                    break;
                }
            }
        }

        return [
            'province' => ['id' => (string) $chosen->province_id, 'name' => $chosen->province_name],
            'city' => ['id' => (string) $chosen->city_id, 'name' => $chosen->city_name],
        ];
    }

    /**
     * @param  array{id: string, name: string}  $province
     * @param  array{id: string, name: string}  $city
     * @param  array{id: string, name: string}|null  $district
     * @return array<string, mixed>
     */
    protected function formatWilayahResult(array $province, array $city, ?array $district, ?string $village, string $confidence): array
    {
        $parts = array_filter([
            $village,
            $district['name'] ?? null,
            $city['name'] ?? null,
            $province['name'] ?? null,
        ]);

        return [
            'province' => $province,
            'city' => $city,
            'district' => $district,
            'village' => $village,
            'confidence' => $confidence,
            'matched_label' => implode(', ', $parts),
        ];
    }

    protected function cleanRegionToken(string $token): string
    {
        $clean = preg_replace('/\b(?:kel(?:urahan)?|desa|ds|kec(?:amatan)?|prov(?:insi)?)\.?\s+/i', '', $token) ?? $token;
        $clean = preg_replace('/\b\d{5}\b/', '', $clean) ?? $clean; // Hapus kode pos 5 digit

        return trim($clean, " \t\n\r\0\x0B.,-");
    }

    protected function applyRegionAliases(string $text): string
    {
        $result = $text;
        foreach ($this->regionAliases as $alias => $replacement) {
            $result = preg_replace('/\b'.preg_quote($alias, '/').'\b/i', $replacement, $result) ?? $result;
        }

        return $result;
    }

    /**
     * @param  array<int, string>  $addressLines
     * @param  array<string, mixed>  $wilayah
     */
    protected function buildCleanStreetAddress(array $addressLines, array $wilayah): string
    {
        if (empty($addressLines)) {
            return '';
        }

        $joined = trim(preg_replace('/\s+/', ' ', implode(', ', $addressLines)) ?? '');
        $segments = array_values(array_filter(array_map('trim', explode(',', $joined))));

        $matchedNames = array_filter([
            strtolower((string) ($wilayah['province']['name'] ?? '')),
            strtolower((string) ($wilayah['city']['name'] ?? '')),
            strtolower((string) preg_replace('/^(kabupaten|kota)\s+/i', '', (string) ($wilayah['city']['name'] ?? ''))),
            strtolower((string) ($wilayah['district']['name'] ?? '')),
            strtolower((string) ($wilayah['village'] ?? '')),
        ]);

        if (empty($matchedNames)) {
            return $joined;
        }

        $streetSegments = [];
        foreach ($segments as $seg) {
            $cleaned = strtolower($this->applyRegionAliases($this->cleanRegionToken($seg)));
            if ($cleaned === '' || in_array($cleaned, $matchedNames, true)) {
                continue;
            }
            $streetSegments[] = $seg;
        }

        if (! empty($streetSegments)) {
            return implode(', ', $streetSegments);
        }

        return $joined;
    }

    /**
     * @param  array<int, string>  $itemLines
     * @return array<int, array<string, mixed>>
     */
    protected function parseItems(array $itemLines, ?User $actor = null): array
    {
        $unitQuery = Unit::query();
        if ($actor && $actor->expedition_id !== null) {
            $unitQuery->withoutGlobalScope('expedition')->where('expedition_id', $actor->expedition_id);
        }
        $dbUnits = $unitQuery->pluck('name')->all();

        $unitMap = $this->unitSynonyms;
        foreach ($dbUnits as $dbUnit) {
            $unitMap[strtolower(trim($dbUnit))] = $dbUnit;
        }

        $unitPattern = implode('|', array_map(
            fn (string $u): string => preg_quote($u, '/'),
            array_keys($unitMap)
        ));

        $parsedItems = [];
        foreach ($itemLines as $rawLine) {
            $line = trim((string) preg_replace('/^(?:[-*•]|(?:\d+[\.\)]))\s+/', '', $rawLine));
            if ($line === '' || $this->looksLikeFinanceLine($line)) {
                continue;
            }

            $koliPerItem = null;
            $koliExplicit = false;

            // 1. Ekstrak jumlah koli (mis. "(4 koli)", "4 koli", "4 kl")
            if (preg_match('/\(?\b(\d+)\s*(?:koli|kl)\b\)?/i', $line, $m)) {
                $koliPerItem = max(1, (int) $m[1]);
                $koliExplicit = true;
                $line = trim(preg_replace('/\(?\b\d+\s*(?:koli|kl)\b\)?/i', '', $line) ?? $line);
            }

            $line = trim($line, " \t\n\r\0\x0B=/-(),");

            $qty = null;
            $unit = 'Pcs';

            // 2a. Pola prefix: "2x Lemari Jati" atau "2 Lemari Jati"
            if (preg_match('/^(\d+)\s*x?\s+(.+)$/i', $line, $m)) {
                $qty = max(1, (int) $m[1]);
                $line = trim($m[2]);
            }

            // 2b. Pola suffix qty + unit: "Lemari 4 Pintu 2 unit" atau "Kursi Tamu x2 set"
            if (preg_match('/^(.*?)\s+(?:x\s*)?(\d+)\s*('.$unitPattern.')\b\.?$/i', $line, $m)) {
                $nameCandidate = trim($m[1]);
                if ($nameCandidate !== '') {
                    $line = $nameCandidate;
                }
                $qty = max(1, (int) $m[2]);
                $matchedUnitKey = strtolower(trim($m[3]));
                $unit = $unitMap[$matchedUnitKey] ?? ucwords($matchedUnitKey);
            } elseif (preg_match('/^(.*?)\s*\(?\b('.$unitPattern.')\b\)?$/i', $line, $m)) {
                $nameCandidate = trim($m[1]);
                if ($nameCandidate !== '') {
                    $line = $nameCandidate;
                }
                $matchedUnitKey = strtolower(trim($m[2]));
                $unit = $unitMap[$matchedUnitKey] ?? ucwords($matchedUnitKey);
            }

            // 2c. Pola suffix angka qty saja di akhir jika qty belum ketemu: "Nakas Jati 2" (hindari angka kecil bagian nama? Hanya jika di akhir dan <= 999)
            if ($qty === null && preg_match('/^(.+?)\s+(?:x\s*)?(\d{1,3})$/i', $line, $m)) {
                $line = trim($m[1]);
                $qty = max(1, (int) $m[2]);
            }

            $cleanName = trim($line, " \t\n\r\0\x0B=/-(),.");
            if ($cleanName === '') {
                continue;
            }

            $finalQty = $qty ?? 1;
            $finalKoli = $koliPerItem ?? $finalQty;

            $parsedItems[] = [
                'name' => mb_convert_case($cleanName, MB_CASE_TITLE, 'UTF-8'),
                'unit' => $unit,
                'qty' => $finalQty,
                'koli_per_item' => $finalKoli,
                'koli_explicit' => $koliExplicit,
            ];
        }

        return $parsedItems;
    }
}
