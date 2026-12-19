<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('drivers', function (Blueprint $table) {
            $table->string('nik', 32)->nullable()->after('phone_number');
            $table->string('ktp_photo_path')->nullable()->after('nik');
            $table->string('selfie_photo_path')->nullable()->after('ktp_photo_path');
            $table->string('kyc_status')->default('PENDING')->after('selfie_photo_path');
        });
    }

    public function down(): void
    {
        Schema::table('drivers', function (Blueprint $table) {
            $table->dropColumn(['nik', 'ktp_photo_path', 'selfie_photo_path', 'kyc_status']);
        });
    }
};
