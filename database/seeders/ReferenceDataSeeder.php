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
     * trip_pause_types — 7 значений.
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
}
