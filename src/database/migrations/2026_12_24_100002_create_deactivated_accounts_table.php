<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * What is known of the accounts the administration deactivated besides when (core#1265): when somebody last
 * chose to keep one, and when the administration was told that it is about to be anonymized (`erases_at`, not
 * before that moment), written only when that notice left. An account without a row is one of them all the
 * same. The row goes when the account is restored, deactivated again or anonymized.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('deactivated_accounts', function (Blueprint $table): void {
            $table->foreignUuid('user_id')->primary()->constrained('users')->cascadeOnDelete();
            $table->timestamp('kept_at')->nullable();
            $table->timestamp('notice_sent_at')->nullable();
            $table->timestamp('erases_at')->nullable();
            $table->timestamp('notice_undelivered_at')->nullable();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('deactivated_accounts');
    }
};
