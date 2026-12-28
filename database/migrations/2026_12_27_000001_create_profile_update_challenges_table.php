<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('profile_update_challenges', function (Blueprint $table) {
            // One outstanding challenge across all sessions of an account.
            $table->foreignId('user_id')->primary()->constrained()->cascadeOnDelete();
            $table->char('challenge_id', 32)->unique();
            $table->char('session_digest', 64);
            $table->char('identity_digest', 64);
            $table->char('code_digest', 64)->nullable();
            $table->text('pending_profile')->nullable();
            $table->unsignedTinyInteger('attempts')->default(0);
            $table->timestamp('issued_at');
            $table->timestamp('sent_at')->nullable();
            $table->timestamp('expires_at')->index();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('profile_update_challenges');
    }
};
