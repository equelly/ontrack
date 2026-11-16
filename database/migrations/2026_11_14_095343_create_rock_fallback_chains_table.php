<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Справочник fallback-цепочек пород.
     *
     * Источник правды для правила «в худшее можно добавить лучшее»:
     * при недоступности зоны с нужной породой самосвал перенаправляется
     * на зону с породой худшего качества. Раньше цепочка была статичной
     * константой в RouteAssignmentService — теперь управляется в админке.
     */
    public function up(): void
    {
        Schema::create('rock_fallback_chains', function (Blueprint $table) {
            $table->id();
            $table->string('primary_rock', 100);   // name_rock исходной породы забоя
            $table->json('fallback_rocks');         // приоритетный список допустимых пород (по убыванию качества)
            $table->boolean('is_active')->default(true);
            $table->timestamps();

            $table->unique('primary_rock');         // одна цепочка на исходную породу
            $table->index('is_active');
        });

        // Сид дефолтных цепочек. Единственный источник дефолтов —
        // RockFallbackChain::defaultRows(), чтобы модель и сид не расходились.
        $now = now();
        foreach (\App\Models\RockFallbackChain::defaultRows() as $row) {
            DB::table('rock_fallback_chains')->insert([
                'primary_rock'   => $row->primary_rock,
                'fallback_rocks' => json_encode($row->fallback_rocks, JSON_UNESCAPED_UNICODE),
                'is_active'      => $row->is_active,
                'created_at'     => $now,
                'updated_at'     => $now,
            ]);
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('rock_fallback_chains');
    }
};