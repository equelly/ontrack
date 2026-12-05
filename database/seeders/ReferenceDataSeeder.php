<?php

namespace Database\Seeders;

use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;
use App\Enums\Truck\TruckStatus;
use App\Enums\Truck\TruckPlannedTaskType;
use App\Enums\Mining\MiningOrderStatus;
use App\Enums\Dispatch\DispatchOverrideType;
use App\Enums\Trip\TripPauseType;
use App\Enums\Service\ServicePostType;
use App\Enums\Berm\BermRequestStatus;

/**
 * Заполняет 7 таблиц-справочников из PHP enum cases.
 *
 * Запуск:
 *   php artisan db:seed --class=ReferenceDataSeeder
 *
 * Или через DatabaseSeeder:
 *   $this->call(ReferenceDataSeeder::class);
 *
 * Идемпотентно — использует updateOrInsert, можно запускать многократно.
 */
class ReferenceDataSeeder extends Seeder
{
    public function run(): void
    {
        $this->seedTruckStatuses();
        $this->seedMiningOrderStatuses();
        $this->seedTruckPlannedTaskTypes();
        $this->seedDispatchOverrideTypes();
        $this->seedTripPauseTypes();
        $this->seedServicePostTypes();
        $this->seedBermRequestStatuses();
        $this->seedQualityMetrics();
    }

    /**
     * truck_statuses — 13 значений (TruckStatus enum).
     */
    private function seedTruckStatuses(): void
    {
        foreach (TruckStatus::cases() as $i => $status) {
            DB::table('truck_statuses')->updateOrInsert(
                ['value' => $status->value],
                [
                    'value'      => $status->value,
                    'label'      => $status->label(),
                    'color'      => $status->color(),
                    'sort_order' => $i,
                    'is_active'  => true,
                ]
            );
        }
        $this->command->info('  ✓ truck_statuses — ' . count(TruckStatus::cases()) . ' значений');
    }

    /**
     * mining_order_statuses — 6 значений.
     */
    private function seedMiningOrderStatuses(): void
    {
        foreach (MiningOrderStatus::cases() as $i => $status) {
            DB::table('mining_order_statuses')->updateOrInsert(
                ['value' => $status->value],
                [
                    'value'      => $status->value,
                    'label'      => $status->label(),
                    'color'      => $status->color(),
                    'sort_order' => $i,
                    'is_active'  => true,
                ]
            );
        }
        $this->command->info('  ✓ mining_order_statuses — ' . count(MiningOrderStatus::cases()) . ' значений');
    }

    /**
     * truck_planned_task_types — 5 значений.
     */
    private function seedTruckPlannedTaskTypes(): void
    {
        foreach (TruckPlannedTaskType::cases() as $i => $type) {
            DB::table('truck_planned_task_types')->updateOrInsert(
                ['value' => $type->value],
                [
                    'value'      => $type->value,
                    'label'      => $type->label(),
                    'icon'       => $type->icon(),
                    'sort_order' => $i,
                    'is_active'  => true,
                ]
            );
        }
        $this->command->info('  ✓ truck_planned_task_types — ' . count(TruckPlannedTaskType::cases()) . ' значений');
    }

    /**
     * dispatch_override_types — 2 значения.
     */
    private function seedDispatchOverrideTypes(): void
    {
        foreach (DispatchOverrideType::cases() as $i => $type) {
            DB::table('dispatch_override_types')->updateOrInsert(
                ['value' => $type->value],
                [
                    'value'      => $type->value,
                    'label'      => $type->label(),
                    'color'      => $type->color(),
                    'sort_order' => $i,
                    'is_active'  => true,
                ]
            );
        }
        $this->command->info('  ✓ dispatch_override_types — ' . count(DispatchOverrideType::cases()) . ' значений');
    }

    /**
     * trip_pause_types — 9 значений (7 пауз рейса + заправка/ТО).
     */
    private function seedTripPauseTypes(): void
    {
        foreach (TripPauseType::cases() as $i => $type) {
            DB::table('trip_pause_types')->updateOrInsert(
                ['value' => $type->value],
                [
                    'value'      => $type->value,
                    'label'      => $type->label(),
                    'color'      => $type->color(),
                    'sort_order' => $i,
                    'is_active'  => true,
                ]
            );
        }
        $this->command->info('  ✓ trip_pause_types — ' . count(TripPauseType::cases()) . ' значений');
    }

    /**
     * service_post_types — 3 значения.
     */
    private function seedServicePostTypes(): void
    {
        foreach (ServicePostType::cases() as $i => $type) {
            DB::table('service_post_types')->updateOrInsert(
                ['value' => $type->value],
                [
                    'value'      => $type->value,
                    'label'      => $type->label(),
                    'icon'       => $type->icon(),
                    'color'      => $type->color(),
                    'sort_order' => $i,
                    'is_active'  => true,
                ]
            );
        }
        $this->command->info('  ✓ service_post_types — ' . count(ServicePostType::cases()) . ' значений');
    }

    /**
     * berm_request_statuses — 4 значения.
     */
    private function seedBermRequestStatuses(): void
    {
        foreach (BermRequestStatus::cases() as $i => $status) {
            DB::table('berm_request_statuses')->updateOrInsert(
                ['value' => $status->value],
                [
                    'value'      => $status->value,
                    'label'      => $status->label(),
                    'color'      => $status->color(),
                    'sort_order' => $i,
                    'is_active'  => true,
                ]
            );
        }
        $this->command->info('  ✓ berm_request_statuses — ' . count(BermRequestStatus::cases()) . ' значений');
    }

    /**
     * quality_metrics — справочник показателей качества руды (per-rock).
     *
     * Дефолтные показатели fe + s привязываются к породе «руда» и включают ей
     * мастер-переключатель quality_controlled. Источник дефолтов —
     * App\Models\QualityMetric::defaultRows(), чтобы сидер и модель не расходились.
     * Идемпотентно (updateOrInsert по паре rock_id + key).
     *
     * Если породы «руда» ещё нет в справочнике — пропуск с предупреждением
     * (породы — пользовательские данные; запустите сидер после их заведения).
     * На других карьерах админ добавляет fe_mag, au, moisture и т.п. для нужных пород.
     */
    private function seedQualityMetrics(): void
    {
        $рудаId = DB::table('rocks')->where('name_rock', 'руда')->value('id');

        if (!$рудаId) {
            $this->command->warn('  ⚠ quality_metrics: порода «руда» не найдена — пропускаю. Заведите породу и запустите сидер снова.');
            return;
        }

        // Включаем контроль качества для «руды» (мастер-переключатель).
        DB::table('rocks')->where('id', $рудаId)->update(['quality_controlled' => true]);

        $rows = \App\Models\QualityMetric::defaultRows();
        foreach ($rows as $i => $row) {
            DB::table('quality_metrics')->updateOrInsert(
                ['rock_id' => $рудаId, 'key' => $row->key],
                [
                    'rock_id'           => $рудаId,
                    'key'               => $row->key,
                    'label'             => $row->label,
                    'direction'         => $row->direction,
                    'unit'              => $row->unit,
                    'default_target'    => $row->default_target,
                    'default_tolerance' => $row->default_tolerance,
                    'weight'            => $row->weight ?? 1.0,
                    'sensitivity'       => $row->sensitivity ?? 0.5,
                    'dead_zone_pct'     => $row->dead_zone_pct ?? 0.3,
                    'is_active'         => true,
                    'sort_order'        => $row->sort_order ?? $i,
                ]
            );
        }
        $this->command->info('  ✓ quality_metrics — ' . $rows->count() . ' значений (fe + s) для породы «руда», quality_controlled=true');
    }
}