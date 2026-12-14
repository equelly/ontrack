<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Миграция: отдельное поле для причины паузы заявки.
 *
 * Раньше причина паузы писалась в cancelled_reason (семантическая перегрузка
 * поля причины отклонения). Теперь у паузы своё поле, а cancelled_reason
 * используется только при отмене/отклонении заявки.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('orders', function (Blueprint $table) {
            if (!Schema::hasColumn('orders', 'pause_reason')) {
                $table->string('pause_reason')->nullable()->after('cancelled_reason');
            }
        });
    }

    public function down(): void
    {
        Schema::table('orders', function (Blueprint $table) {
            if (Schema::hasColumn('orders', 'pause_reason')) {
                $table->dropColumn('pause_reason');
            }
        });
    }
};
