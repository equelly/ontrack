<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * shift_reports — итоговый отчёт по смене.
 *
 * Заполняется в конце demo:run-shift (и может создаваться диспетчером).
 * Кнопка «Отчёт по смене» в панели диспетчера открывает модалку с последним отчётом.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('shift_reports', function (Blueprint $table) {
            $table->id();
            $table->date('shift_date')->index();
            $table->timestamp('started_at')->nullable();
            $table->timestamp('ended_at')->nullable();
            $table->string('status', 20)->default('completed'); // completed | running
            $table->jsonb('totals')->nullable();     // сводные счётчики смены
            $table->jsonb('by_rock')->nullable();    // {rock_id: {volume, tons, k_q_avg, target, deviation}}
            $table->jsonb('by_dump')->nullable();    // {dump_id: {volume_in, k_q_avg}}
            $table->jsonb('by_miner')->nullable();   // {miner_id: {cycles, volume, downtime_minutes, status_events}}
            $table->jsonb('by_truck')->nullable();   // {truck_id: {trips, volume, avg_cycle_time, fuel_used}}
            $table->jsonb('events_log')->nullable(); // таймлайн событий смены
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('shift_reports');
    }
};