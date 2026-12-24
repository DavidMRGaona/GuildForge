<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * A thing muted from a mail whose title cannot be read now is stored without one (core#1206).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('user_mail_subject_mutes', function (Blueprint $table): void {
            $table->string('label', 160)->nullable()->change();
        });
    }

    public function down(): void
    {
        DB::table('user_mail_subject_mutes')->whereNull('label')->update(['label' => '']);

        Schema::table('user_mail_subject_mutes', function (Blueprint $table): void {
            $table->string('label', 160)->nullable(false)->change();
        });
    }
};
