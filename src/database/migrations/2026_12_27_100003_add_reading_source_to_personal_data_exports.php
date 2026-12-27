<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Which source a copy is reading (core#1093): written before each one, so it says where it stopped when
 * its process dies without a word, out of memory or of time.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('personal_data_exports', function (Blueprint $table): void {
            $table->string('reading_source', 100)->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('personal_data_exports', function (Blueprint $table): void {
            $table->dropColumn('reading_source');
        });
    }
};
