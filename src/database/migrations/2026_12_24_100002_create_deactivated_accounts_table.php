<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * What is known of the accounts the administration deactivated besides when (core#1265): when somebody last
 * chose to keep one, and which notice told the administration that it is about to be anonymized (`erases_at`,
 * not before that moment). An account without a row is one of them all the same. The row goes when the
 * account is restored, deactivated again or anonymized.
 *
 * Each notice is one for many accounts, and is worth something only once `sent_at` is set. `mails` are the
 * rows of the mail log that tell later whether it bounced.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('deactivated_account_notices', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->timestamp('created_at');
            $table->timestamp('sent_at')->nullable();
            $table->json('mails')->nullable();
            $table->timestamp('arrived_at')->nullable();
            $table->timestamp('undelivered_at')->nullable();
        });

        Schema::create('deactivated_accounts', function (Blueprint $table): void {
            $table->foreignUuid('user_id')->primary()->constrained('users')->cascadeOnDelete();
            $table->timestamp('kept_at')->nullable();
            $table->foreignUuid('notice_id')->nullable()->index()->constrained('deactivated_account_notices')->nullOnDelete();
            $table->timestamp('erases_at')->nullable();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('deactivated_accounts');
        Schema::dropIfExists('deactivated_account_notices');
    }
};
