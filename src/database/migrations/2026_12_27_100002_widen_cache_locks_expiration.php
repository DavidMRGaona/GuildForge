<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * The same as the cache's own table, on its own so neither is blocked while waiting for the other
 * (core#1358).
 */
return new class extends Migration
{
    private const int LAST_INTEGER = 2_147_483_647;

    public function up(): void
    {
        Schema::table('cache_locks', static function (Blueprint $table): void {
            $table->bigInteger('expiration')->change();
            $table->index('expiration');
        });
    }

    public function down(): void
    {
        // They would not fit
        DB::table('cache_locks')->where('expiration', '>', self::LAST_INTEGER)->delete();

        Schema::table('cache_locks', static function (Blueprint $table): void {
            $table->dropIndex(['expiration']);
            $table->integer('expiration')->change();
        });
    }
};
