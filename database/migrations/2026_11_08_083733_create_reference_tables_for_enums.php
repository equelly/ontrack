<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Создаёт 7 таблиц-справочников для ENUM-полей.
 *
 * Подход: вместо нативных PG ENUM типов используем reference table + FK.
 * PHP enum (App\Enums\...) — типобезопасность в коде.
 * Reference table — целостность данных в БД + metadata (label, color, icon).
 *
 * Связь PHP ↔ БД:
 *   PHP: TruckStatus::Free ('free')  ←→  БД: trucks.status = 'free'
 *                                            FK → truck_statuses.value = 'free'
 *
 * Seeder ReferenceDataSeeder заполняет таблицы из PHP enum cases.
 */
return new class extends Migration
{
    public function up(): void
    {
        // 1. truck_statuses — 13 значений
        Schema::create('truck_statuses', function (Blueprint $table) {
            $table->string('value', 50)->primary();
            $table->string('label', 100);
            $table->string('color', 100)->nullable();
            $table->string('icon', 50)->nullable();
            $table->smallInteger('sort_order')->default(0);
            $table->boolean('is_active')->default(true);
        });

        // 2. mining_order_statuses — 6 значений
        Schema::create('mining_order_statuses', function (Blueprint $table) {
            $table->string('value', 50)->primary();
            $table->string('label', 100);
            $table->string('color', 100)->nullable();
            $table->smallInteger('sort_order')->default(0);
            $table->boolean('is_active')->default(true);
        });

        // 3. truck_planned_task_types — 5 значений
        Schema::create('truck_planned_task_types', function (Blueprint $table) {
            $table->string('value', 50)->primary();
            $table->string('label', 100);
            $table->string('icon', 50)->nullable();
            $table->smallInteger('sort_order')->default(0);
            $table->boolean('is_active')->default(true);
        });

        // 4. dispatch_override_types — 2 значения
        Schema::create('dispatch_override_types', function (Blueprint $table) {
            $table->string('value', 50)->primary();
            $table->string('label', 100);
            $table->string('color', 100)->nullable();
            $table->smallInteger('sort_order')->default(0);
            $table->boolean('is_active')->default(true);
        });

        // 5. trip_pause_types — 7 значений
        Schema::create('trip_pause_types', function (Blueprint $table) {
            $table->string('value', 50)->primary();
            $table->string('label', 100);
            $table->string('color', 100)->nullable();
            $table->smallInteger('sort_order')->default(0);
            $table->boolean('is_active')->default(true);
        });

        // 6. service_post_types — 3 значения
        Schema::create('service_post_types', function (Blueprint $table) {
            $table->string('value', 50)->primary();
            $table->string('label', 100);
            $table->string('icon', 50)->nullable();
            $table->string('color', 100)->nullable();
            $table->smallInteger('sort_order')->default(0);
            $table->boolean('is_active')->default(true);
        });

        // 7. berm_request_statuses — 4 значения
        Schema::create('berm_request_statuses', function (Blueprint $table) {
            $table->string('value', 50)->primary();
            $table->string('label', 100);
            $table->string('color', 100)->nullable();
            $table->smallInteger('sort_order')->default(0);
            $table->boolean('is_active')->default(true);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('truck_statuses');
        Schema::dropIfExists('mining_order_statuses');
        Schema::dropIfExists('truck_planned_task_types');
        Schema::dropIfExists('dispatch_override_types');
        Schema::dropIfExists('trip_pause_types');
        Schema::dropIfExists('service_post_types');
        Schema::dropIfExists('berm_request_statuses');
    }
};
