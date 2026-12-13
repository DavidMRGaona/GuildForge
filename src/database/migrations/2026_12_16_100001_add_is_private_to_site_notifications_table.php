<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('site_notifications', function (Blueprint $table): void {
            // A private notice (a private message, core#904) is left out while impersonating
            $table->boolean('is_private')->default(false);
        });
    }

    public function down(): void
    {
        Schema::table('site_notifications', function (Blueprint $table): void {
            $table->dropColumn('is_private');
        });
    }
};
