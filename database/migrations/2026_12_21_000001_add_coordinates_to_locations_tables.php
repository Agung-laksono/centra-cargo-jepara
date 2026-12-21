<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('shipments', function (Blueprint $table) {
            if (! Schema::hasColumn('shipments', 'recipient_maps_url')) {
                $table->text('recipient_maps_url')->nullable()->after('recipient_address');
            }
            if (! Schema::hasColumn('shipments', 'latitude')) {
                $table->decimal('latitude', 10, 7)->nullable()->after('recipient_maps_url');
            }
            if (! Schema::hasColumn('shipments', 'longitude')) {
                $table->decimal('longitude', 10, 7)->nullable()->after('latitude');
            }
        });

        Schema::table('senders', function (Blueprint $table) {
            if (! Schema::hasColumn('senders', 'latitude')) {
                $table->decimal('latitude', 10, 7)->nullable()->after('maps_url');
            }
            if (! Schema::hasColumn('senders', 'longitude')) {
                $table->decimal('longitude', 10, 7)->nullable()->after('latitude');
            }
        });

        Schema::table('warehouses', function (Blueprint $table) {
            if (! Schema::hasColumn('warehouses', 'latitude')) {
                $table->decimal('latitude', 10, 7)->nullable()->after('maps_url');
            }
            if (! Schema::hasColumn('warehouses', 'longitude')) {
                $table->decimal('longitude', 10, 7)->nullable()->after('latitude');
            }
        });
    }

    public function down(): void
    {
        Schema::table('shipments', function (Blueprint $table) {
            $cols = array_filter(['recipient_maps_url', 'latitude', 'longitude'], fn ($c) => Schema::hasColumn('shipments', $c));
            if ($cols !== []) {
                $table->dropColumn($cols);
            }
        });

        Schema::table('senders', function (Blueprint $table) {
            $cols = array_filter(['latitude', 'longitude'], fn ($c) => Schema::hasColumn('senders', $c));
            if ($cols !== []) {
                $table->dropColumn($cols);
            }
        });

        Schema::table('warehouses', function (Blueprint $table) {
            $cols = array_filter(['latitude', 'longitude'], fn ($c) => Schema::hasColumn('warehouses', $c));
            if ($cols !== []) {
                $table->dropColumn($cols);
            }
        });
    }
};
