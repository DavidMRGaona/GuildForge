<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * What the administration did with somebody's personal data (core#1059), to be able to show that a request
 * was answered: who did it, when, and to whom, told by the account's id and a keyed fingerprint of the
 * address, never the address itself. No foreign keys on purpose: entries outlive both accounts, until
 * their own retention period ends.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('personal_data_requests', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->string('action', 16);
            $table->uuid('actor_id')->nullable()->index();
            $table->uuid('user_id')->nullable()->index();
            $table->string('address_mark', 64)->nullable()->index();
            // Source key, until when (null without an end) and whether somebody has to look into it
            $table->json('kept');
            // Modules the action did not reach, by what they were: inactive, uninstalled, undeclared
            $table->json('modules_left_out');
            $table->timestamp('created_at')->index();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('personal_data_requests');
    }
};
