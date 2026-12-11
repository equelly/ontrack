<?php

namespace Tests\Feature;

use App\Services\Simulation\InfrastructureImporter;
use App\Services\Simulation\ShiftDataset;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/**
 * Режим сравнения в UI диспетчера (трейт WithComparisonControl).
 *
 * Контракты:
 *   - runComparison в демо-режиме запускает фоновый simulation:compare
 *     (PID-файл появляется, процесс завершается) и пишет result_*.json;
 *   - comparison_result читает результат (actual/simulated/origin);
 *   - openComparisonModal открывает модалку только при наличии результата;
 *   - вне демо-режима (production) действие отказывает (defence in depth).
 *
 * Полный Livewire-тест панели диспетчера требует авторизацию и Broadcast;
 * здесь тестируем трейт как есть: анонимный класс с трейтом и ролями.
 */
class ComparisonControlFeatureTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        // Мир демо-карьера (одна механика для демо и внедрения).
        (new InfrastructureImporter('quarry.json'))->import(true);
        // Маршруты (MiningOrder) — как DemoSeeder::seedMiningOrdersForWorld:
        // без ордеров движок не находит маршрутов и симуляция даёт 0 рейсов.
        foreach (\App\Models\MinerDumpDistance::with(['miner.currentRock', 'dump'])->get() as $md) {
            $rock = $md->miner?->currentRock;
            if (!$rock) {
                continue;
            }
            $zone = \App\Models\Zone::where('dump_id', $md->dump_id)
                ->whereHas('rocks', fn ($q) => $q->where('rocks.id', $rock->id))
                ->first();
            if (!$zone) {
                continue;
            }
            \App\Models\MiningOrder::firstOrCreate(
                ['miner_id' => $md->miner_id, 'dump_id' => $md->dump_id],
                ['zone_id' => $zone->id, 'rock_id' => $rock->id,
                 'distance_km' => $md->distance_km, 'active' => true, 'weight' => 100]
            );
        }
        // Чистые артефакты прошлых прогонов.
        @unlink(storage_path('app/simulation-compare.pid'));
        Storage::deleteDirectory('simulation');
        config(['app.demo_mode' => true]);
    }

    protected function tearDown(): void
    {
        @unlink(storage_path('app/simulation-compare.pid'));
        Storage::deleteDirectory('simulation');
        parent::tearDown();
    }

    /** Заглушка компонента с трейтом (без Livewire-обвязки). */
    private function panel(): object
    {
        return new class {
            use \App\Livewire\Traits\Dispatcher\WithComparisonControl;

            // Трейт шлёт notify/dispatch — Livewire Component API.
            // В заглушке перехватываем через __call.
            public array $notified = [];
            public function dispatch(string $event, array $params = []): void
            {
                $this->notified[] = ['event' => $event] + $params;
            }
        };
    }

    private function admin(): void
    {
        $this->actingAs(\App\Models\User::factory()->make([
            'position' => 'dispatcher',
            'role' => 'operational',
        ]));
        // actingAs с make() не пишет в БД: Auth::user() живёт в сессии.
        $this->assertNotNull(auth()->user());
    }

    public function test_comparison_datasets_listed_with_synthetic_label(): void
    {
        $panel = $this->panel();
        // Anonymous-заглушка не имеет Livewire-магии computed-свойств —
        // вызываем методы геттеров напрямую.
        $list = $panel->getComparisonDatasetsProperty();

        $this->assertArrayHasKey('2026-10-15-sinteticheskaya', $list);
        $this->assertSame('synthetic', $list['2026-10-15-sinteticheskaya']['origin']);
        $this->assertStringContainsString('синтетический', $list['2026-10-15-sinteticheskaya']['label']);
    }

    public function test_run_comparison_executes_and_writes_result(): void
    {
        $this->admin();
        $panel = $this->panel();
        $panel->comparisonDataset = '2026-10-15-sinteticheskaya';

        $panel->runComparison();

        // Process::start() неблокирующий: родительский shell выполняет
        // 'echo $! > pidfile' асинхронно — даём ему мгновение (как
        // runDemoShift с usleep(1.2с) постчеком). Буфер: 5с.
        $deadline = time() + 5;
        while (time() < $deadline) {
            if (is_file(storage_path('app/simulation-compare.pid'))) {
                break;
            }
            usleep(100000);
        }

        // Фоновый процесс запущен: PID-файл существует.
        // (Диагностика в сообщении: если notify не пуст — guard/ошибка запуска.)
        $this->assertFileExists(storage_path('app/simulation-compare.pid'),
            'PID-файл должен появиться; notified=' . json_encode($panel->notified, JSON_UNESCAPED_UNICODE));

        // Ждём завершения родительского shell (PID-файл живёт, пока жив bash).
        $deadline = time() + 10;
        while (time() < $deadline) {
            if (!$panel->comparisonRunning()) {
                break;
            }
            usleep(200000);
        }
        $this->assertFalse($panel->comparisonRunning(), 'Фоновый simulation:compare должен завершиться');

        // Полный прогон в СИНХРОННОМ artisan: фоновый процесс не видит
        // in-memory sqlite теста (свежая пустая база в подпроцессе —
        // «no such table: miners»), поэтому результат-контракт команды
        // проверяем синхронно в том же процессе/соединении.
        $exit = \Illuminate\Support\Facades\Artisan::call(
            'simulation:compare',
            ['dataset' => '2026-10-15-sinteticheskaya']
        );
        $this->assertSame(0, $exit, 'simulation:compare должен проходить по датасету: '
            . \Illuminate\Support\Facades\Artisan::output());

        // Результат записан и читается геттером comparison_result.
        $result = $panel->getComparisonResultProperty();
        $this->assertNotNull($result, 'result_*.json должен быть записан командой');
        $this->assertArrayHasKey('actual', $result);
        $this->assertArrayHasKey('simulated', $result);
        $this->assertSame('synthetic', $result['origin'] ?? '');
        $this->assertGreaterThan(0, (int) $result['simulated']['trips_count']);
    }

    public function test_open_comparison_modal_requires_result(): void
    {
        $this->admin();
        $panel = $this->panel();

        // Результата нет → toast-предупреждение, модалка закрыта.
        $panel->openComparisonModal();
        $this->assertFalse($panel->showComparisonModal);
        $this->assertNotEmpty($panel->notified);

        // После записи результата → модалка открывается.
        Storage::put('simulation/result_probe.json', json_encode([
            'dataset' => 'probe', 'origin' => 'synthetic',
            'shift' => ['date' => '2026-10-15', 'type' => 'day'],
            'parameters' => ['avg_speed' => 24, 'avg_load_time' => 5, 'avg_unload_time' => 3],
            'actual' => ['trips_count' => 1, 'total_volume_m3' => 5, 'volume_by_rock_m3' => ['руда' => 5],
                         'wait_loading_min' => 0, 'wait_unloading_min' => 0],
            'simulated' => ['trips_count' => 1, 'total_volume_m3' => 6,
                            'volume_by_rock_m3' => ['руда' => 6], 'wait_loading_min' => 0,
                            'wait_unloading_min' => 0],
        ]));
        $panel->openComparisonModal();
        $this->assertTrue($panel->showComparisonModal);

        $panel->closeComparisonModal();
        $this->assertFalse($panel->showComparisonModal);
    }

    public function test_run_comparison_refuses_in_production(): void
    {
        config(['app.demo_mode' => false]);
        $this->admin();
        $panel = $this->panel();
        $panel->comparisonDataset = '2026-10-15-sinteticheskaya';

        $panel->runComparison();

        // Отказ: notify error, фоновый процесс не поднимался.
        $this->assertNotEmpty($panel->notified);
        $this->assertSame('error', $panel->notified[0]['type'] ?? null);
        $this->assertFileDoesNotExist(storage_path('app/simulation-compare.pid'));
    }
}
