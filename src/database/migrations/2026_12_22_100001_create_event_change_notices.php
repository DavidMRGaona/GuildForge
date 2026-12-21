<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Notices about a changed event (core#1027). `events.schedule_sequence` counts every change of its
 * date, time or place, for the calendar feeds' SEQUENCE. `event_change_notices` keeps, per event,
 * the date, time and place whoever goes last heard of and when the notice waiting to go out is due.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('events', function (Blueprint $table): void {
            $table->unsignedInteger('schedule_sequence')->default(0);
        });

        Schema::create('event_change_notices', function (Blueprint $table): void {
            $table->foreignUuid('event_id')->primary()->constrained('events')->cascadeOnDelete();
            $table->timestamp('notified_start_date');
            $table->timestamp('notified_end_date');
            $table->string('notified_location')->nullable();
            $table->timestamp('due_at')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('event_change_notices');

        Schema::table('events', function (Blueprint $table): void {
            $table->dropColumn('schedule_sequence');
        });
    }
};
