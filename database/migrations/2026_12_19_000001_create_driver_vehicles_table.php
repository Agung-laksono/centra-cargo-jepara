<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('driver_vehicles', function (Blueprint $table) {
            $table->id();
            $table->foreignId('driver_id')->constrained('drivers')->cascadeOnDelete();
            $table->foreignId('user_id')->nullable()->constrained('users')->cascadeOnDelete();
            $table->string('name');
            $table->boolean('is_active')->default(false);
            $table->timestamps();
        });

        Schema::table('manifests', function (Blueprint $table) {
            $table->string('vehicle_name')->nullable()->after('driver_id');
        });

        // Backfill existing drivers' current vehicle_name into driver_vehicles
        $now = now();
        $drivers = DB::table('drivers')->select('id', 'user_id', 'vehicle_name')->get();
        foreach ($drivers as $driver) {
            if (! empty($driver->vehicle_name)) {
                DB::table('driver_vehicles')->insert([
                    'driver_id' => $driver->id,
                    'user_id' => $driver->user_id,
                    'name' => $driver->vehicle_name,
                    'is_active' => true,
                    'created_at' => $now,
                    'updated_at' => $now,
                ]);
            }
        }
    }

    public function down(): void
    {
        Schema::table('manifests', function (Blueprint $table) {
            $table->dropColumn('vehicle_name');
        });

        Schema::dropIfExists('driver_vehicles');
    }
};
