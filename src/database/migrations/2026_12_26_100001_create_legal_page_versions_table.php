<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The versions of the legal pages (core#1286): each text saved with changes, with who saved it, when, and the
 * page as it was shown that day. Rows are never deleted by the application. `changed_by` holds an account id
 * and nothing else, so anonymizing the account leaves an id that names nobody. No foreign key, on purpose: the
 * account may be erased and the history must stay.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('legal_page_versions', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->string('page', 60);
            // own: the text somebody wrote; assembled: a policy put together by the code and applied
            $table->string('kind', 20)->default('own');
            // before_history: the text the page had before there was a history; saved; restored; applied;
            // reviewed: the page showed something else with nobody saving it (a period, the analytics tool, a module)
            $table->string('reason', 20);
            // As written, with its labels
            $table->longText('content');
            // As the page showed it when it was saved: labels filled in and cleaned
            $table->longText('rendered');
            $table->boolean('published')->default(false);
            // Of what the page showed and whether it was published, kept as it was when saved: the daily review
            // compares what the page shows now with it, so it never loads the texts, and covering a datum of an
            // old version does not change it
            $table->string('fingerprint', 64);
            $table->uuid('changed_by')->nullable()->index();
            // A personal datum covered in this version afterwards: when and by which account, never what it said
            $table->timestamp('redacted_at')->nullable();
            $table->uuid('redacted_by')->nullable();
            $table->timestamp('created_at');

            $table->index(['page', 'created_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('legal_page_versions');
    }
};
