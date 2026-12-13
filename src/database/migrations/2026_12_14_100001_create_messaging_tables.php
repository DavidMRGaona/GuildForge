<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Private messaging (core#902): conversations between people, and later about something a module
 * owns. Only the participants read a conversation; nothing here is indexed, logged or shown in the
 * panel. Blocks, preferences, reports and restrictions come with their own issues.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('messaging_conversations', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            // ConversationKind: free (people) or context (a module's thing)
            $table->string('kind', 16);
            // `<module>.<thing>` and the thing's id, only for context conversations. One conversation
            // per thing: free conversations leave both null, and NULLs never clash in a unique index
            // (PostgreSQL and SQLite alike), so this works as the partial index `kind = context`.
            $table->string('context_type', 64)->nullable();
            $table->string('context_id', 191)->nullable();
            $table->unique(['context_type', 'context_id']);
            // Optional, only in free conversations
            $table->string('title', 120)->nullable();
            // ConversationStatus; a closed one is read only, with the module's reason key
            $table->string('status', 16)->default('open');
            $table->string('closed_reason', 64)->nullable();
            $table->timestamp('closed_at')->nullable();
            // Every entry, and messages only: a note leaves nothing unread
            $table->unsignedInteger('last_number')->default(0);
            $table->unsignedInteger('last_message_number')->default(0);
            $table->timestamp('last_activity_at')->nullable();
            $table->uuid('created_by')->nullable();
            $table->foreign('created_by')->references('id')->on('users')->nullOnDelete();
            $table->timestamps();

            $table->index(['status', 'closed_at']);
        });

        Schema::create('messaging_participants', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->uuid('conversation_id');
            $table->foreign('conversation_id')->references('id')->on('messaging_conversations')->cascadeOnDelete();
            // ParticipantKind: an account, or a party a module resolves into its members
            $table->string('kind', 16);
            $table->uuid('user_id')->nullable();
            $table->foreign('user_id')->references('id')->on('users')->cascadeOnDelete();
            $table->string('party_type', 64)->nullable();
            $table->string('party_id', 191)->nullable();
            $table->timestamp('joined_at');

            $table->unique(['conversation_id', 'user_id']);
            $table->unique(['conversation_id', 'party_type', 'party_id']);
            $table->index('user_id');
            $table->index(['party_type', 'party_id']);
        });

        Schema::create('messaging_reads', function (Blueprint $table): void {
            $table->uuid('conversation_id');
            $table->foreign('conversation_id')->references('id')->on('messaging_conversations')->cascadeOnDelete();
            $table->uuid('user_id');
            $table->foreign('user_id')->references('id')->on('users')->cascadeOnDelete();
            // Number of the last entry shown to the reader; it only goes up
            $table->unsignedInteger('read_through')->default(0);
            // Number of the last message the reader was told about (core#904)
            $table->unsignedInteger('notified_through')->nullable();

            $table->primary(['conversation_id', 'user_id']);
            $table->index('user_id');
        });

        Schema::create('messaging_entries', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->uuid('conversation_id');
            $table->foreign('conversation_id')->references('id')->on('messaging_conversations')->cascadeOnDelete();
            // Taken under a lock of the conversation's row, in the same transaction as the entry
            $table->unsignedInteger('number');
            // EntryKind: message, or a note (added, left, closed)
            $table->string('kind', 16);
            // Who signs: an account or a party. Null in notes
            $table->uuid('participant_id')->nullable();
            $table->foreign('participant_id')->references('id')->on('messaging_participants')->nullOnDelete();
            // The account that wrote it; never sent to the other side when a party signs
            $table->uuid('author_user_id')->nullable();
            $table->foreign('author_user_id')->references('id')->on('users')->nullOnDelete();
            // Who was added or who left, in notes
            $table->uuid('subject_user_id')->nullable();
            $table->foreign('subject_user_id')->references('id')->on('users')->nullOnDelete();
            // Plain text (MessageBody); emptied when deleted, hidden or anonymized
            $table->text('body')->nullable();
            $table->timestamp('created_at')->nullable();
            // State marks, not SoftDeletes: the entry stays in its place
            $table->timestamp('deleted_at')->nullable();
            $table->timestamp('hidden_at')->nullable();
            $table->string('hidden_reason', 500)->nullable();

            $table->unique(['conversation_id', 'number']);
            $table->index('author_user_id');
        });

        Schema::create('messaging_starts', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->uuid('user_id');
            $table->foreign('user_id')->references('id')->on('users')->cascadeOnDelete();
            $table->timestamp('created_at');

            $table->index(['user_id', 'created_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('messaging_starts');
        Schema::dropIfExists('messaging_entries');
        Schema::dropIfExists('messaging_reads');
        Schema::dropIfExists('messaging_participants');
        Schema::dropIfExists('messaging_conversations');
    }
};
