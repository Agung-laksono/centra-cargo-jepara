<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('recipients', function (Blueprint $table) {
            $table->id();
            $table->foreignId('expedition_id')->nullable()->constrained('expeditions')->nullOnDelete();
            $table->string('name');
            $table->string('phone');
            $table->string('normalized_phone')->index();
            $table->text('address')->nullable();
            $table->string('address_hash', 40)->nullable();
            $table->text('maps_url')->nullable();
            $table->json('destination_province')->nullable();
            $table->json('destination_city')->nullable();
            $table->json('destination_district')->nullable();
            $table->string('destination_village')->nullable();
            $table->decimal('latitude', 10, 7)->nullable();
            $table->decimal('longitude', 10, 7)->nullable();
            $table->timestamps();

            $table->index(['expedition_id', 'normalized_phone']);
            $table->index(['expedition_id', 'normalized_phone', 'address_hash'], 'recipients_exp_phone_addr_idx');
            $table->index(['expedition_id', 'name']);
        });

        Schema::table('shipments', function (Blueprint $table) {
            if (! Schema::hasColumn('shipments', 'recipient_id')) {
                $table->foreignId('recipient_id')->nullable()->after('sender_id')->constrained('recipients')->nullOnDelete();
            }
        });

        // Backfill data penerima lama dari shipments (unik per ekspedisi + nomor HP + alamat ternormalisasi)
        $shipments = DB::table('shipments')
            ->whereNotNull('recipient_name')
            ->orderByDesc('created_at')
            ->orderByDesc('id')
            ->get();

        $masterIndex = [];
        $now = now();

        foreach ($shipments as $shipment) {
            $digits = preg_replace('/\D+/', '', (string) $shipment->recipient_phone);
            if (str_starts_with($digits, '62')) {
                $digits = '0'.substr($digits, 2);
            }

            $addrNorm = trim((string) preg_replace('/[^\p{L}\p{N}]+/u', ' ', mb_strtolower((string) $shipment->recipient_address)));
            if ($addrNorm === '') {
                $city = is_string($shipment->destination_city) ? json_decode($shipment->destination_city, true) : null;
                $dist = is_string($shipment->destination_district) ? json_decode($shipment->destination_district, true) : null;
                $addrNorm = mb_strtolower(trim(($dist['name'] ?? '').' '.($city['name'] ?? '')));
            }
            $addrHash = sha1($addrNorm);

            $expKey = $shipment->expedition_id ?? 'global';
            $dedupeKey = $digits !== ''
                ? "{$expKey}|phone|{$digits}|addr|{$addrHash}"
                : "{$expKey}|name|".mb_strtolower(trim((string) $shipment->recipient_name))."|addr|{$addrHash}";

            if (! isset($masterIndex[$dedupeKey])) {
                $recipientId = DB::table('recipients')->insertGetId([
                    'expedition_id' => $shipment->expedition_id,
                    'name' => trim((string) $shipment->recipient_name),
                    'phone' => trim((string) $shipment->recipient_phone),
                    'normalized_phone' => $digits,
                    'address' => $shipment->recipient_address,
                    'address_hash' => $addrHash,
                    'maps_url' => $shipment->recipient_maps_url,
                    'destination_province' => $shipment->destination_province,
                    'destination_city' => $shipment->destination_city,
                    'destination_district' => $shipment->destination_district,
                    'destination_village' => $shipment->destination_village,
                    'latitude' => $shipment->latitude,
                    'longitude' => $shipment->longitude,
                    'created_at' => $shipment->created_at ?? $now,
                    'updated_at' => $shipment->updated_at ?? $now,
                ]);
                $masterIndex[$dedupeKey] = $recipientId;
            }

            DB::table('shipments')
                ->where('id', $shipment->id)
                ->update(['recipient_id' => $masterIndex[$dedupeKey]]);
        }
    }

    public function down(): void
    {
        Schema::table('shipments', function (Blueprint $table) {
            if (Schema::hasColumn('shipments', 'recipient_id')) {
                $table->dropConstrainedForeignId('recipient_id');
            }
        });

        Schema::dropIfExists('recipients');
    }
};
