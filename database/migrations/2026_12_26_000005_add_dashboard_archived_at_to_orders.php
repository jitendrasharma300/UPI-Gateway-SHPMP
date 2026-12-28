<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('orders', function (Blueprint $table) {
            $table->timestamp('dashboard_archived_at')->nullable();
            $table->index(['user_id', 'environment', 'dashboard_archived_at'], 'orders_dashboard_archive_idx');
        });
    }

    public function down(): void
    {
        if (DB::table('orders')->whereNotNull('dashboard_archived_at')->exists()) {
            throw new RuntimeException('Deleted order history exists. Do not remove its archive marker.');
        }

        Schema::table('orders', function (Blueprint $table) {
            $table->dropIndex('orders_dashboard_archive_idx');
            $table->dropColumn('dashboard_archived_at');
        });
    }
};
