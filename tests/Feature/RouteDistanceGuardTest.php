<?php

namespace Tests\Feature;

use App\Domain\RockFallbackChain;
use App\Models\Dump;
use App\Models\Miner;
use App\Models\MinerDumpDistance;
use App\Models\MiningOrder;
use App\Models\Rock;
use App\Models\Truck;
use App\Models\TruckTrip;
use App\Models\Zone;
use App\Services\Demo\DemoSeeder;
use App\Services\RouteAssignmentService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Tests\TestCase;

/**
 * Guard-тест обязательности расстояний «забой→отвал».
 *
 * Требование (инцидент 2026-12-19: после нескольких прогонов/добавлений
 * образовалось оборудование без записей в miner_dump_distances): маршрут
 * без расстояния битый — холостой и гружёный пробег не рассчитать.
 * Система распределения обязана:
 *   1) НИКОГДА не назначать самосвал на пару без расстояния — даже если
 *      её маршрут (mining_order) активен и имеет гигантский вес;
 *   2) сигналить о таких забоях: вкладка «Забои» — красный бейдж
 *      «нет расстояний», demo:prepare / demo:reset --fresh предупреждают.
 */
class RouteDistanceGuardTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Artisan::call('demo:prepare');
        RockFallbackChain::forgetCache();
    }

    /** Отвал + зона, принимающая породу. */
    private function dumpWithZone(Rock $rock): array
    {
        $dump = Dump::create(['name_dump' => 'Отвал-guard ' . uniqid()]);
        $zone = Zone::create([
            'dump_id'   => $dump->id,
            'name_zone' => 'Зона-guard ' . uniqid(),
            'volume'    => 0,
            'capacity'  => 1000,
            'delivery'  => true,
        ]);
        $zone->rocks()->attach($rock->id);

        return [$dump, $zone];
    }

    private function makeMiner(Rock $rock, string $name): Miner
    {
        return Miner::create([
            'name_miner'        => $name . ' ' . uniqid(),
            'current_rock_id'   => $rock->id,
            'status'            => Miner::STATUS_ACTIVE,
            'capacity_per_trip' => 30,
        ]);
    }

    /**
     * Забой без записи расстояния не получает назначений, даже с весом
     * 100000 против 1 у рабочего: фильтр NO_DISTANCE_DATA обязан убрать
     * пару из распределения ДО взвешивания WRR.
     */
    public function test_miner_without_distance_is_never_assigned(): void
    {
        $rock = Rock::firstOrFail();

        // «Битая» пара: активный маршрут с гигантским весом, но НЕТ записи
        // в miner_dump_distances. Сломайся фильтр — WRR почти всегда
        // выбирал бы именно её.
        [$brokenDump, $brokenZone] = $this->dumpWithZone($rock);
        $broken = $this->makeMiner($rock, 'Битый-забой');
        MiningOrder::create([
            'miner_id'   => $broken->id,
            'dump_id'    => $brokenDump->id,
            'zone_id'    => $brokenZone->id,
            'active'     => true,
            'distance_km' => 10,
            'weight'     => 100000,
        ]);

        // Рабочая пара — та же схема, но расстояние задано.
        [$goodDump, $goodZone] = $this->dumpWithZone($rock);
        $good = $this->makeMiner($rock, 'Рабочий-забой');
        MiningOrder::create([
            'miner_id'   => $good->id,
            'dump_id'    => $goodDump->id,
            'zone_id'    => $goodZone->id,
            'active'     => true,
            'distance_km' => 7,
            'weight'     => 1,
        ]);
        MinerDumpDistance::create([
            'miner_id'    => $good->id,
            'dump_id'     => $goodDump->id,
            'distance_km' => 3.2,
        ]);

        $service = app(RouteAssignmentService::class);
        $before = TruckTrip::where('truck_id', Truck::where('number', 'А001АА')->firstOrFail()->id)->count();

        for ($i = 0; $i < 8; $i++) {
            $truck = Truck::where('number', 'А001АА')->firstOrFail();
            TruckTrip::where('truck_id', $truck->id)
                ->whereNull('completed_at')
                ->update(['completed_at' => now()->subHour()]);
            $service->assignForTruck($truck);
        }

        // Ни один рейс за 8 назначений не ушёл на забой без расстояния.
        $this->assertSame(
            0,
            TruckTrip::where('miner_id', $broken->id)->count(),
            'Распределение назначило самосвал на забой без расстояния забой→отвал (битый маршрут)'
        );

        // Назначения вообще шли (иначе тест пустой) — у самосвала появились новые рейсы.
        $after = TruckTrip::where('truck_id', Truck::where('number', 'А001АА')->firstOrFail()->id)->count();
        $this->assertGreaterThan($before, $after, 'Назначения не выполнялись вовсе — тест ничего не проверил');
    }

    /**
     * Предупреждение о битых забоях: сеятель отдаёт их имена
     * (чистый мир — пусто, добавленный вручную забой без расстояний —
     * в списке), а вкладка «Забои» содержит бейдж «нет расстояний».
     */
    public function test_miners_without_distance_are_reported(): void
    {
        $seeder = app(DemoSeeder::class);

        // Чистый демо-мир: битых забоёв нет.
        $this->assertSame([], $seeder->minersWithoutDistance()->all());

        // Оборудование, добавленное вручную без расстояний, — в отчёте.
        $rock = Rock::firstOrFail();
        $orphan = $this->makeMiner($rock, 'Сирота-без-расстояний');
        $this->assertContains($orphan->name_miner, $seeder->minersWithoutDistance()->all());

        // Вкладка «Забои» маркирует такие забои красным бейджем.
        $view = file_get_contents(dirname(__DIR__, 2) . '/resources/views/livewire/dispatcher/_miners-tab.blade.php');
        $this->assertNotFalse($view);
        $this->assertStringContainsString('нет расстояний', $view,
            'Вкладка «Забои» обязана содержать предупреждение «нет расстояний»');
    }
}
