<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('api_secret_reveal_challenges', function (Blueprint $table) {
            // One challenge across environments and sessions per account.
            $table->foreignId('user_id')->primary()->constrained()->cascadeOnDelete();
            $table->char('challenge_id', 32)->unique();
            $table->string('environment', 7);
            $table->char('session_digest', 64);
            $table->char('identity_digest', 64);
            $table->char('code_digest', 64)->nullable();
            $table->unsignedTinyInteger('attempts')->default(0);
            $table->timestamp('issued_at');
            $table->timestamp('sent_at')->nullable();
            $table->timestamp('expires_at')->index();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('api_secret_reveal_challenges');
    }
};
