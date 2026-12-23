<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The people each notice of the bell, and each line waiting for the daily digest, names (core#1152):
 * internal references («tournaments.participant:<id>»), never a name or an email, so erasing somebody
 * finds what other people were told about them. They go with their notice or line, by cascade.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('site_notification_people', function (Blueprint $table): void {
            $table->foreignUuid('site_notification_id')->constrained('site_notifications')->cascadeOnDelete();
            $table->string('reference', 137);

            $table->primary(['site_notification_id', 'reference']);
            $table->index('reference');
        });

        Schema::create('user_mail_digest_item_people', function (Blueprint $table): void {
            $table->foreignUuid('user_mail_digest_item_id')->constrained('user_mail_digest_items')->cascadeOnDelete();
            $table->string('reference', 137);

            $table->primary(['user_mail_digest_item_id', 'reference']);
            $table->index('reference');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('user_mail_digest_item_people');
        Schema::dropIfExists('site_notification_people');
    }
};
