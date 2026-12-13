<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Reports of private messages (core#906): the moderation sees only the frozen copy in `context`
        Schema::create('messaging_reports', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->uuid('message_id')->nullable();
            $table->foreign('message_id')->references('id')->on('messaging_entries')->nullOnDelete();
            $table->uuid('message_author_id')->nullable();
            $table->foreign('message_author_id')->references('id')->on('users')->nullOnDelete();
            $table->uuid('reporter_id');
            $table->foreign('reporter_id')->references('id')->on('users')->cascadeOnDelete();
            $table->string('reason', 32);
            $table->string('note', 500)->nullable();
            // The message and up to three before and three after, as they were when reported
            $table->json('context');
            $table->string('resolution', 16)->nullable();
            $table->uuid('resolved_by')->nullable();
            $table->foreign('resolved_by')->references('id')->on('users')->nullOnDelete();
            $table->timestamp('resolved_at')->nullable();
            $table->timestamp('created_at')->nullable();

            $table->index(['resolution', 'created_at']);
            $table->index(['message_id', 'resolution']);
            $table->index('reporter_id');
            $table->index('message_author_id');
        });

        // Private messages taken from an account for a while (core#906): it reads, it does not write
        Schema::create('messaging_restrictions', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->uuid('user_id');
            $table->foreign('user_id')->references('id')->on('users')->cascadeOnDelete();
            $table->timestamp('until');
            $table->uuid('by')->nullable();
            $table->foreign('by')->references('id')->on('users')->nullOnDelete();
            $table->string('reason', 500)->nullable();
            $table->timestamp('created_at')->nullable();

            $table->index(['user_id', 'until']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('messaging_restrictions');
        Schema::dropIfExists('messaging_reports');
    }
};
