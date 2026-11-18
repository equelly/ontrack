<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Справочник показателей качества руды.
 *
 * Зеркалирует паттерн rock_fallback_chains: справочник управляется в админ-панели
 * (вкладка «Справочники»), читается в рантайме через фасад App\Domain\QualityMetrics
 * (с кешем на запрос). Это позволяет применять систему на разных карьерах:
 * на одном считают только fe, на другом — fe + fe_mag + s, на россыпном — Au/глинистость.
 *
 * Каждый показатель имеет направление:
 *   - maximize: больше = лучше (полезный компонент: fe, fe_mag, Au)
 *   - minimize: меньше = лучше (вредная примесь: s, влажность, кремнезём)
 * Направление учитывается в формуле K_q (App\Services\QualityCalculator).
 *
 * Per-component настройка K_q:
 *   - weight        — важность при свёртке K_q (взвешенное среднее по компонентам)
 *   - sensitivity   — α, коэффициент усиления отклика (0.1..1.0)
 *   - dead_zone_pct — мёртвая зона как ДОЛЯ коридора (внутри неё K_q = 1)
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('quality_metrics', function (Blueprint $table) {
            $table->id();
            $table->string('key', 40);          // машинный ключ: fe, fe_mag, s, au, moisture
            $table->string('label', 80);         // подпись для UI: «Железо общее», «Сера»
            $table->enum('direction', ['maximize', 'minimize'])->default('maximize');
            $table->string('unit', 12)->default('%');  // %, г/т, и т.п.
            $table->decimal('default_target', 10, 4)->nullable();  // подсказка для новой зоны
            $table->decimal('default_tolerance', 10, 4)->default(1.0000); // полуширина коридора
            $table->decimal('weight', 6, 3)->default(1.000);       // важность при свёртке K_q
            $table->decimal('sensitivity', 6, 3)->default(0.500);  // α — коэффициент усиления
            $table->decimal('dead_zone_pct', 6, 4)->default(0.3000); // мёртвая зона как доля коридора
            $table->boolean('is_active')->default(true);
            $table->unsignedSmallInteger('sort_order')->default(0);
            $table->timestamps();

            $table->unique('key');
            $table->index('is_active');
        });

        // Сид дефолтных показателей для тестового карьера (fe + s).
        // Единственный источник дефолтов — QualityMetric::defaultRows().
        $now = now();
        foreach (\App\Models\QualityMetric::defaultRows() as $row) {
            DB::table('quality_metrics')->insert([
                'key'               => $row->key,
                'label'             => $row->label,
                'direction'         => $row->direction,
                'unit'              => $row->unit,
                'default_target'    => $row->default_target,
                'default_tolerance' => $row->default_tolerance,
                'weight'            => $row->weight,
                'sensitivity'       => $row->sensitivity,
                'dead_zone_pct'     => $row->dead_zone_pct,
                'is_active'         => $row->is_active,
                'sort_order'        => $row->sort_order,
                'created_at'        => $now,
                'updated_at'        => $now,
            ]);
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('quality_metrics');
    }
};