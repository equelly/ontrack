<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Убирает из miner_statuses колонки tailwind_bg и row_class.
 *
 * tailwind_bg был дубликатом badge_color — всегда вычислялся из него через
 * MinerStatus::BADGE_COLORS. Теперь класс цвета выводится на лету (фасад
 * tailwindBg() и badge в таблице админки), хранить его не нужно.
 *
 * row_class был мёртвым полем (наследие Bootstrap-таблиц, ноль вызовов) —
 * фасадный метод rowClass() удалён вместе с колонкой.
 *
 * Отдельной миграцией — без отката уже применённой схемы с потерей данных.
 * Правки кода сделаны migration-order-safe: работают и до, и после применения.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('miner_statuses', function (Blueprint $table) {
            $table->dropColumn(['tailwind_bg', 'row_class']);
        });
    }

    public function down(): void
    {
        Schema::table('miner_statuses', function (Blueprint $table) {
            $table->string('tailwind_bg', 60)->default('bg-slate-500');
            $table->string('row_class', 60)->nullable();
        });
    }
};