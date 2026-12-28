<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('razorpay_webhook_events', function (Blueprint $table) {
            $table->id();
            $table->foreignId('payment_account_id')->constrained()->cascadeOnDelete();
            $table->string('environment', 16);
            $table->string('event_id', 128);
            // Hash the ID for case-sensitive uniqueness on MySQL collations,
            // and deduplicate identical signed bodies even if the header changes.
            $table->char('event_id_hash', 64);
            $table->char('body_hash', 64);
            $table->string('event_type', 32);
            $table->string('provider_order_id', 90);
            $table->string('provider_payment_id', 90);
            $table->unsignedBigInteger('amount_minor');
            $table->string('currency', 3);
            $table->string('status', 16)->default('pending');
            $table->unsignedInteger('attempts')->default(0);
            $table->timestamp('available_at');
            $table->timestamp('dispatch_after');
            $table->uuid('processing_token')->nullable();
            $table->timestamp('processing_until')->nullable();
            $table->timestamp('processed_at')->nullable();
            $table->string('last_error', 64)->nullable();
            $table->timestamps();

            $table->unique(['payment_account_id', 'environment', 'event_id_hash'], 'rzp_event_identity_unique');
            $table->unique(['payment_account_id', 'environment', 'body_hash'], 'rzp_event_body_unique');
            $table->index(['status', 'dispatch_after', 'id'], 'rzp_event_dispatch_due');
        });
    }

    public function down(): void
    {
        if (Schema::hasTable('razorpay_webhook_events') && DB::table('razorpay_webhook_events')->exists()) {
            throw new RuntimeException('Retained Razorpay webhook events exist. Export and reconcile events before removing this table.');
        }
        Schema::dropIfExists('razorpay_webhook_events');
    }
};
