<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The version of the module whose data stayed (core#1288), to tell whether what is kept of its privacy policy
 * is about that data. Null for the modules uninstalled before: nobody knows it.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('uninstalled_modules', function (Blueprint $table): void {
            $table->string('version')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('uninstalled_modules', function (Blueprint $table): void {
            $table->dropColumn('version');
        });
    }
};
