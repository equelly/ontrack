<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Коэффициент разрыхления породы (K_разр = V_насыпной / V_в_целике).
     *
     * density — плотность породы В ЦЕЛИКЕ (bank, т/м³), используется для
     * пересчёта массы рейса (ton) → объём (м³). loosening_coefficient —
     * коэффициент разрыхления: насыпной объём = (mass / density) × K.
     * 1.00 = не разрыхляется (тождество). Типичные: руда 1.2–1.4, вскрыша 1.3–1.5.
     *
     * Поле хранится per-rock и редактируется в справочнике «Породы»
     * (AdminPanel → Справочники). Применение к calc tons→м³ (bank→loose) —
     * отдельный шаг ( потребует re-backfill zones.volume / delivered_volume).
     */
    public function up(): void
    {
        Schema::table('rocks', function (Blueprint $table) {
            $table->decimal('loosening_coefficient', 5, 2)->default(1.00)->after('density');
        });
    }

    public function down(): void
    {
        Schema::table('rocks', function (Blueprint $table) {
            $table->dropColumn('loosening_coefficient');
        });
    }
};
