<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * ХРОНОМЕТРАЖ: журнал производственных событий + архивы.
 *
 * process_events — единая лента «кто? где? когда? что сделал»:
 * все действия людей (водители, экскаваторщики, диспетчеры, мастера)
 * и системные события (назначения, ТО, обваловка). Заполняется через
 * App\Services\EventLogger из ключевых точек кода. Он-лайн хранит 30 дней,
 * старше — process-events:archive уносит в process_events_archive.
 *
 * *_archive (truck_trips, trip_pauses, miner_pauses, shift_reports) —
 * копии таблиц со снятыми FK: «Планировать смену» больше не удаляет
 * закрытую аналитику, а переносит её сюда, чтобы хронометраж прошлых
 * смен оставался навсегда. Колонки повторяют исходные таблицы (jsonb
 * там, где у исходных json/jsonb), плюс archived_at.
 */
return new class extends Migration
{
    public function up(): void
    {
        // ================= ЖУРНАЛ СОБЫТИЙ =================
        Schema::create('process_events', function (Blueprint $table) {
            $table->id();
            // Момент события. Для офлайн-replay — время клика на клиенте,
            // а не время доставки на сервер (как client_action_at в паузах).
            $table->timestamp('occurred_at')->index();

            // Кто. null = система (планировщик, авто-назначение, демо).
            $table->unsignedBigInteger('actor_id')->nullable();
            $table->string('actor_role', 30)->nullable(); // driver, excavator, dispatcher, master, admin, system

            // Где/над чем: truck, miner, zone, dump, trip, pause, service_task, berm_request, ai_alert, reference...
            $table->string('entity_type', 40);
            $table->unsignedBigInteger('entity_id')->nullable();
            $table->string('entity_label', 120)->nullable(); // человекочитаемо: «Самосвал К-003», «Забой Северный»

            // Что: truck.status_changed, route_assigned, pause_opened, task_completed...
            $table->string('action', 60);
            $table->string('old_value', 120)->nullable();
            $table->string('new_value', 120)->nullable();

            // Детали: причина паузы, объём груза, зона, force=true и т.д.
            $table->jsonb('context')->nullable();

            // Источник: web (клик в UI), system (планировщик/авто), demo.
            $table->string('source', 20)->default('web');
            $table->timestamp('created_at')->nullable();

            $table->index(['entity_type', 'entity_id', 'occurred_at']);
            $table->index(['actor_id', 'occurred_at']);
            $table->index(['action', 'occurred_at']);
        });

        // Архив журнала (та же структура, без индексов — пишется/читается редко)
        Schema::create('process_events_archive', function (Blueprint $table) {
            $table->id();
            $table->timestamp('occurred_at')->index();
            $table->unsignedBigInteger('actor_id')->nullable();
            $table->string('actor_role', 30)->nullable();
            $table->string('entity_type', 40);
            $table->unsignedBigInteger('entity_id')->nullable();
            $table->string('entity_label', 120)->nullable();
            $table->string('action', 60);
            $table->string('old_value', 120)->nullable();
            $table->string('new_value', 120)->nullable();
            $table->jsonb('context')->nullable();
            $table->string('source', 20)->default('web');
            $table->timestamp('created_at')->nullable();
        });

        // ================= АРХИВ РЕЙСОВ =================
        // Копия truck_trips (без FK — журнал не должен каскадно теряться
        // при удалении справочника). Заполняется resetShiftAnalytics().
        Schema::create('truck_trips_archive', function (Blueprint $table) {
            $table->id();
            // id исходного рейса — не PK: при повторном архивировании
            // (теоретически) могут быть коллизии, храним как обычный столбец.
            $table->unsignedBigInteger('source_id')->index();
            $table->unsignedBigInteger('truck_id')->nullable();
            $table->unsignedBigInteger('driver_id')->nullable();
            $table->unsignedBigInteger('miner_id')->nullable();
            $table->unsignedBigInteger('dump_id')->nullable();
            $table->unsignedBigInteger('zone_id')->nullable();
            $table->unsignedBigInteger('rock_id')->nullable();
            $table->unsignedBigInteger('mining_order_id')->nullable();
            $table->decimal('load_volume', 10, 2)->nullable();
            $table->decimal('distance_km', 8, 2)->nullable();
            $table->decimal('empty_run_km', 8, 2)->nullable();
            $table->dateTime('started_at')->nullable();
            $table->timestamp('paused_at')->nullable();
            $table->string('pause_type')->nullable();
            $table->dateTime('wait_start')->nullable();
            $table->dateTime('load_start')->nullable();
            $table->dateTime('loaded_at')->nullable();
            $table->dateTime('unloading_started_at')->nullable();
            $table->dateTime('completed_at')->nullable();
            $table->jsonb('quality_snapshot')->nullable();
            $table->timestamp('archived_at')->index();
        });

        // Копия trip_pauses (паузы завершённых рейсов)
        Schema::create('trip_pauses_archive', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('source_id');
            $table->unsignedBigInteger('truck_trip_id')->nullable();
            $table->unsignedBigInteger('truck_id')->nullable();
            $table->string('type', 40)->nullable();
            $table->string('reason')->nullable();
            $table->text('notes')->nullable();
            $table->timestamp('started_at')->nullable();
            $table->timestamp('ended_at')->nullable();
            $table->integer('duration_seconds')->default(0);
            $table->timestamp('archived_at')->index();
            $table->index('truck_trip_id');
        });

        // Копия miner_pauses (закрытые простои забоев)
        Schema::create('miner_pauses_archive', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('source_id');
            $table->unsignedBigInteger('miner_id')->nullable();
            $table->string('type', 40)->nullable();
            $table->text('reason')->nullable();
            $table->timestamp('started_at')->nullable();
            $table->timestamp('ended_at')->nullable();
            $table->integer('duration_seconds')->default(0);
            $table->unsignedBigInteger('started_by')->nullable();
            $table->unsignedBigInteger('ended_by')->nullable();
            $table->timestamp('archived_at')->index();
            $table->index('miner_id');
        });

        // Копия shift_reports
        Schema::create('shift_reports_archive', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('source_id');
            $table->date('shift_date')->nullable();
            $table->timestamp('started_at')->nullable();
            $table->timestamp('ended_at')->nullable();
            $table->string('status', 20)->default('completed');
            $table->jsonb('totals')->nullable();
            $table->jsonb('by_rock')->nullable();
            $table->jsonb('by_dump')->nullable();
            $table->jsonb('by_miner')->nullable();
            $table->jsonb('by_truck')->nullable();
            $table->jsonb('events_log')->nullable();
            $table->timestamp('archived_at')->index();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('process_events');
        Schema::dropIfExists('process_events_archive');
        Schema::dropIfExists('truck_trips_archive');
        Schema::dropIfExists('trip_pauses_archive');
        Schema::dropIfExists('miner_pauses_archive');
        Schema::dropIfExists('shift_reports_archive');
    }
};
