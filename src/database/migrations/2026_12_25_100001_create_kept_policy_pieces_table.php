<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The last thing each module said in the privacy policy that could be trusted, and in which version
 * (core#1288): what the policy says of it while its code is not there to be asked. The daily review fills
 * it in on existing sites.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('kept_policy_pieces', function (Blueprint $table): void {
            $table->string('module')->primary();
            $table->string('version');
            // JSON, checked again whole each time it is read
            $table->longText('pieces');
            $table->timestamp('kept_at');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('kept_policy_pieces');
    }
};
