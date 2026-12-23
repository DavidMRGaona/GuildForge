<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Copies of their data people asked for (core#1058): when, where the ZIP is on the private disk while
 * it can be downloaded, and which sources failed when it could not be prepared (keys only). Rows go
 * with their file a week later, and with the account.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('personal_data_exports', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignUuid('user_id')->constrained('users')->cascadeOnDelete();
            $table->string('status', 16);
            $table->timestamp('requested_at');
            $table->timestamp('ready_at')->nullable();
            $table->timestamp('expires_at')->nullable()->index();
            $table->string('file', 64)->nullable();
            // Which password it was asked for with, as a keyed fingerprint: with another one it is worth nothing
            $table->string('password_mark', 64)->nullable();
            $table->json('inactive_modules')->nullable();
            $table->json('undeclared_modules')->nullable();
            $table->json('failed_sources')->nullable();
            $table->timestamps();

            $table->index(['user_id', 'requested_at']);
            $table->index(['status', 'requested_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('personal_data_exports');
    }
};
