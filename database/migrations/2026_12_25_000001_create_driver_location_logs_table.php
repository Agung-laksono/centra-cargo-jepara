<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('driver_location_logs', function (Blueprint $table) {
            $table->id();
            $table->foreignId('driver_id')->constrained('drivers')->cascadeOnDelete();
            $table->foreignId('manifest_id')->nullable()->constrained('manifests')->nullOnDelete();
            $table->foreignId('expedition_id')->nullable()->constrained('expeditions')->nullOnDelete();
            $table->decimal('lat', 10, 7);
            $table->decimal('lng', 11, 7);
            $table->timestamp('recorded_at')->index();

            $table->index(['driver_id', 'recorded_at']);
            $table->index(['manifest_id', 'recorded_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('driver_location_logs');
    }
};
