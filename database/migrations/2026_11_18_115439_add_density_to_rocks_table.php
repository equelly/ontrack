<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Плотность породы (объёмная, т/м³) в таблице rocks.
 *
 * Задаётся администратором в разделе «Породы»: create-форма + inline-правка
 * в index-таблице (PATCH /rocks/{rock}); также в мастер-табе (wire:change).
 * Используется для пересчёта объёма пород (м³) в массу (т).
 *
 * Поле nullable, чтобы не ломать существующие породы; для новых — обязательно
 * валидацией (StoreController / WithRocks::addRock / UpdateController).
 *
 * Типичные значения: железная руда ≈ 3.3–3.8, вскрыша/скала ≈ 2.0–2.7 т/м³.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('rocks', function (Blueprint $table) {
            $table->decimal('density', 6, 3)->nullable()->after('quality_controlled');
        });
    }

    public function down(): void
    {
        Schema::table('rocks', function (Blueprint $table) {
            $table->dropColumn('density');
        });
    }
};