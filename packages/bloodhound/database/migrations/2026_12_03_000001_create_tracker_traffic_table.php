<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The tracker's own traffic over time, one row an hour and one a day (Job #394).
 *
 * period_start is a UTC Unix timestamp, not a timestamp column: Laravel
 * writes timestamps in the app's timezone, and under one with daylight saving
 * an hour repeats, so two rows could claim the same wall-clock start.
 *
 * Small rows, kept forever unless bloodhound.traffic.retention_days is set.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('tracker_traffic', function (Blueprint $table) {
            $table->id();
            $table->string('period', 4); // 'hour' or 'day'
            $table->unsignedBigInteger('period_start');
            $table->unsignedBigInteger('announces')->default(0);
            $table->unsignedBigInteger('scrapes')->default(0);
            $table->unsignedBigInteger('completions')->default(0);
            $table->unsignedBigInteger('refused')->default(0);
            $table->json('refusals')->nullable();
            $table->unsignedBigInteger('distinct_ips')->nullable();
            $table->unsignedBigInteger('distinct_members')->nullable();
            $table->unsignedBigInteger('busiest_minute_at')->nullable();
            $table->unsignedInteger('busiest_minute_announces')->default(0);
            $table->unsignedInteger('busiest_minute_scrapes')->default(0);
            $table->unsignedBigInteger('peers')->nullable();
            $table->unsignedBigInteger('seeders')->nullable();
            $table->unsignedBigInteger('leechers')->nullable();
            $table->unsignedBigInteger('active_torrents')->nullable();
            $table->timestamps();

            $table->unique(['period', 'period_start']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('tracker_traffic');
    }
};
