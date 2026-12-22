<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Modules uninstalled without deleting their data, which may hold people's (core#1070): their row in
 * `modules` is gone, so this is all that is left to name them. No row for those uninstalled before.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('uninstalled_modules', function (Blueprint $table): void {
            $table->string('name')->primary();
            $table->string('display_name');
            $table->timestamp('uninstalled_at');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('uninstalled_modules');
    }
};
