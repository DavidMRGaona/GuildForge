<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The last version of the module that could run on this site (core#1319), whatever it said: the data is that
 * version's, also once a version that cannot run is installed over it.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('kept_policy_pieces', function (Blueprint $table): void {
            $table->string('ran_version')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('kept_policy_pieces', function (Blueprint $table): void {
            $table->dropColumn('ran_version');
        });
    }
};
