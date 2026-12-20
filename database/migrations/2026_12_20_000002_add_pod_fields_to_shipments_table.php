<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('shipments', function (Blueprint $table) {
            $table->string('pod_photo_path')->nullable()->after('current_status');
            $table->string('received_by_name')->nullable()->after('pod_photo_path');
            $table->timestamp('delivered_at')->nullable()->after('received_by_name');
        });
    }

    public function down(): void
    {
        Schema::table('shipments', function (Blueprint $table) {
            $table->dropColumn(['pod_photo_path', 'received_by_name', 'delivered_at']);
        });
    }
};
