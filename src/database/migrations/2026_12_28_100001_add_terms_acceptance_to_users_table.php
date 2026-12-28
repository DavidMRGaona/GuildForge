<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * When each account accepted the terms on being created, and which version of `legal_page_versions` was in force
 * (core#1308). Null for the accounts from before, for those the administration creates and where nothing was asked:
 * nobody is given an acceptance they did not make. No foreign key, on purpose, like `changed_by` there: the day stays
 * even if a version goes.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table): void {
            $table->timestamp('terms_accepted_at')->nullable();
            $table->uuid('terms_version_id')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('users', function (Blueprint $table): void {
            $table->dropColumn(['terms_accepted_at', 'terms_version_id']);
        });
    }
};
