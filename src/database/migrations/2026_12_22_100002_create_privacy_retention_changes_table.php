<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The history of the retention periods (core#1056): who changed which period, when, and its value
 * in force before and after (null while switched off). No foreign key on purpose: entries outlive
 * the account that made them.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('privacy_retention_changes', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->string('period', 64);
            $table->unsignedInteger('previous_amount')->nullable();
            $table->unsignedInteger('new_amount')->nullable();
            $table->uuid('actor_id')->nullable()->index();
            $table->timestamp('created_at')->index();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('privacy_retention_changes');
    }
};
