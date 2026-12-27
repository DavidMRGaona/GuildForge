<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Every time a personal datum was covered in a version of a legal page (core#1286): the day and the account, never what
 * it said nor what was looked for. `legal_page_versions.redacted_at` stays as the last of those days, so lists need no
 * other table. `redacted_by` could only hold one account and nothing ever wrote it: this table takes its place.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('legal_page_version_coverings', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignUuid('version_id')->constrained('legal_page_versions')->cascadeOnDelete();
            // An account id with no foreign key, like `changed_by`. Emptied when the account is erased
            $table->uuid('covered_by')->nullable()->index();
            $table->timestamp('covered_at');
        });

        Schema::table('legal_page_versions', function (Blueprint $table): void {
            $table->dropColumn('redacted_by');
        });
    }

    public function down(): void
    {
        Schema::table('legal_page_versions', function (Blueprint $table): void {
            $table->uuid('redacted_by')->nullable();
        });

        Schema::dropIfExists('legal_page_version_coverings');
    }
};
