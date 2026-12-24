<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * A warning is written down before its mail leaves (core#1270): `created_at` is when, and `sent_at` stays null
 * until it left, for ever when the run died meanwhile. `mail_id` is the row of the mail log that tells later
 * whether it bounced; no foreign key, since the log is emptied after a while. `arrived_at` is when enough days
 * had passed without a bounce.
 *
 * One from before has no `created_at`: nothing proves that it arrived, and the next run gives another one.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('account_inactivity_notices', function (Blueprint $table): void {
            $table->timestamp('sent_at')->nullable()->change();
            $table->timestamp('created_at')->nullable();
            $table->uuid('mail_id')->nullable();
            $table->timestamp('arrived_at')->nullable();
        });
    }

    public function down(): void
    {
        // Not sent: the version before this one would take it as a warning
        DB::table('account_inactivity_notices')->whereNull('sent_at')->delete();

        Schema::table('account_inactivity_notices', function (Blueprint $table): void {
            $table->dropColumn(['created_at', 'mail_id', 'arrived_at']);
            $table->timestamp('sent_at')->nullable(false)->change();
        });
    }
};
