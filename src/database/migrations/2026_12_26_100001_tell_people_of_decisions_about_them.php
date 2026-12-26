<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('messaging_restrictions', function (Blueprint $table): void {
            // Whether the reason was written for the person (core#1317). The ones from before were notes for
            // the moderation only, and are never told
            $table->boolean('for_person')->default(false);
            // When its notice was about to leave: only whoever was told hears that it ended early
            $table->timestamp('told_at')->nullable();
            // Given back before `until`
            $table->timestamp('ended_at')->nullable();
        });

        // Why the administration deactivated an account, while it is deactivated and only when its owner is told
        Schema::create('account_deactivation_reasons', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignUuid('user_id')->unique()->constrained('users')->cascadeOnDelete();
            $table->string('reason', 500);
            $table->timestamp('created_at');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('account_deactivation_reasons');

        Schema::table('messaging_restrictions', function (Blueprint $table): void {
            $table->dropColumn(['for_person', 'told_at', 'ended_at']);
        });
    }
};
