<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Добавляет unique-индекс на miner_statuses.label.
 *
 * Название статуса теперь единственный источник для генерации машинного code
 * (App\Support\Translit::code() из label). Поэтому label обязан быть уникальным —
 * иначе два одинаковых названия дали бы одинаковый code (unique-нарушение на code)
 * и, что важнее, в справочнике не должно быть дублей по человекочитаемому имени.
 *
 * Индекс добавляется отдельной миграцией (не правкой исходной create-миграции),
 * чтобы не требовать отката уже применённой схемы с потерей данных.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('miner_statuses', function (Blueprint $table) {
            $table->unique('label', 'miner_statuses_label_unique');
        });
    }

    public function down(): void
    {
        Schema::table('miner_statuses', function (Blueprint $table) {
            $table->dropUnique('miner_statuses_label_unique');
        });
    }
};