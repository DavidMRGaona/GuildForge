<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * What never expires is stored as expiring in ten years: from January 2028 that is past what an
 * integer column holds in PostgreSQL (core#1358). The index is for the daily cleaning (core#1170).
 */
return new class extends Migration
{
    private const array TABLES = ['cache', 'cache_locks'];

    private const int LAST_INTEGER = 2_147_483_647;

    public function up(): void
    {
        foreach (self::TABLES as $name) {
            Schema::table($name, static function (Blueprint $table): void {
                $table->bigInteger('expiration')->change();
                $table->index('expiration');
            });
        }
    }

    public function down(): void
    {
        foreach (self::TABLES as $name) {
            // They would not fit; the cache makes them again
            DB::table($name)->where('expiration', '>', self::LAST_INTEGER)->delete();

            Schema::table($name, static function (Blueprint $table): void {
                $table->dropIndex(['expiration']);
                $table->integer('expiration')->change();
            });
        }
    }
};
