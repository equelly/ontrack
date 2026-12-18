<?php

namespace Tests\Feature;

use App\Domain\RockFallbackChain;
use App\Models\Dump;
use App\Models\Miner;
use App\Models\MinerDumpDistance;
use App\Models\MiningOrder;
use App\Models\Rock;
use App\Models\RockFallbackChain as RockFallbackChainModel;
use App\Models\Truck;
use App\Models\TruckTrip;
use App\Models\User;
use App\Models\Zone;
use App\Services\RouteAssignmentService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Tests\TestCase;

/**
 * Ядро распределения маршрутов (аудит пром-безопасности, пункт D):
 * RouteAssignmentService — выбор зоны, fallback-цепочки пород,
 * WRR-балансировка (курсор/вес/ручное закрепление/холостой пробег)
 * и сквозное назначение маршрута самосвалу.
 *
 * Прогон на SQLite :memory: (phpunit env) через demo:prepare.
 *
 * Детерминизм WRR-тестов: оба маршрута всегда сидят на ОДНОМ забое
 * и ОДНОЙ зоне, поэтому K_q-коррекция веса (quality) одинакова и
 * сокращается в сравнении; решает только исследуемый фактор.
 */
class RouteAssignmentCoreTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Artisan::call('demo:prepare');
        // Статический кеш цепочек живёт дольше транзакции RefreshDatabase —
        // сбрасываем, чтобы каждый тест читал свою БД.
        RockFallbackChain::forgetCache();
    }

    /* ====================================================================
       ПОМОЩНИКИ
       ==================================================================== */

    private function freshDump(string $name = 'Тест-отвал'): Dump
    {
        return Dump::create(['name_dump' => $name . ' ' . uniqid()]);
    }

    /** Отвал + зона под породу (конфликт UNIQUE mining_orders (miner_id, dump_id) требует разных отвалов). */
    private function dumpWithZone(Rock $rock): array
    {
        $dump = $this->freshDump();

        return [$dump, $this->zoneOn($dump, $rock, 0)];
    }

    private function zoneOn(Dump $dump, Rock $rock, float $volume, float $capacity = 1000, bool $delivery = true): Zone
    {
        $zone = Zone::create([
            'dump_id'  => $dump->id,
            'name_zone' => 'Зона ' . uniqid(),
            'volume'   => $volume,
            'capacity' => $capacity,
            'delivery' => $delivery,
        ]);
        $zone->rocks()->attach($rock->id);

        return $zone;
    }

    private function makeMiner(Rock $rock, string $name = 'Тест-забой'): Miner
    {
        return Miner::create([
            'name_miner'      => $name . ' ' . uniqid(),
            'current_rock_id' => $rock->id,
            'status'          => Miner::STATUS_ACTIVE,
            'capacity_per_trip' => 30,
        ]);
    }

    private function makeOrder(Miner $miner, Dump $dump, Zone $zone, array $attrs = []): MiningOrder
    {
        return MiningOrder::create(array_merge([
            'miner_id'   => $miner->id,
            'dump_id'    => $dump->id,
            'zone_id'    => $zone->id,
            'active'     => true,
            'distance_km' => 10,
            'weight'     => 100,
            'base_weight' => 100,
            'weight_source' => 'default',
            'wrr_cursor' => 0,
            'last_assigned_at' => null,
        ], $attrs));
    }

    /** Свободный самосвал А001АА без активных рейсов (демо-рейсы закрыты). */
    private function freeTruck(): Truck
    {
        $truck = Truck::where('number', 'А001АА')->firstOrFail();
        TruckTrip::where('truck_id', $truck->id)
            ->whereNull('completed_at')
            ->update(['completed_at' => now()->subHour()]);
        return $truck;
    }

    /** Вызов защищённого selectByWeightedWRR через рефлексию. */
    private function selectWrr(array $routes, Truck $truck): ?array
    {
        $method = new \ReflectionMethod(RouteAssignmentService::class, 'selectByWeightedWRR');
        $method->setAccessible(true);

        return $method->invoke(app(RouteAssignmentService::class), $routes, $truck);
    }

    private function wrrRoute(MiningOrder $order, Zone $zone, float $loadingTime = 5.0): array
    {
        return [
            'order'       => $order,
            'zone'        => $zone,
            'rock_id'     => null,
            'weight'      => $order->weight ?? 100,
            'loading_time' => $loadingTime,
        ];
    }

    /* ====================================================================
       ВЫБОР ЗОНЫ (selectZoneForRock)
       ==================================================================== */

    /** Из зон одной породы выбирается наименее заполненная. */
    public function test_zone_selection_prefers_least_filled_zone(): void
    {
        $rock = Rock::where('name_rock', 'руда')->firstOrFail();
        $dump = $this->freshDump();

        $zoneFuller  = $this->zoneOn($dump, $rock, 100);
        $zoneEmptier = $this->zoneOn($dump, $rock, 50);

        $selected = app(RouteAssignmentService::class)->selectZoneForRock($dump->id, $rock->id);

        $this->assertNotNull($selected);
        $this->assertSame($zoneEmptier->id, $selected->id, 'Должна выбраться наименее заполненная зона');
    }

    /** Полные (volume >= capacity) и закрытые (delivery=false) зоны недоступны. */
    public function test_zone_selection_skips_full_and_closed_zones(): void
    {
        $rock = Rock::where('name_rock', 'руда')->firstOrFail();
        $dump = $this->freshDump();

        $zoneFull   = $this->zoneOn($dump, $rock, 500, 500);   // заполнена до края
        $zoneClosed = $this->zoneOn($dump, $rock, 0, 1000, false); // самая пустая, но закрыта

        $selected = app(RouteAssignmentService::class)->selectZoneForRock($dump->id, $rock->id);

        $this->assertNull($selected, 'Полная и закрытая зоны не должны выбираться — даже если закрытая самая пустая');
    }

    /** Приоритет основной породы важнее заполненности: fallback только если зон основной породы нет. */
    public function test_zone_selection_falls_back_to_secondary_rock(): void
    {
        $rock    = Rock::where('name_rock', 'руда')->firstOrFail();
        $rockAlt = Rock::where('name_rock', 'вскрыша')->firstOrFail();
        $dump = $this->freshDump();
        $svc = app(RouteAssignmentService::class);

        // Детерминированная цепочка под реальные породы демо-мира:
        // руда → руда (основная) → вскрыша (fallback)
        RockFallbackChainModel::updateOrCreate(
            ['primary_rock' => 'руда'],
            ['fallback_rocks' => ['руда', 'вскрыша'], 'is_active' => true]
        );
        RockFallbackChain::forgetCache();

        // Фаза 1: зон основной породы нет — срабатывает fallback руда → вскрыша
        $zoneSecondary = $this->zoneOn($dump, $rockAlt, 0);
        $selected = $svc->selectZoneForRock($dump->id, $rock->id);
        $this->assertNotNull($selected, 'Fallback-цепочка должна найти зону вторичной породы');
        $this->assertSame($zoneSecondary->id, $selected->id);

        // Фаза 2: появилась зона основной породы (пусть и более заполненная) —
        // выбирается она: приоритет породы важнее заполненности зоны
        $zoneMain = $this->zoneOn($dump, $rock, 200);
        $selected2 = $svc->selectZoneForRock($dump->id, $rock->id);
        $this->assertNotNull($selected2);
        $this->assertSame($zoneMain->id, $selected2->id, 'Зона основной породы важнее более пустой fallback-зоны');
    }

    /* ====================================================================
       FALLBACK-ЦЕПОЧКИ ПОРОД (RockFallbackChain)
       ==================================================================== */

    /** Дефолтные цепочки: лучшая порода выгружается и в худшие зоны; неизвестная — только сама. */
    public function test_acceptable_rocks_default_chain_and_unknown_rock(): void
    {
        RockFallbackChainModel::query()->delete();
        RockFallbackChain::forgetCache();

        $this->assertSame(
            ['руда_ЦПТ', 'руда', 'руда_S'],
            RouteAssignmentService::getAcceptableRockNames('руда_ЦПТ'),
            'Цепочка по убыванию качества: руда_ЦПТ → руда → руда_S'
        );

        $this->assertSame(
            ['неизвестная_порода'],
            RouteAssignmentService::getAcceptableRockNames('неизвестная_порода'),
            'Без настроенной цепочки порода приемлема только сама в себя'
        );
    }

    /** Цепочки читаются из БД (rock_fallback_chains), неактивные строки игнорируются. */
    public function test_acceptable_rocks_reads_db_chain(): void
    {
        // Активная строка: вскрыша → вскрыша/песчаник
        RockFallbackChainModel::updateOrCreate(
            ['primary_rock' => 'вскрыша'],
            ['fallback_rocks' => ['вскрыша', 'песчаник'], 'is_active' => true]
        );
        // Неактивная строка не должна применяться
        RockFallbackChainModel::updateOrCreate(
            ['primary_rock' => 'руда'],
            ['fallback_rocks' => ['руда', 'песчаник'], 'is_active' => false]
        );
        RockFallbackChain::forgetCache();

        $this->assertSame(
            ['вскрыша', 'песчаник'],
            RouteAssignmentService::getAcceptableRockNames('вскрыша'),
            'Активная строка БД задаёт цепочку'
        );

        $this->assertSame(
            ['руда'],
            RouteAssignmentService::getAcceptableRockNames('руда'),
            'Неактивная строка игнорируется: порода без активной цепочки приемлема только сама в себя'
        );
    }

    /* ====================================================================
       WRR-БАЛАНСИРОВКА (selectByWeightedWRR)
       ==================================================================== */

    /** При равных весах выигрывает маршрут с меньшим курсором. */
    public function test_wrr_lower_cursor_wins(): void
    {
        $rock = Rock::where('name_rock', 'руда')->firstOrFail();
        [$dumpA, $zoneA] = $this->dumpWithZone($rock);
        [$dumpB, $zoneB] = $this->dumpWithZone($rock);
        $miner = $this->makeMiner($rock);
        $truck = $this->freeTruck();

        // Один забой, два отвала: mining_orders уникальны по (miner_id, dump_id)
        $orderFresh = $this->makeOrder($miner, $dumpA, $zoneA, ['wrr_cursor' => 0]);
        $orderServed = $this->makeOrder($miner, $dumpB, $zoneB, ['wrr_cursor' => 50]);

        $selected = $this->selectWrr(
            [$this->wrrRoute($orderFresh, $zoneA), $this->wrrRoute($orderServed, $zoneB)],
            $truck
        );

        $this->assertNotNull($selected);
        $this->assertSame($orderFresh->id, $selected['order']->id, 'Меньший курсор = меньший score = выбор');
    }

    /** При равных курсорах чаще выбирается маршрут с большим весом (база cursor/weight). */
    public function test_wrr_higher_weight_wins(): void
    {
        $rock = Rock::where('name_rock', 'руда')->firstOrFail();
        [$dumpA, $zoneA] = $this->dumpWithZone($rock);
        [$dumpB, $zoneB] = $this->dumpWithZone($rock);
        $miner = $this->makeMiner($rock);
        $truck = $this->freeTruck();

        $orderLight = $this->makeOrder($miner, $dumpA, $zoneA, ['wrr_cursor' => 10, 'weight' => 100, 'base_weight' => 100]);
        $orderHeavy = $this->makeOrder($miner, $dumpB, $zoneB, ['wrr_cursor' => 10, 'weight' => 400, 'base_weight' => 400]);

        $selected = $this->selectWrr(
            [$this->wrrRoute($orderLight, $zoneA), $this->wrrRoute($orderHeavy, $zoneB)],
            $truck
        );

        $this->assertSame($orderHeavy->id, $selected['order']->id, 'Больший вес делит курсор сильнее — маршрут выбирается чаще');
    }

    /** Ручное закрепление веса диспетчером (weight_source=manual) работает и не перезатирается системой. */
    public function test_wrr_manual_weight_is_respected_and_not_overwritten(): void
    {
        $rock = Rock::where('name_rock', 'руда')->firstOrFail();
        [$dumpA, $zoneA] = $this->dumpWithZone($rock);
        [$dumpB, $zoneB] = $this->dumpWithZone($rock);
        $miner = $this->makeMiner($rock);
        $truck = $this->freeTruck();

        $orderPinned = $this->makeOrder($miner, $dumpA, $zoneA, [
            'wrr_cursor' => 10, 'weight' => 800, 'base_weight' => 100, 'weight_source' => 'manual',
        ]);
        $orderAuto = $this->makeOrder($miner, $dumpB, $zoneB, [
            'wrr_cursor' => 10, 'weight' => 100, 'base_weight' => 100, 'weight_source' => 'default',
        ]);

        $selected = $this->selectWrr(
            [$this->wrrRoute($orderPinned, $zoneA), $this->wrrRoute($orderAuto, $zoneB)],
            $truck
        );

        $this->assertSame($orderPinned->id, $selected['order']->id, 'Закреплённый вес 800 даёт меньший базовый score, чем 100');

        $orderPinned->refresh();
        $this->assertSame(800, (int) $orderPinned->weight, 'Система не должна перетирать ручное закрепление');
        $this->assertSame('manual', $orderPinned->weight_source, 'Источник веса остаётся manual (красный бейдж)');
    }

    /** При прочих равных выигрывает маршрут с меньшим холостым пробегом от самосвала. */
    public function test_wrr_shorter_empty_run_wins(): void
    {
        $rock = Rock::where('name_rock', 'руда')->firstOrFail();
        $dump = $this->freshDump();
        $zone = $this->zoneOn($dump, $rock, 0);
        $truck = $this->freeTruck();

        // Место стоянки самосвала: отдельный отвал с завершённым рейсом
        $parking = $this->freshDump('Отвал-стоянка');
        TruckTrip::create([
            'truck_id'    => $truck->id,
            'driver_id'   => $truck->driver_id,
            'dump_id'     => $parking->id,
            'started_at'  => now(),
            'completed_at' => now(),
        ]);

        $minerNear = $this->makeMiner($rock, 'Забой-рядом');
        $minerFar  = $this->makeMiner($rock, 'Забой-далеко');
        MinerDumpDistance::create(['miner_id' => $minerNear->id, 'dump_id' => $parking->id, 'distance_km' => 5]);
        MinerDumpDistance::create(['miner_id' => $minerFar->id,  'dump_id' => $parking->id, 'distance_km' => 100]);

        $orderNear = $this->makeOrder($minerNear, $dump, $zone, ['wrr_cursor' => 10]);
        $orderFar  = $this->makeOrder($minerFar,  $dump, $zone, ['wrr_cursor' => 10]);

        $selected = $this->selectWrr(
            [$this->wrrRoute($orderFar, $zone), $this->wrrRoute($orderNear, $zone)],
            $truck
        );

        $this->assertSame($orderNear->id, $selected['order']->id, 'Холостой пробег 5 км бьёт 100 км при равных курсоре/весе');
    }

    /* ====================================================================
       СКВОЗНОЕ НАЗНАЧЕНИЕ (assignForTruck)
       ==================================================================== */

    /** Назначение свободному самосвалу: рейс создан, курсор маршрута продвинут, статус to_miner. */
    public function test_assign_for_truck_creates_trip_and_advances_cursor(): void
    {
        $truck = $this->freeTruck();
        $truck->update(['status' => 'free']);

        $cursorsBefore = MiningOrder::where('active', true)->pluck('wrr_cursor', 'id');

        app(RouteAssignmentService::class)->assignForTruck($truck);

        $truck->refresh();
        $this->assertSame('to_miner', $truck->status->value, 'Самосвал должен уехать на забой');

        $trip = TruckTrip::where('truck_id', $truck->id)->whereNull('completed_at')->first();
        $this->assertNotNull($trip, 'Должен быть создан активный рейс');
        $this->assertNotNull($trip->mining_order_id, 'Рейс должен быть привязан к маршруту');
        $this->assertNotNull($trip->zone_id, 'Рейсу должна быть назначена зона выгрузки');

        $order = MiningOrder::findOrFail($trip->mining_order_id);
        $cursorBefore = (float) ($cursorsBefore[$order->id] ?? 0);
        $this->assertEqualsWithDelta(
            $cursorBefore + 1,
            (float) $order->wrr_cursor,
            0.001,
            'wrr_cursor выбранного маршрута должен продвинуться ровно на 1'
        );
        $this->assertNotNull($order->last_assigned_at, 'last_assigned_at должен зафиксироваться');
    }
}
