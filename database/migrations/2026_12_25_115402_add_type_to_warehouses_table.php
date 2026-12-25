<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::table('warehouses', function (Blueprint $table) {
            $table->string('type', 20)->default('DROP')->after('name');
        });

        // Tandai gudang pertama pada setiap ekspedisi sebagai Gudang Utama (MAIN)
        $firstWarehouseIds = DB::table('warehouses')
            ->selectRaw('MIN(id) as id')
            ->groupBy('expedition_id')
            ->pluck('id');

        if ($firstWarehouseIds->isNotEmpty()) {
            DB::table('warehouses')
                ->whereIn('id', $firstWarehouseIds)
                ->update(['type' => 'MAIN']);
        }
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('warehouses', function (Blueprint $table) {
            $table->dropColumn('type');
        });
    }
};
