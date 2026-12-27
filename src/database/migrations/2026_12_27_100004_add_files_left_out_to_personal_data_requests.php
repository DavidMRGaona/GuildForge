<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * How many of the person's files did not fit in the copy the administration made (core#1155). Only how
 * many: never which.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('personal_data_requests', function (Blueprint $table): void {
            $table->unsignedInteger('files_left_out')->default(0);
        });
    }

    public function down(): void
    {
        Schema::table('personal_data_requests', function (Blueprint $table): void {
            $table->dropColumn('files_left_out');
        });
    }
};
