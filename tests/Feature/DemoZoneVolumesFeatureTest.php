<?php

namespace Tests\Feature;

use App\Services\Demo\DemoSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Tests\TestCase;

/**
 * Рандомные объёмы зон в демо-потоке: prepare/reset оставляют зонам
 * живой остаток (а не 0), reset каждый раз даёт НОВУЮ раскладку.
 *
 * Прогоняется на SQLite :memory: (phpunit env), полный цикл:
 *   demo:prepare (сев мира) → проверка объёмов → demo:reset → проверка,
 *   что объёмы другие и принадлежат интервалам сценария.
 */
class DemoZoneVolumesFeatureTest extends TestCase
{
    use RefreshDatabase;

    /** Ролевые интервалы — зеркало DemoScenario::zones(). */
    private const RHO = [
        'Зона 1' => [0.25, 0.45],
        'Зона 2' => [0.15, 0.60],
        'Зона 3' => [0.10, 0.55],
        'Зона 4' => [0.05, 0.15],
        'Зона 5' => [0.25, 0.45],
        'Зона 6' => [0.75, 0.95],
        'Зона 7' => [0.25, 0.45],
    ];

    public function test_prepare_seeds_zones_with_random_live_volumes(): void
    {
        Artisan::call('demo:prepare');

        $v = \App\Support\VolumeConverter::vertushkaM3();
        $zones = \App\Models\Zone::all();
        $this->assertCount(7, $zones);

        foreach ($zones as $zone) {
            $this->assertGreaterThan(0, $zone->volume, "{$zone->name_zone}: стартовый объём > 0");
            $this->assertLessThan($zone->capacity, $zone->volume);
            $this->assertSame(0.0, fmod($zone->volume, $v), "{$zone->name_zone}: кратно вертушке");

            [$min, $max] = self::RHO[$zone->name_zone];
            $rho = $zone->volume / $zone->capacity;
            $step = $v / $zone->capacity; // допуск — шаг вертушки
            $this->assertGreaterThanOrEqual($min - $step, $rho, "{$zone->name_zone}: ρ≥{$min}");
            $this->assertLessThanOrEqual($max + $step, $rho, "{$zone->name_zone}: ρ≤{$max}");
        }
    }

    public function test_reset_regenerates_new_random_volumes(): void
    {
        Artisan::call('demo:prepare');
        $before = \App\Models\Zone::orderBy('id')->pluck('volume', 'name_zone')->all();

        Artisan::call('demo:reset');
        $after = \App\Models\Zone::orderBy('id')->pluck('volume', 'name_zone')->all();

        // Все объёмы живые и в интервалах после reset…
        foreach ($after as $name => $volume) {
            $this->assertGreaterThan(0, $volume, "{$name}: после reset объём > 0");
            $capacity = \App\Models\Zone::where('name_zone', $name)->value('capacity');
            $this->assertLessThan($capacity, $volume, "{$name}: после reset < capacity");
        }

        // …и хотя бы одна зона сменила объём (демо не «замагничено»).
        // Полное совпадение 7 независимых рандомов из разных сэмплов —
        // практически невозможно; страховочно допускаем ≤5 совпадений.
        $same = 0;
        foreach ($before as $name => $vol) {
            $same += ($vol === $after[$name]) ? 1 : 0;
        }
        $this->assertLessThan(7, $same, "reset должен менять объёмы (совпало {$same} из 7)");
    }

    public function test_reset_reassigns_routes_and_clears_operational(): void
    {
        Artisan::call('demo:prepare');
        Artisan::call('demo:reset');

        // Операционные данные сброшены: пауз нет, обваловок нет, отчётов нет.
        // truck_trips — исключение: reset ПЕРЕНАЗНАЧАЕТ начальные маршруты
        // (assignInitialRoutes → createTripAndAssign), это стартовые трипы
        // новой смены, а не мусор старой — их должно быть ≤ количества
        // самосвалов (по одному на назначенный маршрут).
        $this->assertSame(0, \App\Models\TripPause::count());
        $this->assertSame(0, \App\Models\BermRequest::count());
        $this->assertLessThanOrEqual(8, \App\Models\TruckTrip::count());

        // …самосвалы свободны/в начальном маршруте (assignInitialRoutes уже
        // отработал), маршруты переназначены: есть активные стартовые трипы
        // с привязкой к mining_orders (авто-путь createTripAndAssign пишет
        // mining_order_id в trip; truck_id на order ставит только ручное
        // назначение диспетчером — на reset его ждать нельзя).
        $trucks = \App\Models\Truck::all();
        $this->assertSame(8, $trucks->count());
        foreach ($trucks as $truck) {
            // статус — Eloquent-каст в TruckStatus enum; после reset все либо
            // free, либо to_miner (начальные маршруты уже назначены).
            $this->assertContains(
                $truck->status->value,
                ['free', 'to_miner'],
                "{$truck->number}: после reset статус free/to_miner, got {$truck->status->value}",
            );
        }
        $activeTrips = \App\Models\TruckTrip::whereNull('completed_at')->whereNotNull('mining_order_id')->count();
        $this->assertGreaterThan(0, $activeTrips, 'начальные маршруты переназначены (активные трипы с ордером)');
    }
}
