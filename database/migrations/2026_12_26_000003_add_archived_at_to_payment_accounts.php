<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('payment_accounts', function (Blueprint $table) {
            $table->timestamp('archived_at')->nullable();
        });
    }

    public function down(): void
    {
        // Removing the marker must not silently restore archived accounts.
        if (DB::table('payment_accounts')->whereNotNull('archived_at')->exists()) {
            throw new RuntimeException('Cannot remove the archive marker while archived payment accounts exist.');
        }

        Schema::table('payment_accounts', function (Blueprint $table) {
            $table->dropColumn('archived_at');
        });
    }
};
