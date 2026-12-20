<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('senders', function (Blueprint $table) {
            $table->string('bank_name')->nullable()->after('maps_url');
            $table->string('bank_account_number')->nullable()->after('bank_name');
            $table->string('bank_account_name')->nullable()->after('bank_account_number');
        });

        Schema::table('shipments', function (Blueprint $table) {
            $table->string('freight_payer', 20)->default('SENDER')->after('payment_type');
            $table->string('payment_method', 40)->nullable()->after('payment_status');
            $table->string('payment_proof_path')->nullable()->after('payment_method');
            $table->timestamp('driver_collected_at')->nullable()->after('payment_proof_path');
            $table->foreignId('driver_collected_by')->nullable()->after('driver_collected_at')->constrained('users')->nullOnDelete();
            $table->timestamp('payment_verified_at')->nullable()->after('driver_collected_by');
            $table->foreignId('payment_verified_by')->nullable()->after('payment_verified_at')->constrained('users')->nullOnDelete();
            $table->text('payment_notes')->nullable()->after('payment_verified_by');

            $table->string('freight_status', 30)->default('UNPAID')->after('payment_notes');
            $table->string('freight_payment_method', 40)->nullable()->after('freight_status');
            $table->string('freight_proof_path')->nullable()->after('freight_payment_method');
            $table->timestamp('freight_paid_at')->nullable()->after('freight_proof_path');
            $table->foreignId('freight_verified_by')->nullable()->after('freight_paid_at')->constrained('users')->nullOnDelete();
            $table->text('freight_notes')->nullable()->after('freight_verified_by');

            $table->string('disbursement_status', 30)->default('NOT_APPLICABLE')->after('freight_notes');
        });

        Schema::create('payment_settlements', function (Blueprint $table) {
            $table->id();
            $table->foreignId('expedition_id')->nullable()->constrained('expeditions')->nullOnDelete();
            $table->foreignId('shipment_id')->constrained('shipments')->cascadeOnDelete();
            $table->string('settlement_scope', 20)->default('COD'); // COD, FREIGHT
            $table->string('method', 40); // CASH_DRIVER_SETTLEMENT, TRANSFER_BOSS, CASH_OFFICE, DEDUCTED_FROM_COD
            $table->decimal('amount', 15, 2)->default(0);
            $table->string('proof_path')->nullable();
            $table->text('notes')->nullable();
            $table->foreignId('driver_id')->nullable()->constrained('drivers')->nullOnDelete();
            $table->foreignId('verified_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('settled_at');
            $table->timestamps();
        });

        Schema::create('sender_disbursements', function (Blueprint $table) {
            $table->id();
            $table->foreignId('expedition_id')->nullable()->constrained('expeditions')->nullOnDelete();
            $table->foreignId('sender_id')->constrained('senders')->cascadeOnDelete();
            $table->string('reference_number')->unique();
            $table->decimal('total_goods_value', 15, 2)->default(0);
            $table->decimal('freight_deduction', 15, 2)->default(0);
            $table->decimal('other_adjustment', 15, 2)->default(0);
            $table->decimal('net_amount', 15, 2)->default(0);
            $table->string('method', 30)->default('TRANSFER'); // TRANSFER, CASH
            $table->string('proof_path')->nullable();
            $table->text('notes')->nullable();
            $table->boolean('is_advance')->default(false);
            $table->foreignId('disbursed_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('disbursed_at');
            $table->timestamps();
        });

        Schema::create('sender_disbursement_items', function (Blueprint $table) {
            $table->id();
            $table->foreignId('sender_disbursement_id')->constrained('sender_disbursements')->cascadeOnDelete();
            $table->foreignId('shipment_id')->constrained('shipments')->cascadeOnDelete();
            $table->decimal('goods_value', 15, 2)->default(0);
            $table->decimal('freight_deducted', 15, 2)->default(0);
            $table->decimal('net_amount', 15, 2)->default(0);
            $table->timestamps();
        });

        // Backfill data resi lama secara aman
        DB::table('shipments')
            ->where('goods_value', '>', 0)
            ->update(['disbursement_status' => 'UNPAID_TO_SENDER']);

        DB::table('shipments')
            ->where('payment_type', 'COD')
            ->whereColumn('total_cod', '>', 'goods_value')
            ->where('freight_fee', '>', 0)
            ->update(['freight_payer' => 'RECIPIENT']);

        DB::table('shipments')
            ->where('payment_type', 'PREPAID')
            ->update(['payment_status' => 'NOT_APPLICABLE']);
    }

    public function down(): void
    {
        Schema::dropIfExists('sender_disbursement_items');
        Schema::dropIfExists('sender_disbursements');
        Schema::dropIfExists('payment_settlements');

        Schema::table('shipments', function (Blueprint $table) {
            $table->dropConstrainedForeignId('driver_collected_by');
            $table->dropConstrainedForeignId('payment_verified_by');
            $table->dropConstrainedForeignId('freight_verified_by');
            $table->dropColumn([
                'freight_payer',
                'payment_method',
                'payment_proof_path',
                'driver_collected_at',
                'payment_verified_at',
                'payment_notes',
                'freight_status',
                'freight_payment_method',
                'freight_proof_path',
                'freight_paid_at',
                'freight_notes',
                'disbursement_status',
            ]);
        });

        Schema::table('senders', function (Blueprint $table) {
            $table->dropColumn(['bank_name', 'bank_account_number', 'bank_account_name']);
        });
    }
};
