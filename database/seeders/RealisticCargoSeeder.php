<?php

namespace Database\Seeders;

use App\Models\Driver;
use App\Models\DriverExpedition;
use App\Models\DriverVehicle;
use App\Models\Expedition;
use App\Models\Koli;
use App\Models\Manifest;
use App\Models\PaymentSettlement;
use App\Models\Sender;
use App\Models\SenderDisbursement;
use App\Models\SenderDisbursementItem;
use App\Models\Shipment;
use App\Models\ShipmentItem;
use App\Models\TrackingLog;
use App\Models\Unit;
use App\Models\User;
use App\Models\Warehouse;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;

class RealisticCargoSeeder extends Seeder
{
    public function run(): void
    {
        DB::transaction(function () {
            $jeparaCargo = Expedition::firstOrCreate(
                ['domain_slug' => 'jepara-cargo'],
                [
                    'name' => 'Jepara Cargo',
                    'address' => 'Jl. Raya Tahunan KM 4, Jepara, Jawa Tengah',
                    'phone' => '08123456789',
                    'is_active' => true,
                ]
            );

            $nusantara = Expedition::firstOrCreate(
                ['domain_slug' => 'nusantara-express'],
                [
                    'name' => 'Nusantara Express',
                    'address' => 'Jl. Kaligawe Raya No. 88, Semarang',
                    'phone' => '081299887766',
                    'is_active' => true,
                ]
            );

            $adminJepara = User::firstOrCreate(
                ['email' => 'admin.jepara@cargo.com'],
                [
                    'name' => 'Admin Jepara Cargo',
                    'password' => bcrypt('password'),
                    'phone' => '081222333444',
                    'role' => 'ADMIN',
                    'expedition_id' => $jeparaCargo->id,
                ]
            );

            $financeUser = User::firstOrCreate(
                ['email' => 'keuangan@cargo.com'],
                [
                    'name' => 'Siti Aminah (Keuangan)',
                    'password' => bcrypt('password'),
                    'phone' => '081277889900',
                    'role' => 'KEUANGAN',
                    'expedition_id' => $jeparaCargo->id,
                ]
            );

            $pickupUser = User::firstOrCreate(
                ['email' => 'pickup@driver.com'],
                [
                    'name' => 'Supir Pickup (Dalam Kota)',
                    'password' => bcrypt('password'),
                    'phone' => '082222222222',
                    'role' => 'DRIVER_PICKUP',
                    'expedition_id' => $jeparaCargo->id,
                ]
            );

            $lintasUser = User::firstOrCreate(
                ['email' => 'lintas@driver.com'],
                [
                    'name' => 'Supir Lintas Kota',
                    'password' => bcrypt('password'),
                    'phone' => '083333333333',
                    'role' => 'DRIVER_LINTAS',
                    'expedition_id' => $jeparaCargo->id,
                ]
            );

            $agusUser = User::firstOrCreate(
                ['email' => 'agus.lintas@driver.com'],
                [
                    'name' => 'Agus Prasetyo',
                    'password' => bcrypt('password'),
                    'phone' => '081390112233',
                    'role' => 'DRIVER_LINTAS',
                    'expedition_id' => $jeparaCargo->id,
                ]
            );

            // 1. Units
            foreach (['Set', 'Pcs', 'Unit', 'Dus', 'Koli', 'Ikat'] as $unitName) {
                Unit::withoutGlobalScope('expedition')->firstOrCreate([
                    'expedition_id' => $jeparaCargo->id,
                    'name' => $unitName,
                ]);
            }

            // 2. Warehouses
            $whJepara = Warehouse::withoutGlobalScope('expedition')->firstOrCreate(
                ['expedition_id' => $jeparaCargo->id, 'name' => 'Gudang Pusat Tahunan'],
                [
                    'city' => 'Jepara',
                    'address' => 'Jl. Raya Tahunan KM 4, Tahunan, Jepara',
                    'phone' => '0291591234',
                    'latitude' => -6.6095,
                    'longitude' => 110.6745,
                ]
            );

            $whJakarta = Warehouse::withoutGlobalScope('expedition')->firstOrCreate(
                ['expedition_id' => $jeparaCargo->id, 'name' => 'Gudang Transit Klender'],
                [
                    'city' => 'Jakarta Timur',
                    'address' => 'Jl. I Gusti Ngurah Rai No. 45, Klender, Jakarta Timur',
                    'phone' => '0218612345',
                    'latitude' => -6.2156,
                    'longitude' => 106.9012,
                ]
            );

            $whSurabaya = Warehouse::withoutGlobalScope('expedition')->firstOrCreate(
                ['expedition_id' => $jeparaCargo->id, 'name' => 'Gudang Cabang Surabaya'],
                [
                    'city' => 'Surabaya',
                    'address' => 'Jl. Kalianak Barat No. 72, Krembangan, Surabaya',
                    'phone' => '0317491122',
                    'latitude' => -7.2264,
                    'longitude' => 112.6975,
                ]
            );

            Warehouse::withoutGlobalScope('expedition')->firstOrCreate(
                ['expedition_id' => $jeparaCargo->id, 'name' => 'Gudang Cabang Bandung'],
                [
                    'city' => 'Bandung',
                    'address' => 'Jl. Soekarno Hatta No. 512, Bandung',
                    'phone' => '0227564433',
                    'latitude' => -6.9422,
                    'longitude' => 107.6124,
                ]
            );

            Warehouse::withoutGlobalScope('expedition')->firstOrCreate(
                ['expedition_id' => $nusantara->id, 'name' => 'Gudang Utama Kaligawe'],
                [
                    'city' => 'Semarang',
                    'address' => 'Jl. Kaligawe Raya KM 5, Semarang',
                    'phone' => '0246582211',
                    'latitude' => -6.9567,
                    'longitude' => 110.4590,
                ]
            );

            // 3. Drivers + Vehicles + Partnerships + GPS
            $driverPickup = $this->upsertDriver(
                $pickupUser,
                $jeparaCargo->id,
                'DRIVER_PICKUP',
                '3320011205910001',
                'Grand Max Box - K 9104 AC',
                -6.6128,
                110.6782
            );

            $driverLintas = $this->upsertDriver(
                $lintasUser,
                $jeparaCargo->id,
                'DRIVER_LINTAS',
                '3320010408880003',
                'Mitsubishi Colt Diesel FE 74 - K 8520 BC',
                -6.9821,
                110.4152
            );

            $driverAgus = $this->upsertDriver(
                $agusUser,
                $jeparaCargo->id,
                'DRIVER_LINTAS',
                '3320021503900002',
                'Hino Dutro Long Box - K 8821 PC',
                -6.2383,
                106.9756
            );

            // 4. Senders (Pengrajin / Toko Mebel Jepara)
            $senderJati = Sender::withoutGlobalScope('expedition')->firstOrCreate(
                ['expedition_id' => $jeparaCargo->id, 'phone' => '081325001101'],
                [
                    'business_name' => 'CV Jati Pesona Ukir',
                    'owner_name' => 'Hendra Wijaya',
                    'address' => 'Jl. Raya Tahunan No. 88',
                    'village' => 'Tahunan',
                    'district' => 'Tahunan',
                    'city' => 'Jepara',
                    'province' => 'Jawa Tengah',
                    'bank_name' => 'BCA',
                    'bank_account_number' => '0987654321',
                    'bank_account_name' => 'Hendra Wijaya',
                ]
            );

            $senderMinimalis = Sender::withoutGlobalScope('expedition')->firstOrCreate(
                ['expedition_id' => $jeparaCargo->id, 'phone' => '081325001102'],
                [
                    'business_name' => 'Sentra Mebel Minimalis',
                    'owner_name' => 'Ratna Dewi',
                    'address' => 'Desa Bawu RT 04/02',
                    'village' => 'Bawu',
                    'district' => 'Batealit',
                    'city' => 'Jepara',
                    'province' => 'Jawa Tengah',
                    'bank_name' => 'BRI',
                    'bank_account_number' => '002301045678501',
                    'bank_account_name' => 'Ratna Dewi',
                ]
            );

            $senderSolid = Sender::withoutGlobalScope('expedition')->firstOrCreate(
                ['expedition_id' => $jeparaCargo->id, 'phone' => '081325001103'],
                [
                    'business_name' => 'Kayu Solid Nusantara',
                    'owner_name' => 'Slamet Riyadi',
                    'address' => 'Jl. Soekarno Hatta KM 6, Mantingan',
                    'village' => 'Mantingan',
                    'district' => 'Tahunan',
                    'city' => 'Jepara',
                    'province' => 'Jawa Tengah',
                    'bank_name' => 'Mandiri',
                    'bank_account_number' => '1350011223344',
                    'bank_account_name' => 'Slamet Riyadi',
                ]
            );

            $senderRattan = Sender::withoutGlobalScope('expedition')->firstOrCreate(
                ['expedition_id' => $jeparaCargo->id, 'phone' => '081325001104'],
                [
                    'business_name' => 'Rattan & Teak Studio',
                    'owner_name' => 'Dimas Saputra',
                    'address' => 'Desa Senenan RT 01/03',
                    'village' => 'Senenan',
                    'district' => 'Tahunan',
                    'city' => 'Jepara',
                    'province' => 'Jawa Tengah',
                    'bank_name' => 'BNI',
                    'bank_account_number' => '0844123456',
                    'bank_account_name' => 'Dimas Saputra',
                ]
            );

            $senderBerkah = Sender::withoutGlobalScope('expedition')->firstOrCreate(
                ['expedition_id' => $jeparaCargo->id, 'phone' => '081325001105'],
                [
                    'business_name' => 'Berkah Furnitur Jepara',
                    'owner_name' => 'Wahyu Santoso',
                    'address' => 'Jl. Ngabul - Batealit KM 2',
                    'village' => 'Ngabul',
                    'district' => 'Tahunan',
                    'city' => 'Jepara',
                    'province' => 'Jawa Tengah',
                ]
            );

            // 5. Realistic Shipments covering all operational + financial stages
            $now = now();
            $scenarios = [
                // --- A. MENUNGGU PICKUP (2) ---
                [
                    'tracking_number' => 'GFC-DM01',
                    'sender' => $senderJati,
                    'recipient_name' => 'Galeri Jati Kemang',
                    'recipient_phone' => '081211002201',
                    'recipient_address' => 'Jl. Kemang Selatan No. 18, Jakarta Selatan',
                    'province' => 'DKI Jakarta',
                    'city' => 'Kota Jakarta Selatan',
                    'district' => 'Mampang Prapatan',
                    'village' => 'Bangka',
                    'payment_type' => 'COD',
                    'freight_payer' => 'SENDER',
                    'goods_value' => 4500000,
                    'freight_fee' => 650000,
                    'current_status' => 'MENUNGGU_BARANG',
                    'pickup_type' => 'Minta Dijemput Armada',
                    'payment_status' => Shipment::PAYMENT_UNPAID,
                    'freight_status' => Shipment::FREIGHT_UNPAID,
                    'disbursement_status' => Shipment::DISBURSEMENT_UNPAID_TO_SENDER,
                    'koli_status' => Koli::STATUS_MENUNGGU_PICKUP,
                    'created_at' => $now->copy()->subHours(2),
                    'items' => [
                        ['name' => 'Meja Makan Jati 6 Kursi', 'unit' => 'Set', 'qty' => 1, 'koli' => 3],
                    ],
                ],
                [
                    'tracking_number' => 'GFC-DM02',
                    'sender' => $senderMinimalis,
                    'recipient_name' => 'Omah Kayu Interior',
                    'recipient_phone' => '081211002202',
                    'recipient_address' => 'Jl. Dago Pakar Barat No. 7, Bandung',
                    'province' => 'Jawa Barat',
                    'city' => 'Kota Bandung',
                    'district' => 'Coblong',
                    'village' => 'Dago',
                    'payment_type' => 'COD',
                    'freight_payer' => 'RECIPIENT',
                    'goods_value' => 3200000,
                    'freight_fee' => 480000,
                    'current_status' => 'MENUNGGU_BARANG',
                    'pickup_type' => 'Minta Dijemput Armada',
                    'payment_status' => Shipment::PAYMENT_UNPAID,
                    'freight_status' => Shipment::FREIGHT_UNPAID,
                    'disbursement_status' => Shipment::DISBURSEMENT_UNPAID_TO_SENDER,
                    'koli_status' => Koli::STATUS_MENUNGGU_PICKUP,
                    'created_at' => $now->copy()->subHours(4),
                    'items' => [
                        ['name' => 'Sofa Minimalis Scandi 3 Seater', 'unit' => 'Unit', 'qty' => 1, 'koli' => 2],
                    ],
                ],

                // --- B. DI GUDANG (3) ---
                [
                    'tracking_number' => 'GFC-DM03',
                    'sender' => $senderSolid,
                    'recipient_name' => 'Toko Mebel Agung Jaya',
                    'recipient_phone' => '081211002203',
                    'recipient_address' => 'Jl. Boulevard Raya Blok QA3 No. 12, Kelapa Gading',
                    'province' => 'DKI Jakarta',
                    'city' => 'Kota Jakarta Utara',
                    'district' => 'Kelapa Gading',
                    'village' => 'Kelapa Gading Barat',
                    'payment_type' => 'COD',
                    'freight_payer' => 'SENDER',
                    'goods_value' => 7800000,
                    'freight_fee' => 950000,
                    'current_status' => 'Di Gudang',
                    'pickup_type' => 'Diantar Pengirim',
                    'payment_status' => Shipment::PAYMENT_UNPAID,
                    'freight_status' => Shipment::FREIGHT_UNPAID,
                    'disbursement_status' => Shipment::DISBURSEMENT_UNPAID_TO_SENDER,
                    'koli_status' => Koli::STATUS_DI_GUDANG,
                    'warehouse_id' => $whJepara->id,
                    'created_at' => $now->copy()->subDay()->setHour(10),
                    'items' => [
                        ['name' => 'Lemari Pakaian Jati 3 Pintu', 'unit' => 'Unit', 'qty' => 1, 'koli' => 2],
                        ['name' => 'Nakas Jati Minimalis', 'unit' => 'Pcs', 'qty' => 2, 'koli' => 1],
                    ],
                ],
                [
                    'tracking_number' => 'GFC-DM04',
                    'sender' => $senderRattan,
                    'recipient_name' => 'Casa Rotan Surabaya',
                    'recipient_phone' => '081211002204',
                    'recipient_address' => 'Jl. HR Muhammad No. 102, Dukuh Pakis, Surabaya',
                    'province' => 'Jawa Timur',
                    'city' => 'Kota Surabaya',
                    'district' => 'Dukuh Pakis',
                    'village' => 'Pradahkalikendal',
                    'payment_type' => 'PREPAID',
                    'freight_payer' => 'SENDER',
                    'goods_value' => 0,
                    'freight_fee' => 550000,
                    'current_status' => 'Di Gudang',
                    'pickup_type' => 'Minta Dijemput Armada',
                    'payment_status' => Shipment::PAYMENT_NOT_APPLICABLE,
                    'freight_status' => Shipment::FREIGHT_UNPAID,
                    'disbursement_status' => Shipment::DISBURSEMENT_NOT_APPLICABLE,
                    'koli_status' => Koli::STATUS_DI_GUDANG,
                    'warehouse_id' => $whJepara->id,
                    'created_at' => $now->copy()->subDay()->setHour(14),
                    'items' => [
                        ['name' => 'Kursi Teras Rotan Sintetis', 'unit' => 'Set', 'qty' => 2, 'koli' => 2],
                    ],
                ],
                [
                    'tracking_number' => 'GFC-DM05',
                    'sender' => $senderBerkah,
                    'recipient_name' => 'Bapak Arifin Budiman',
                    'recipient_phone' => '081211002205',
                    'recipient_address' => 'Perum Pondok Indah Blok C2/9, Jakarta Selatan',
                    'province' => 'DKI Jakarta',
                    'city' => 'Kota Jakarta Selatan',
                    'district' => 'Kebayoran Lama',
                    'village' => 'Pondok Pinang',
                    'payment_type' => 'COD',
                    'freight_payer' => 'RECIPIENT',
                    'goods_value' => 5400000,
                    'freight_fee' => 700000,
                    'current_status' => 'Di Gudang',
                    'pickup_type' => 'Minta Dijemput Armada',
                    'payment_status' => Shipment::PAYMENT_UNPAID,
                    'freight_status' => Shipment::FREIGHT_UNPAID,
                    'disbursement_status' => Shipment::DISBURSEMENT_UNPAID_TO_SENDER,
                    'koli_status' => Koli::STATUS_DI_GUDANG,
                    'warehouse_id' => $whJepara->id,
                    'created_at' => $now->copy()->subDays(2)->setHour(11),
                    'items' => [
                        ['name' => 'Dipan Jati Ukir Rahwana No.1', 'unit' => 'Unit', 'qty' => 1, 'koli' => 3],
                    ],
                ],

                // --- C. DALAM PERJALANAN (2) ---
                [
                    'tracking_number' => 'GFC-DM06',
                    'sender' => $senderJati,
                    'recipient_name' => 'Showroom Mebel Menteng',
                    'recipient_phone' => '081211002206',
                    'recipient_address' => 'Jl. Teuku Umar No. 31, Menteng, Jakarta Pusat',
                    'province' => 'DKI Jakarta',
                    'city' => 'Kota Jakarta Pusat',
                    'district' => 'Menteng',
                    'village' => 'Menteng',
                    'payment_type' => 'COD',
                    'freight_payer' => 'SENDER',
                    'goods_value' => 8500000,
                    'freight_fee' => 1100000,
                    'current_status' => 'Dalam Perjalanan',
                    'pickup_type' => 'Minta Dijemput Armada',
                    'payment_status' => Shipment::PAYMENT_UNPAID,
                    'freight_status' => Shipment::FREIGHT_UNPAID,
                    'disbursement_status' => Shipment::DISBURSEMENT_UNPAID_TO_SENDER,
                    'koli_status' => Koli::STATUS_DALAM_PERJALANAN,
                    'warehouse_id' => $whJakarta->id,
                    'created_at' => $now->copy()->subDays(2)->setHour(9),
                    'items' => [
                        ['name' => 'Kursi Tamu Jati Ganesha 3211', 'unit' => 'Set', 'qty' => 1, 'koli' => 4],
                    ],
                ],
                [
                    'tracking_number' => 'GFC-DM07',
                    'sender' => $senderMinimalis,
                    'recipient_name' => 'Ibu Melisa Kartika',
                    'recipient_phone' => '081211002207',
                    'recipient_address' => 'Jl. Pantai Indah Kapuk Ruko Crown Blok B-15',
                    'province' => 'DKI Jakarta',
                    'city' => 'Kota Jakarta Utara',
                    'district' => 'Penjaringan',
                    'village' => 'Kamal Muara',
                    'payment_type' => 'PREPAID',
                    'freight_payer' => 'SENDER',
                    'goods_value' => 0,
                    'freight_fee' => 600000,
                    'current_status' => 'Dalam Perjalanan',
                    'pickup_type' => 'Diantar Pengirim',
                    'payment_status' => Shipment::PAYMENT_NOT_APPLICABLE,
                    'freight_status' => Shipment::FREIGHT_PAID,
                    'freight_payment_method' => 'TRANSFER_BOSS',
                    'freight_paid_at' => $now->copy()->subDay(),
                    'freight_verified_by' => $financeUser->id,
                    'disbursement_status' => Shipment::DISBURSEMENT_NOT_APPLICABLE,
                    'koli_status' => Koli::STATUS_DALAM_PERJALANAN,
                    'warehouse_id' => $whJakarta->id,
                    'created_at' => $now->copy()->subDays(3)->setHour(15),
                    'items' => [
                        ['name' => 'Meja Kerja Jati Minimalis 140cm', 'unit' => 'Unit', 'qty' => 2, 'koli' => 2],
                    ],
                ],

                // --- D. TUNAI DI KURIR / BELUM SETOR (3) ---
                [
                    'tracking_number' => 'GFC-DM08',
                    'sender' => $senderJati,
                    'recipient_name' => 'Budi Utomo Furniture',
                    'recipient_phone' => '081211002208',
                    'recipient_address' => 'Jl. TB Simatupang No. 45, Pasar Minggu, Jakarta Selatan',
                    'province' => 'DKI Jakarta',
                    'city' => 'Kota Jakarta Selatan',
                    'district' => 'Pasar Minggu',
                    'village' => 'Cilandak Timur',
                    'payment_type' => 'COD',
                    'freight_payer' => 'SENDER',
                    'goods_value' => 3800000,
                    'freight_fee' => 500000,
                    'current_status' => 'Selesai',
                    'received_by_name' => 'Pak Budi Utomo',
                    'delivered_at' => $now->copy()->subHours(5),
                    'pickup_type' => 'Minta Dijemput Armada',
                    'payment_status' => Shipment::PAYMENT_COLLECTED_BY_DRIVER,
                    'payment_method' => 'CASH_DRIVER',
                    'driver_collected_at' => $now->copy()->subHours(5),
                    'driver_collected_by' => $lintasUser->id,
                    'freight_status' => Shipment::FREIGHT_UNPAID,
                    'disbursement_status' => Shipment::DISBURSEMENT_UNPAID_TO_SENDER,
                    'koli_status' => Koli::STATUS_TERKIRIM,
                    'created_at' => $now->copy()->subDays(3)->setHour(10),
                    'items' => [
                        ['name' => 'Bufet TV Jati Minimalis 200cm', 'unit' => 'Unit', 'qty' => 1, 'koli' => 1],
                    ],
                ],
                [
                    'tracking_number' => 'GFC-DM09',
                    'sender' => $senderBerkah,
                    'recipient_name' => 'Toko Sinar Jati Bekasi',
                    'recipient_phone' => '081211002209',
                    'recipient_address' => 'Jl. Ahmad Yani No. 78, Bekasi Selatan',
                    'province' => 'Jawa Barat',
                    'city' => 'Kota Bekasi',
                    'district' => 'Bekasi Selatan',
                    'village' => 'Kayuringin Jaya',
                    'payment_type' => 'COD',
                    'freight_payer' => 'RECIPIENT',
                    'goods_value' => 2750000,
                    'freight_fee' => 450000,
                    'current_status' => 'Selesai',
                    'received_by_name' => 'Mbak Sari (Kasir Toko)',
                    'delivered_at' => $now->copy()->subHours(3),
                    'pickup_type' => 'Minta Dijemput Armada',
                    'payment_status' => Shipment::PAYMENT_COLLECTED_BY_DRIVER,
                    'payment_method' => 'CASH_DRIVER',
                    'driver_collected_at' => $now->copy()->subHours(3),
                    'driver_collected_by' => $lintasUser->id,
                    'freight_status' => Shipment::FREIGHT_UNPAID,
                    'disbursement_status' => Shipment::DISBURSEMENT_UNPAID_TO_SENDER,
                    'koli_status' => Koli::STATUS_TERKIRIM,
                    'created_at' => $now->copy()->subDays(4)->setHour(9),
                    'items' => [
                        ['name' => 'Kursi Cafe Jati Sandaran Rotan', 'unit' => 'Pcs', 'qty' => 6, 'koli' => 3],
                    ],
                ],
                [
                    'tracking_number' => 'GFC-DM10',
                    'sender' => $senderSolid,
                    'recipient_name' => 'Graha Mebel Serpong',
                    'recipient_phone' => '081211002210',
                    'recipient_address' => 'Ruko Golden Boulevard Blok F-8, BSD City, Tangerang Selatan',
                    'province' => 'Banten',
                    'city' => 'Kota Tangerang Selatan',
                    'district' => 'Serpong',
                    'village' => 'Lengkong Karya',
                    'payment_type' => 'COD',
                    'freight_payer' => 'SENDER',
                    'goods_value' => 6200000,
                    'freight_fee' => 800000,
                    'current_status' => 'Selesai',
                    'received_by_name' => 'Pak Hendro',
                    'delivered_at' => $now->copy()->subHours(7),
                    'pickup_type' => 'Minta Dijemput Armada',
                    'payment_status' => Shipment::PAYMENT_COLLECTED_BY_DRIVER,
                    'payment_method' => 'CASH_DRIVER',
                    'driver_collected_at' => $now->copy()->subHours(7),
                    'driver_collected_by' => $agusUser->id,
                    'freight_status' => Shipment::FREIGHT_UNPAID,
                    'disbursement_status' => Shipment::DISBURSEMENT_UNPAID_TO_SENDER,
                    'koli_status' => Koli::STATUS_TERKIRIM,
                    'created_at' => $now->copy()->subDays(4)->setHour(13),
                    'items' => [
                        ['name' => 'Meja Rapat Kayu Trembesi 300cm', 'unit' => 'Unit', 'qty' => 1, 'koli' => 2],
                    ],
                ],

                // --- E. MENUNGGU CEK MUTASI TRANSFER (2) ---
                [
                    'tracking_number' => 'GFC-DM11',
                    'sender' => $senderMinimalis,
                    'recipient_name' => 'Apartemen Pakubuwono Residence',
                    'recipient_phone' => '081211002211',
                    'recipient_address' => 'Jl. Pakubuwono VI No. 68, Kebayoran Baru, Jakarta Selatan',
                    'province' => 'DKI Jakarta',
                    'city' => 'Kota Jakarta Selatan',
                    'district' => 'Kebayoran Baru',
                    'village' => 'Gunung',
                    'payment_type' => 'COD',
                    'freight_payer' => 'RECIPIENT',
                    'goods_value' => 4200000,
                    'freight_fee' => 550000,
                    'current_status' => 'Selesai',
                    'received_by_name' => 'Ibu Nadia',
                    'delivered_at' => $now->copy()->subHours(6),
                    'pickup_type' => 'Minta Dijemput Armada',
                    'payment_status' => Shipment::PAYMENT_PENDING_VERIFICATION,
                    'payment_method' => 'TRANSFER_BOSS',
                    'payment_notes' => 'Transfer ke BCA Bos an. Ibu Nadia jam 08:40',
                    'freight_status' => Shipment::FREIGHT_PENDING_VERIFICATION,
                    'disbursement_status' => Shipment::DISBURSEMENT_UNPAID_TO_SENDER,
                    'koli_status' => Koli::STATUS_TERKIRIM,
                    'created_at' => $now->copy()->subDays(4)->setHour(16),
                    'items' => [
                        ['name' => 'Credenza Jati Industrial 180cm', 'unit' => 'Unit', 'qty' => 1, 'koli' => 1],
                    ],
                ],
                [
                    'tracking_number' => 'GFC-DM12',
                    'sender' => $senderRattan,
                    'recipient_name' => 'Villa Kayu Bali Residence',
                    'recipient_phone' => '081211002212',
                    'recipient_address' => 'Jl. Raya Darmo Permai Selatan No. 22, Surabaya',
                    'province' => 'Jawa Timur',
                    'city' => 'Kota Surabaya',
                    'district' => 'Sukomanunggal',
                    'village' => 'Putat Gede',
                    'payment_type' => 'COD',
                    'freight_payer' => 'SENDER',
                    'goods_value' => 3500000,
                    'freight_fee' => 450000,
                    'current_status' => 'Selesai',
                    'received_by_name' => 'Mas Eko (Staff Villa)',
                    'delivered_at' => $now->copy()->subHours(8),
                    'pickup_type' => 'Diantar Pengirim',
                    'payment_status' => Shipment::PAYMENT_PENDING_VERIFICATION,
                    'payment_method' => 'TRANSFER_BOSS',
                    'payment_notes' => 'Klaim transfer Mandiri an. CV Bali',
                    'freight_status' => Shipment::FREIGHT_UNPAID,
                    'disbursement_status' => Shipment::DISBURSEMENT_UNPAID_TO_SENDER,
                    'koli_status' => Koli::STATUS_TERKIRIM,
                    'created_at' => $now->copy()->subDays(5)->setHour(11),
                    'items' => [
                        ['name' => 'Lounge Chair Jati & Anyaman Rotan', 'unit' => 'Set', 'qty' => 2, 'koli' => 2],
                    ],
                ],

                // --- F. PIUTANG TEMPO / BELUM DIBAYAR (2) ---
                [
                    'tracking_number' => 'GFC-DM13',
                    'sender' => $senderJati,
                    'recipient_name' => 'Istana Mebel Cibubur',
                    'recipient_phone' => '081211002213',
                    'recipient_address' => 'Jl. Alternatif Cibubur KM 4, Depok',
                    'province' => 'Jawa Barat',
                    'city' => 'Kota Depok',
                    'district' => 'Cimanggis',
                    'village' => 'Harjamukti',
                    'payment_type' => 'COD',
                    'freight_payer' => 'SENDER',
                    'goods_value' => 5100000,
                    'freight_fee' => 650000,
                    'current_status' => 'Selesai',
                    'received_by_name' => 'Pak Anton (Pemilik Toko)',
                    'delivered_at' => $now->copy()->subDay(),
                    'pickup_type' => 'Minta Dijemput Armada',
                    'payment_status' => Shipment::PAYMENT_UNPAID,
                    'payment_method' => 'TEMPO',
                    'payment_notes' => 'Tempo 3 hari setelah barang masuk showroom',
                    'freight_status' => Shipment::FREIGHT_UNPAID,
                    'disbursement_status' => Shipment::DISBURSEMENT_UNPAID_TO_SENDER,
                    'koli_status' => Koli::STATUS_TERKIRIM,
                    'created_at' => $now->copy()->subDays(5)->setHour(9),
                    'items' => [
                        ['name' => 'Almari Hias Pajangan Kaca Jati', 'unit' => 'Unit', 'qty' => 1, 'koli' => 2],
                    ],
                ],

                // --- G. COD CLEAR, BELUM DITERUSKAN KE PENGIRIM (3) ---
                [
                    'tracking_number' => 'GFC-DM14',
                    'sender' => $senderJati,
                    'recipient_name' => 'Mebel Indah Fatmawati',
                    'recipient_phone' => '081211002214',
                    'recipient_address' => 'Jl. RS Fatmawati No. 55, Cilandak, Jakarta Selatan',
                    'province' => 'DKI Jakarta',
                    'city' => 'Kota Jakarta Selatan',
                    'district' => 'Cilandak',
                    'village' => 'Cilandak Barat',
                    'payment_type' => 'COD',
                    'freight_payer' => 'SENDER',
                    'goods_value' => 6000000,
                    'freight_fee' => 750000,
                    'current_status' => 'Selesai',
                    'received_by_name' => 'Pak Ridwan',
                    'delivered_at' => $now->copy()->subDays(2),
                    'pickup_type' => 'Minta Dijemput Armada',
                    'payment_status' => Shipment::PAYMENT_PAID,
                    'payment_method' => 'CASH_DRIVER',
                    'driver_collected_at' => $now->copy()->subDays(2),
                    'driver_collected_by' => $lintasUser->id,
                    'payment_verified_at' => $now->copy()->subDay(),
                    'payment_verified_by' => $financeUser->id,
                    'payment_notes' => 'Setoran tunai diterima kasir',
                    'freight_status' => Shipment::FREIGHT_UNPAID,
                    'disbursement_status' => Shipment::DISBURSEMENT_UNPAID_TO_SENDER,
                    'koli_status' => Koli::STATUS_TERKIRIM,
                    'settlement_scope' => 'COD',
                    'settlement_method' => 'CASH_DRIVER_SETTLEMENT',
                    'created_at' => $now->copy()->subDays(5)->setHour(14),
                    'items' => [
                        ['name' => 'Set Meja Makan Marmer Kaki Jati', 'unit' => 'Set', 'qty' => 1, 'koli' => 3],
                    ],
                ],
                [
                    'tracking_number' => 'GFC-DM15',
                    'sender' => $senderSolid,
                    'recipient_name' => 'Sentosa Interior Surabaya',
                    'recipient_phone' => '081211002215',
                    'recipient_address' => 'Jl. Mayjen Sungkono No. 112, Surabaya',
                    'province' => 'Jawa Timur',
                    'city' => 'Kota Surabaya',
                    'district' => 'Sawahan',
                    'village' => 'Pakis',
                    'payment_type' => 'COD',
                    'freight_payer' => 'RECIPIENT',
                    'goods_value' => 4800000,
                    'freight_fee' => 600000,
                    'current_status' => 'Selesai',
                    'received_by_name' => 'Ibu Lilis',
                    'delivered_at' => $now->copy()->subDays(2),
                    'pickup_type' => 'Diantar Pengirim',
                    'payment_status' => Shipment::PAYMENT_PAID,
                    'payment_method' => 'TRANSFER_BOSS',
                    'payment_verified_at' => $now->copy()->subDay(),
                    'payment_verified_by' => $adminJepara->id,
                    'payment_notes' => 'Mutasi BCA terkonfirmasi Rp 5.400.000',
                    'freight_status' => Shipment::FREIGHT_PAID,
                    'freight_payment_method' => 'COD_RECIPIENT',
                    'freight_paid_at' => $now->copy()->subDay(),
                    'freight_verified_by' => $adminJepara->id,
                    'disbursement_status' => Shipment::DISBURSEMENT_UNPAID_TO_SENDER,
                    'koli_status' => Koli::STATUS_TERKIRIM,
                    'settlement_scope' => 'COD',
                    'settlement_method' => 'TRANSFER_BOSS',
                    'created_at' => $now->copy()->subDays(6)->setHour(10),
                    'items' => [
                        ['name' => 'Rak Buku Jati Tinggi 220cm', 'unit' => 'Unit', 'qty' => 2, 'koli' => 2],
                    ],
                ],

                // --- H. COD CLEAR & SUDAH DITERUSKAN KE PENGIRIM (2) ---
                [
                    'tracking_number' => 'GFC-DM16',
                    'sender' => $senderMinimalis,
                    'recipient_name' => 'Dapur & Ruang Furniture',
                    'recipient_phone' => '081211002216',
                    'recipient_address' => 'Jl. Cipete Raya No. 33, Jakarta Selatan',
                    'province' => 'DKI Jakarta',
                    'city' => 'Kota Jakarta Selatan',
                    'district' => 'Cilandak',
                    'village' => 'Cipete Selatan',
                    'payment_type' => 'COD',
                    'freight_payer' => 'SENDER',
                    'goods_value' => 5500000,
                    'freight_fee' => 700000,
                    'current_status' => 'Selesai',
                    'received_by_name' => 'Mas Bima',
                    'delivered_at' => $now->copy()->subDays(3),
                    'pickup_type' => 'Minta Dijemput Armada',
                    'payment_status' => Shipment::PAYMENT_PAID,
                    'payment_method' => 'CASH_DRIVER',
                    'driver_collected_at' => $now->copy()->subDays(3),
                    'driver_collected_by' => $lintasUser->id,
                    'payment_verified_at' => $now->copy()->subDays(2),
                    'payment_verified_by' => $financeUser->id,
                    'payment_notes' => 'Setoran lunas',
                    'freight_status' => Shipment::FREIGHT_PAID,
                    'freight_payment_method' => 'DEDUCTED_FROM_COD',
                    'freight_paid_at' => $now->copy()->subDay(),
                    'freight_verified_by' => $financeUser->id,
                    'freight_notes' => 'Dipotong dari pencairan DISB-20261220-JPC1',
                    'disbursement_status' => Shipment::DISBURSEMENT_DISBURSED,
                    'koli_status' => Koli::STATUS_TERKIRIM,
                    'settlement_scope' => 'COD',
                    'settlement_method' => 'CASH_DRIVER_SETTLEMENT',
                    'disbursement_ref' => 'DISB-20261220-JPC1',
                    'disbursed_at' => $now->copy()->subDay(),
                    'created_at' => $now->copy()->subDays(6)->setHour(15),
                    'items' => [
                        ['name' => 'Kitchen Set Jati Custom Atas-Bawah', 'unit' => 'Set', 'qty' => 1, 'koli' => 4],
                    ],
                ],
                [
                    'tracking_number' => 'GFC-DM17',
                    'sender' => $senderRattan,
                    'recipient_name' => 'Kopi Senja Nusantara',
                    'recipient_phone' => '081211002217',
                    'recipient_address' => 'Jl. Riau No. 140, Bandung',
                    'province' => 'Jawa Barat',
                    'city' => 'Kota Bandung',
                    'district' => 'Bandung Wetan',
                    'village' => 'Cihapit',
                    'payment_type' => 'COD',
                    'freight_payer' => 'RECIPIENT',
                    'goods_value' => 4000000,
                    'freight_fee' => 500000,
                    'current_status' => 'Selesai',
                    'received_by_name' => 'Mbak Tari',
                    'delivered_at' => $now->copy()->subDays(4),
                    'pickup_type' => 'Diantar Pengirim',
                    'payment_status' => Shipment::PAYMENT_PAID,
                    'payment_method' => 'TRANSFER_BOSS',
                    'payment_verified_at' => $now->copy()->subDays(3),
                    'payment_verified_by' => $adminJepara->id,
                    'payment_notes' => 'Transfer BCA terverifikasi',
                    'freight_status' => Shipment::FREIGHT_PAID,
                    'freight_payment_method' => 'COD_RECIPIENT',
                    'freight_paid_at' => $now->copy()->subDays(3),
                    'freight_verified_by' => $adminJepara->id,
                    'disbursement_status' => Shipment::DISBURSEMENT_DISBURSED,
                    'koli_status' => Koli::STATUS_TERKIRIM,
                    'settlement_scope' => 'COD',
                    'settlement_method' => 'TRANSFER_BOSS',
                    'disbursement_ref' => 'DISB-20261219-JPC2',
                    'disbursed_at' => $now->copy()->subDays(2),
                    'created_at' => $now->copy()->subDays(6)->setHour(9),
                    'items' => [
                        ['name' => 'Meja & Kursi Bar Rotan Jati', 'unit' => 'Set', 'qty' => 4, 'koli' => 4],
                    ],
                ],

                // --- I. KENDALA / RETUR (1) ---
                [
                    'tracking_number' => 'GFC-DM18',
                    'sender' => $senderBerkah,
                    'recipient_name' => 'Pak Doni Prasetya',
                    'recipient_phone' => '081211002218',
                    'recipient_address' => 'Jl. Margonda Raya No. 210, Depok',
                    'province' => 'Jawa Barat',
                    'city' => 'Kota Depok',
                    'district' => 'Beji',
                    'village' => 'Kemiri Muka',
                    'payment_type' => 'COD',
                    'freight_payer' => 'SENDER',
                    'goods_value' => 2900000,
                    'freight_fee' => 400000,
                    'current_status' => 'Kendala',
                    'pickup_type' => 'Minta Dijemput Armada',
                    'payment_status' => Shipment::PAYMENT_UNPAID,
                    'freight_status' => Shipment::FREIGHT_UNPAID,
                    'disbursement_status' => Shipment::DISBURSEMENT_UNPAID_TO_SENDER,
                    'koli_status' => Koli::STATUS_DALAM_PERJALANAN,
                    'created_at' => $now->copy()->subDays(2)->setHour(16),
                    'items' => [
                        ['name' => 'Meja Konsol Ukir Gold', 'unit' => 'Unit', 'qty' => 1, 'koli' => 1],
                    ],
                ],
            ];

            $kolisByGroup = [
                'pickup' => [],
                'transit' => [],
                'done' => [],
            ];

            foreach ($scenarios as $sc) {
                $existing = Shipment::withoutGlobalScope('expedition')
                    ->where('tracking_number', $sc['tracking_number'])
                    ->first();

                if ($existing) {
                    continue;
                }

                $totalCod = $sc['payment_type'] === 'COD'
                    ? ($sc['freight_payer'] === 'RECIPIENT'
                        ? (float) $sc['goods_value'] + (float) $sc['freight_fee']
                        : (float) $sc['goods_value'])
                    : 0.0;

                $shipment = Shipment::withoutGlobalScope('expedition')->create([
                    'expedition_id' => $jeparaCargo->id,
                    'tracking_number' => $sc['tracking_number'],
                    'sender_id' => $sc['sender']->id,
                    'recipient_name' => $sc['recipient_name'],
                    'recipient_phone' => $sc['recipient_phone'],
                    'recipient_address' => $sc['recipient_address'],
                    'destination_province' => ['name' => $sc['province']],
                    'destination_city' => ['name' => $sc['city']],
                    'destination_district' => ['name' => $sc['district']],
                    'destination_village' => $sc['village'],
                    'payment_type' => $sc['payment_type'],
                    'freight_payer' => $sc['freight_payer'],
                    'goods_value' => $sc['goods_value'],
                    'freight_fee' => $sc['freight_fee'],
                    'total_cod' => $totalCod,
                    'payment_status' => $sc['payment_status'],
                    'payment_method' => $sc['payment_method'] ?? null,
                    'payment_notes' => $sc['payment_notes'] ?? null,
                    'driver_collected_at' => $sc['driver_collected_at'] ?? null,
                    'driver_collected_by' => $sc['driver_collected_by'] ?? null,
                    'payment_verified_at' => $sc['payment_verified_at'] ?? null,
                    'payment_verified_by' => $sc['payment_verified_by'] ?? null,
                    'freight_status' => $sc['freight_status'],
                    'freight_payment_method' => $sc['freight_payment_method'] ?? null,
                    'freight_paid_at' => $sc['freight_paid_at'] ?? null,
                    'freight_verified_by' => $sc['freight_verified_by'] ?? null,
                    'freight_notes' => $sc['freight_notes'] ?? null,
                    'disbursement_status' => $sc['disbursement_status'],
                    'current_status' => $sc['current_status'],
                    'pickup_type' => $sc['pickup_type'],
                    'current_warehouse_id' => $sc['warehouse_id'] ?? $whJepara->id,
                    'received_by_name' => $sc['received_by_name'] ?? null,
                    'delivered_at' => $sc['delivered_at'] ?? null,
                    'created_at' => $sc['created_at'],
                    'updated_at' => $sc['delivered_at'] ?? $sc['created_at'],
                ]);

                $totalKoli = collect($sc['items'])->sum('koli');
                $koliIdx = 1;
                $shipmentKolis = [];

                foreach ($sc['items'] as $it) {
                    ShipmentItem::create([
                        'shipment_id' => $shipment->id,
                        'name' => $it['name'],
                        'unit' => $it['unit'],
                        'qty' => $it['qty'],
                        'koli_per_item' => $it['koli'],
                    ]);

                    for ($k = 1; $k <= $it['koli']; $k++) {
                        $desc = "{$it['qty']} {$it['name']} ({$it['unit']})";
                        if ($it['koli'] > 1) {
                            $desc .= " (Bagian {$k}/{$it['koli']})";
                        }

                        $koli = Koli::create([
                            'shipment_id' => $shipment->id,
                            'koli_number' => $koliIdx,
                            'total_koli' => $totalKoli,
                            'barcode_id' => $shipment->tracking_number.'-K'.str_pad((string) $koliIdx, 2, '0', STR_PAD_LEFT),
                            'description' => $desc,
                            'physical_status' => $sc['koli_status'],
                        ]);
                        $shipmentKolis[] = $koli->id;
                        $koliIdx++;
                    }
                }

                // Tracking logs
                TrackingLog::create([
                    'shipment_id' => $shipment->id,
                    'status' => 'MENUNGGU_BARANG',
                    'location_desc' => 'Resi dibuat oleh Admin Jepara Cargo.',
                    'created_at' => $sc['created_at'],
                    'updated_at' => $sc['created_at'],
                ]);

                if ($sc['current_status'] !== 'MENUNGGU_BARANG') {
                    TrackingLog::create([
                        'shipment_id' => $shipment->id,
                        'status' => $sc['current_status'],
                        'location_desc' => match ($sc['current_status']) {
                            'Di Gudang' => 'Barang telah masuk Gudang Pusat Tahunan Jepara.',
                            'Dalam Perjalanan' => 'Barang dalam perjalanan menuju kota tujuan.',
                            'Kendala' => 'Kendala pengantaran: Penerima belum berada di lokasi, dijadwalkan ulang.',
                            'Selesai' => 'Barang diterima oleh '.($sc['received_by_name'] ?? $sc['recipient_name']).'.',
                            default => 'Status diperbarui.',
                        },
                        'created_at' => $sc['delivered_at'] ?? $sc['created_at']->copy()->addHours(4),
                        'updated_at' => $sc['delivered_at'] ?? $sc['created_at']->copy()->addHours(4),
                    ]);
                }

                if ($sc['koli_status'] === Koli::STATUS_MENUNGGU_PICKUP) {
                    $kolisByGroup['pickup'] = array_merge($kolisByGroup['pickup'], $shipmentKolis);
                } elseif ($sc['koli_status'] === Koli::STATUS_DALAM_PERJALANAN) {
                    $kolisByGroup['transit'] = array_merge($kolisByGroup['transit'], $shipmentKolis);
                } elseif ($sc['koli_status'] === Koli::STATUS_TERKIRIM) {
                    $kolisByGroup['done'] = array_merge($kolisByGroup['done'], $shipmentKolis);
                }

                // PaymentSettlement records
                if (! empty($sc['settlement_scope'])) {
                    PaymentSettlement::create([
                        'expedition_id' => $jeparaCargo->id,
                        'shipment_id' => $shipment->id,
                        'settlement_scope' => $sc['settlement_scope'],
                        'method' => $sc['settlement_method'],
                        'amount' => $totalCod,
                        'notes' => $sc['payment_notes'] ?? null,
                        'driver_id' => $sc['settlement_method'] === 'CASH_DRIVER_SETTLEMENT' ? $driverLintas->id : null,
                        'verified_by' => $sc['payment_verified_by'] ?? $financeUser->id,
                        'settled_at' => $sc['payment_verified_at'] ?? $now->copy()->subDay(),
                    ]);
                }

                if ($sc['freight_status'] === Shipment::FREIGHT_PAID && empty($sc['disbursement_ref'])) {
                    PaymentSettlement::create([
                        'expedition_id' => $jeparaCargo->id,
                        'shipment_id' => $shipment->id,
                        'settlement_scope' => 'FREIGHT',
                        'method' => $sc['freight_payment_method'] ?? 'TRANSFER_BOSS',
                        'amount' => (float) $sc['freight_fee'],
                        'notes' => $sc['freight_notes'] ?? 'Pelunasan ongkir terverifikasi',
                        'verified_by' => $sc['freight_verified_by'] ?? $financeUser->id,
                        'settled_at' => $sc['freight_paid_at'] ?? $now->copy()->subDay(),
                    ]);
                }

                // SenderDisbursement records
                if (! empty($sc['disbursement_ref'])) {
                    $deductedFreight = $sc['freight_payment_method'] === 'DEDUCTED_FROM_COD'
                        ? (float) $sc['freight_fee']
                        : 0.0;
                    $netAmount = max(0, (float) $sc['goods_value'] - $deductedFreight);

                    $disb = SenderDisbursement::firstOrCreate(
                        ['reference_number' => $sc['disbursement_ref']],
                        [
                            'expedition_id' => $jeparaCargo->id,
                            'sender_id' => $sc['sender']->id,
                            'total_goods_value' => (float) $sc['goods_value'],
                            'freight_deduction' => $deductedFreight,
                            'other_adjustment' => 0,
                            'net_amount' => $netAmount,
                            'method' => 'TRANSFER',
                            'notes' => 'Transfer pencairan tagihan mebel via BCA/BRI',
                            'is_advance' => false,
                            'disbursed_by' => $financeUser->id,
                            'disbursed_at' => $sc['disbursed_at'],
                        ]
                    );

                    SenderDisbursementItem::firstOrCreate(
                        [
                            'sender_disbursement_id' => $disb->id,
                            'shipment_id' => $shipment->id,
                        ],
                        [
                            'goods_value' => (float) $sc['goods_value'],
                            'freight_deducted' => $deductedFreight,
                            'net_amount' => $netAmount,
                        ]
                    );

                    if ($deductedFreight > 0) {
                        PaymentSettlement::create([
                            'expedition_id' => $jeparaCargo->id,
                            'shipment_id' => $shipment->id,
                            'settlement_scope' => 'FREIGHT',
                            'method' => 'DEDUCTED_FROM_COD',
                            'amount' => $deductedFreight,
                            'notes' => "Potong ongkir pada pencairan {$sc['disbursement_ref']}",
                            'verified_by' => $financeUser->id,
                            'settled_at' => $sc['disbursed_at'],
                        ]);
                    }
                }
            }

            // 6. Manifests for Jepara Cargo
            $manifestPickup = Manifest::withoutGlobalScope('expedition')->firstOrCreate(
                ['magic_link_token' => 'jpc-pickup-aktif-01'],
                [
                    'expedition_id' => $jeparaCargo->id,
                    'manifest_type' => 'PICKUP',
                    'driver_id' => $driverPickup->id,
                    'vehicle_name' => $driverPickup->vehicle_name,
                    'origin_warehouse_id' => $whJepara->id,
                    'status' => 'PREPARING',
                    'pickup_notes' => 'Penjemputan area Tahunan & Bawu',
                ]
            );
            if (! empty($kolisByGroup['pickup'])) {
                $manifestPickup->kolis()->syncWithoutDetaching($kolisByGroup['pickup']);
            }

            $manifestTransit = Manifest::withoutGlobalScope('expedition')->firstOrCreate(
                ['magic_link_token' => 'jpc-lintas-jakarta-01'],
                [
                    'expedition_id' => $jeparaCargo->id,
                    'manifest_type' => 'DELIVERY',
                    'driver_id' => $driverLintas->id,
                    'vehicle_name' => $driverLintas->vehicle_name,
                    'origin_warehouse_id' => $whJepara->id,
                    'destination_warehouse_id' => $whJakarta->id,
                    'status' => 'IN_TRANSIT',
                    'pickup_notes' => 'Rute Jepara → Jakarta Timur & Pusat',
                ]
            );
            if (! empty($kolisByGroup['transit'])) {
                $manifestTransit->kolis()->syncWithoutDetaching($kolisByGroup['transit']);
            }

            $manifestDone = Manifest::withoutGlobalScope('expedition')->firstOrCreate(
                ['magic_link_token' => 'jpc-lintas-selesai-01'],
                [
                    'expedition_id' => $jeparaCargo->id,
                    'manifest_type' => 'DELIVERY',
                    'driver_id' => $driverAgus->id,
                    'vehicle_name' => $driverAgus->vehicle_name,
                    'origin_warehouse_id' => $whJepara->id,
                    'destination_warehouse_id' => $whSurabaya->id,
                    'status' => 'SELESAI',
                    'pickup_notes' => 'Pengiriman Jabodetabek & Surabaya selesai',
                ]
            );
            if (! empty($kolisByGroup['done'])) {
                $manifestDone->kolis()->syncWithoutDetaching($kolisByGroup['done']);
            }
        });
    }

    protected function upsertDriver(
        User $user,
        int $expeditionId,
        string $role,
        string $nik,
        string $vehicleName,
        float $lat,
        float $lng
    ): Driver {
        $driver = Driver::withoutGlobalScope('expedition')->firstOrCreate(
            ['user_id' => $user->id],
            [
                'expedition_id' => $expeditionId,
                'name' => $user->name,
                'phone_number' => $user->phone,
                'vehicle_name' => $vehicleName,
                'nik' => $nik,
                'kyc_status' => 'VERIFIED',
                'is_blocked' => false,
            ]
        );

        $driver->forceFill([
            'expedition_id' => $expeditionId,
            'vehicle_name' => $driver->vehicle_name ?: $vehicleName,
            'nik' => $driver->nik ?: $nik,
            'kyc_status' => 'VERIFIED',
            'last_lat' => $lat,
            'last_lng' => $lng,
            'last_location_update' => now()->subMinutes(5),
        ])->save();

        if ($driver->vehicles()->count() === 0) {
            DriverVehicle::create([
                'driver_id' => $driver->id,
                'user_id' => $user->id,
                'name' => $vehicleName,
                'is_active' => true,
            ]);
        }

        DriverExpedition::firstOrCreate(
            [
                'driver_id' => $driver->id,
                'expedition_id' => $expeditionId,
            ],
            [
                'user_id' => $user->id,
                'role' => $role,
                'status' => 'ACTIVE',
                'partnered_at' => now()->subDays(14),
            ]
        );

        return $driver;
    }
}
