<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('razorpay_webhook_events', function (Blueprint $table) {
            $table->string('provider_order_id', 90)->nullable()->change();
            $table->string('provider_qr_id', 90)->nullable();
        });
    }

    public function down(): void
    {
        if (DB::table('razorpay_webhook_events')->whereNotNull('provider_qr_id')->exists()
            || DB::table('razorpay_webhook_events')->whereNull('provider_order_id')->exists()) {
            throw new RuntimeException('Retained Razorpay QR webhook events exist; reconcile and export them before rollback.');
        }
        Schema::table('razorpay_webhook_events', function (Blueprint $table) {
            $table->dropColumn('provider_qr_id');
            $table->string('provider_order_id', 90)->nullable(false)->change();
        });
    }
};
