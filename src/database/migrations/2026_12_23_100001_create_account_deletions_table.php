<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Accounts waiting to be anonymized (core#1057): deactivated when the deletion was asked for, their
 * personal data goes at `due_at`, fixed then. The row goes when the deletion is cancelled, when the
 * account is restored and once it is anonymized. `id` is in the signed link that cancels it.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('account_deletions', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignUuid('user_id')->unique()->constrained('users')->cascadeOnDelete();
            $table->string('reason', 20);
            $table->timestamp('requested_at');
            $table->timestamp('due_at')->index();
            $table->timestamp('modules_reminded_at')->nullable();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('account_deletions');
    }
};
