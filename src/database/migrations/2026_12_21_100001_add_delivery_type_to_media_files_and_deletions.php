<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * How Cloudinary delivers each file (core#1015): `upload` for every file stored so far, `private` for the
 * files of the private store, which the library lists and keeps but never draws, opens or names by address.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('media_files', function (Blueprint $table): void {
            $table->string('delivery_type', 20)->default('upload')->after('resource_type');
        });

        Schema::table('media_deletions', function (Blueprint $table): void {
            $table->string('delivery_type', 20)->default('upload')->after('resource_type');
        });
    }

    public function down(): void
    {
        Schema::table('media_files', function (Blueprint $table): void {
            $table->dropColumn('delivery_type');
        });

        Schema::table('media_deletions', function (Blueprint $table): void {
            $table->dropColumn('delivery_type');
        });
    }
};
