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
            // before_history: the text the page had before there was a history; saved; restored; applied
            $table->string('reason', 20);
            // As written, with its labels
            $table->longText('content');
            // As the page showed it when it was saved: labels filled in and cleaned
            $table->longText('rendered');
            $table->boolean('published')->default(false);
            $table->uuid('changed_by')->nullable()->index();
            $table->timestamp('created_at');

            $table->index(['page', 'created_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('legal_page_versions');
    }
};
