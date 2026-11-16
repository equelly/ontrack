<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Создаёт reference-таблицу miner_statuses — первый справочник статусов,
 * доведённый до конца: таблица + seed + FK + DB-backed фасад + CRUD в админке.
 *
 * Раньше статусы забоя были константами в App\Domain\MinerStatus и App\Models\Miner.
 * Теперь они хранятся в БД и управляются администратором (добавить/изменить/
 * деактивировать). Поведение (перенаправление самосвалов, уведомления, маршруты)
 * ключится по колонке `category`, а не по конкретным кодам — поэтому новые статусы
 * наследуют поведение своей категории без правки сервисов.
 *
 * `active` и `breakdown` — системные (is_system=true): их нельзя деактивировать
 * или удалить, т.к. на их кодах завязана логика MinerStatusService
 * (redirectTrucksOnBreakdown, activateRoutes и т.д.).
 *
 * FK вешается только на miners.status (живые данные). miner_pauses.type (история)
 * намеренно оставлен без FK — деактивация статуса не должна ломать историю простоев.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('miner_statuses', function (Blueprint $table) {
            $table->id();
            $table->string('code', 50)->unique();
            $table->string('label');
            $table->string('category', 30)->default('planned_delay');
            $table->string('badge_color', 30)->default('secondary');
            $table->string('tailwind_bg', 60)->default('bg-slate-500');
            $table->string('icon', 60)->nullable();
            $table->string('row_class', 60)->nullable();
            $table->boolean('is_problem')->default(false);
            $table->boolean('is_assignable')->default(false);
            $table->integer('sort_order')->default(0);
            $table->boolean('is_active')->default(true);
            $table->boolean('is_system')->default(false);
            $table->timestamps();

            $table->index(['category', 'is_active']);
            $table->index('sort_order');
        });

        // Seed шести исходных статусов — ровно те, что были константами.
        // Поведение не меняется: те же коды, метки, цвета, категории.
        $now = now();
        $rows = [
            // code, label, category, badge_color, tailwind_bg, icon, row_class, is_problem, is_assignable, sort_order, is_active, is_system
            ['active',          'В работе',           'active',        'success', 'bg-emerald-500', 'fa-check-circle',  '',              false, true,  1, true, true],
            ['breakdown',       'Поломка',            'breakdown',     'danger',  'bg-red-500',     'fa-wrench',        'table-danger',  true,  false, 2, true, true],
            ['maintenance',     'Обслуживание',       'planned_delay', 'warning', 'bg-amber-400',   'fa-tools',         'table-warning', false, false, 3, true, false],
            ['face_dismantling','Разбор забоя',       'planned_delay', 'info',    'bg-cyan-400',    'fa-hammer',        'table-info',    false, false, 4, true, false],
            ['access_setup',    'Устройство подъезда','planned_delay', 'secondary','bg-slate-500',  'fa-road',          'table-secondary',false,false, 5, true, false],
            ['relocation',      'Переезд',            'planned_delay', 'primary', 'bg-blue-500',    'fa-truck-moving',  'table-primary', false, false, 6, true, false],
        ];
        foreach ($rows as $r) {
            DB::table('miner_statuses')->insert([
                'code'          => $r[0],
                'label'         => $r[1],
                'category'      => $r[2],
                'badge_color'   => $r[3],
                'tailwind_bg'   => $r[4],
                'icon'          => $r[5],
                'row_class'     => $r[6],
                'is_problem'    => $r[7],
                'is_assignable' => $r[8],
                'sort_order'    => $r[9],
                'is_active'     => $r[10],
                'is_system'     => $r[11],
                'created_at'    => $now,
                'updated_at'    => $now,
            ]);
        }

        // На случай если в miners.status есть значения вне шести кодов (чего быть
        // не должно) — нормализуем в 'active', чтобы FK ниже не упал.
        $known = array_column($rows, 0);
        DB::table('miners')
            ->whereNotIn('status', $known)
            ->update(['status' => 'active']);

        // FK: miners.status → miner_statuses.code
        // На PostgreSQL mines.status — VARCHAR без CHECK (снят ранее).
        Schema::table('miners', function (Blueprint $table) {
            $table->foreign('status')->references('code')->on('miner_statuses');
        });
    }

    public function down(): void
    {
        Schema::table('miners', function (Blueprint $table) {
            $table->dropForeign(['status']);
        });
        Schema::dropIfExists('miner_statuses');
    }
};