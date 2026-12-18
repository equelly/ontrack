<?php

namespace Tests\Feature;

use App\Models\MiningOrder;
use App\Models\SystemSetting;
use App\Services\RouteOptimizerService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Mockery;
use Tests\TestCase;

/**
 * Атомарность RouteOptimizerService::optimize() (аудит пром-безопасности).
 *
 * Раньше optimize() деактивировал ВСЕ маршруты ВНЕ транзакции, потом
 * считал раунды (чтения зон/дистанций) и по одному активировал выбранные.
 * Любое исключение между шагами оставляло все маршруты выключенными —
 * самосвалы без назначений, производство стоит. Плюс параллельные вызовы
 * (кнопка диспетчера + ShiftPlanningService) перехлёстывались обновлениями.
 *
 * Теперь: расчёт — ДО транзакции (чистые чтения), затем атомарный свап
 * (деактивация всех + сброс WRR-курсоров + активация выбранных) внутри
 * DB::transaction() под lockForUpdate по mining_orders.
 */
class RouteOptimizerAtomicSwapTest extends TestCase
{
    use RefreshDatabase;

    private RouteOptimizerService $service;

    protected function setUp(): void
    {
        parent::setUp();
        Artisan::call('demo:prepare');
        $this->service = app(RouteOptimizerService::class);
    }

    /**
     * Снимок состояния маршрутов: сравниваем только реально
     * записанные в БД значения (без кастов моделей).
     */
    private function snapshot(): array
    {
        return MiningOrder::query()
            ->orderBy('id')
            ->get(['id', 'active', 'wrr_cursor', 'zone_id'])
            ->map(fn ($o) => $o->getAttributes())
            ->all();
    }

    private function assertSnapshotUnchanged(array $before): void
    {
        $after = $this->snapshot();
        $this->assertSame(
            count($before),
            count($after),
            'Количество маршрутов не должно меняться'
        );

        foreach ($before as $i => $row) {
            $this->assertEquals(
                $row,
                $after[$i],
                "Маршрут id={$row['id']} изменился — свап должен быть атомарным (всё или ничего)"
            );
        }
    }

    /**
     * РЕГРЕССИЯ (главный сценарий аварии): расчёт упал (зоны/дистанции
     * недоступны) — маршруты ДОЛЖНЫ остаться в прежнем состоянии.
     * До фикса деактивация всех уже была бы закоммичена.
     */
    public function test_failure_in_computation_phase_writes_nothing(): void
    {
        // Дистинктивное состояние: два маршрута активны, курсоры ненулевые —
        // успешный optimize() обязательно изменил бы это.
        MiningOrder::query()->update(['active' => false, 'wrr_cursor' => 0]);
        MiningOrder::query()->limit(2)->update(['active' => true, 'wrr_cursor' => 13]);
        $before = $this->snapshot();

        $optimizer = Mockery::mock(RouteOptimizerService::class)
            ->shouldAllowMockingProtectedMethods()
            ->makePartial();
        $optimizer->shouldReceive('getAllRoutesWithScore')
            ->andThrow(new \RuntimeException('сбой расчёта: зоны/дистанции недоступны'));

        try {
            $optimizer->optimize();
            $this->fail('optimize() должен был выбросить исключение в фазе расчёта');
        } catch (\RuntimeException $e) {
            // ожидаемо: упало ДО транзакции
        }

        $this->assertSnapshotUnchanged($before);
    }

    /**
     * АТОМАРНОСТЬ СВАПА: сбой на первой активации (уже после деактивации
     * всех и сброса курсоров) — транзакция откатывается полностью,
     * состояние БД идентично исходному.
     */
    public function test_failure_mid_swap_rolls_back_completely(): void
    {
        // Все маршруты активны с ненулевыми курсорами — противоположность
        // того, что оставил бы «успешный» (но незавершённый) прогон.
        MiningOrder::query()->update(['active' => true, 'wrr_cursor' => 13, 'last_assigned_at' => null]);
        $before = $this->snapshot();

        // Бросаем исключение на 3-м UPDATE mining_orders:
        // 1-й — деактивация всех, 2-й — сброс курсоров, 3-й — активация.
        $armed = true;
        $updateNo = 0;
        DB::listen(function ($query) use (&$armed, &$updateNo) {
            if (!$armed) {
                return;
            }
            $sql = strtolower((string) $query->sql);
            if (str_starts_with($sql, 'update') && str_contains($sql, 'mining_orders')) {
                $updateNo++;
                if ($updateNo === 3) {
                    $armed = false;
                    throw new \RuntimeException('сбой при активации маршрута');
                }
            }
        });

        try {
            $this->service->optimize();
            $this->fail('optimize() должен был выбросить исключение в середине свапа');
        } catch (\RuntimeException $e) {
            // ожидаемо: транзакция должна откатиться целиком
        }

        $this->assertSame(3, $updateNo, 'Исключение должно случиться на первом UPDATE активации');
        $this->assertSnapshotUnchanged($before);
    }

    /**
     * Happy path не сломан: маршруты активируются, zone_id фиксируется,
     * WRR-курсоры сбрасываются, статистика соответствует БД.
     */
    public function test_successful_optimize_activates_routes_and_resets_cursors(): void
    {
        // Ненулевые курсоры — оптимизация обязана их сбросить.
        MiningOrder::query()->update(['wrr_cursor' => 5]);

        $result = $this->service->optimize();

        $this->assertSame('auto', $result['mode']);
        $this->assertArrayNotHasKey('error', $result);
        $this->assertNotEmpty($result['activated'], 'Демо-мир должен давать активируемые маршруты');
        $this->assertNotEmpty($result['rounds']);

        // Все курсоры сброшены в 0
        $this->assertSame(
            0,
            MiningOrder::where('wrr_cursor', '!=', 0)->count(),
            'optimize() должен обнулить все WRR-курсоры'
        );

        // Активны ровно выбранные маршруты, zone_id совпадает с назначением
        $this->assertSame(
            count($result['activated']),
            MiningOrder::where('active', true)->count(),
            'Активных маршрутов должно быть ровно столько, сколько назначено'
        );

        foreach ($result['activated'] as $assignment) {
            $order = MiningOrder::where('miner_id', $assignment['miner_id'])
                ->where('dump_id', $assignment['dump_id'])
                ->first();
            $this->assertNotNull($order, "Маршрут {$assignment['miner_id']}→{$assignment['dump_id']} должен существовать");
            $this->assertTrue((bool) $order->active);
            $this->assertEquals($assignment['zone_id'], $order->zone_id);
        }

        // Статистика соответствует фактическому состоянию БД
        $this->assertSame(
            MiningOrder::where('active', true)->count(),
            $result['stats']['active_routes']
        );
    }

    /** Ручной режим: optimize() не пишет ничего. */
    public function test_manual_mode_writes_nothing(): void
    {
        MiningOrder::query()->update(['active' => true, 'wrr_cursor' => 13]);
        $before = $this->snapshot();

        SystemSetting::setRouteActivationMode('manual');
        $result = $this->service->optimize();

        $this->assertArrayHasKey('error', $result);
        $this->assertSame('manual', $result['mode']);
        $this->assertArrayNotHasKey('activated', $result);
        $this->assertSnapshotUnchanged($before);
    }
}
