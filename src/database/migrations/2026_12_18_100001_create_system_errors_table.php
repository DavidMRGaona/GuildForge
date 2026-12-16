<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Server errors grouped by fingerprint (core#955). Never the exception's message, its trace, the
 * request, the session or the account: only where it happened and how often.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('system_errors', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            // SHA-256 of class, file and line
            $table->string('fingerprint', 64)->unique();
            $table->string('exception_class', 255);
            // Relative to the application's root: the first file of the site's own code it went through
            $table->string('file', 255);
            $table->unsignedInteger('line');
            // Where it was thrown, when that is outside the site's own code (a `vendor` file), relative too
            $table->string('origin_file', 255)->nullable();
            $table->unsignedInteger('origin_line')->nullable();
            // `core` or the module the file belongs to
            $table->string('module', 64)->index();
            // Where it last happened: route, job or command, by name only
            $table->string('context_type', 16)->nullable();
            $table->string('context', 255)->nullable();
            $table->unsignedBigInteger('occurrences')->default(1);
            // Occurrences already told (the first notice, the daily summary)
            $table->unsignedBigInteger('summarized_occurrences')->default(1);
            $table->string('status', 16)->default('open')->index();
            // `new` or `returned` until the sweep tells it
            $table->string('pending_notice', 16)->nullable()->index();
            $table->timestamp('notified_at')->nullable()->index();
            $table->timestamp('first_seen_at');
            $table->timestamp('last_seen_at')->index();
            $table->timestamp('status_changed_at')->nullable();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('system_errors');
    }
};
