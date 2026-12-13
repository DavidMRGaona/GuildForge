<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Blocks and «Quién puede escribirme» of private messaging (core#903). A block is one-way and
 * silent, and counts only in free conversations. No preference row means `anyone`.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('messaging_blocks', function (Blueprint $table): void {
            $table->uuid('blocker_user_id');
            $table->foreign('blocker_user_id')->references('id')->on('users')->cascadeOnDelete();
            $table->uuid('blocked_user_id');
            $table->foreign('blocked_user_id')->references('id')->on('users')->cascadeOnDelete();
            $table->timestamp('created_at')->nullable();

            $table->primary(['blocker_user_id', 'blocked_user_id']);
            $table->index('blocked_user_id');
        });

        Schema::create('messaging_preferences', function (Blueprint $table): void {
            $table->uuid('user_id')->primary();
            $table->foreign('user_id')->references('id')->on('users')->cascadeOnDelete();
            // WhoCanWrite
            $table->string('who_can_write', 32)->default('anyone');
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('messaging_preferences');
        Schema::dropIfExists('messaging_blocks');
    }
};
