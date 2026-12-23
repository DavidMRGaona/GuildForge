<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Accounts warned that nobody uses them (core#1060), written only when the mail left. `leaves_at` is the
 * day the mail names. Without a row that still counts, no account is deactivated for lack of use. The row
 * goes when the account is used, deactivated, restored or anonymized.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('account_inactivity_notices', function (Blueprint $table): void {
            $table->foreignUuid('user_id')->primary()->constrained('users')->cascadeOnDelete();
            $table->timestamp('sent_at');
            $table->timestamp('leaves_at');
            $table->timestamp('undelivered_at')->nullable();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('account_inactivity_notices');
    }
};
