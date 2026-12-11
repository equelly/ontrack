<?php

namespace Tests\Feature;

use App\Services\Simulation\InfrastructureImporter;
use App\Services\Simulation\SimulationConfig;
use App\Services\Simulation\SimulationEngine;
use App\Services\Simulation\ShiftDataset;
use App\Models\Truck;
use App\Models\Miner;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/**
 * Полный конвейер сравнения: датасет v1 → конфиг → SimulationEngine → метрики.
 *
 * Ключевые контракты движка (новые метрики сравнения):
 *   - volume_by_rock_m3: объёмы по породам в м³ (конвертация т→м³ по плотности);
 *   - wait_loading_min / wait_unloading_min: орг. простои;
 *   - квоты round-robin: все забои обслуживаются (не только короткоплечные);
 *   - фактические события датасета (entity_ref → id БД) применяются.
 */
class SimulationCompareFeatureTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        // Мир демо-карьера (одна механика для демо и внедрения).
        (new InfrastructureImporter('quarry.json'))->import(true);
        // Маршруты (MiningOrder) — как DemoSeeder::seedMiningOrdersForWorld:
        // пара «забой → перегрузка» + зона перегрузки с породой забоя.
        $this->seedOrders();
    }

    /** Минер→дамп→зона: та же логика, что DemoSeeder::seedMiningOrdersForWorld. */
    private function seedOrders(): void
    {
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
    }

    /** Конфиг из датасета: как CompareSimulation::buildConfig. */
    private function buildConfigFromDataset(ShiftDataset $dataset): SimulationConfig
    {
        $events = [];
        foreach ($dataset->events() as $ev) {
            $id = $ev['entity'] === 'truck'
                ? Truck::where('number', $ev['entity_ref'])->value('id')
                : Miner::where('name_miner', $ev['entity_ref'])->value('id');
            if ($id !== null) {
                $events[] = [
                    'time' => $ev['time'], 'entity' => $ev['entity'], 'entity_id' => $id,
                    'type' => 'org_downtime', 'duration_min' => (int) $ev['duration_min'],
                ];
            }
        }
        $payload = [
            'shift' => $dataset->raw()['shift'],
            'metrics_from_modular' => $dataset->metrics(),
            'events' => $events,
            'actual_results' => $dataset->actualResults(),
        ];
        $tmp = storage_path('app/sim-test.json');
        file_put_contents($tmp, json_encode($payload, JSON_UNESCAPED_UNICODE));
        return new SimulationConfig($tmp);
    }

    public function test_engine_reports_all_rock_volumes_in_m3(): void
    {
        $dataset = ShiftDataset::load('2026-10-15-sinteticheskaya');
        $result = (new SimulationEngine($this->buildConfigFromDataset($dataset)))->run();

        // Все 4 породы мира возятся (квоты round-robin, не только руда).
        $byRock = $result['volume_by_rock_m3'];
        $this->assertArrayHasKey('руда', $byRock);
        $this->assertArrayHasKey('вскрыша', $byRock);
        $this->assertArrayHasKey('песчаник', $byRock);
        $this->assertArrayHasKey('известняк', $byRock);
        foreach ($byRock as $rock => $vol) {
            $this->assertGreaterThan(0, $vol, "Порода {$rock} должна возиться");
        }

        // Единицы: руда в м³ через плотность 3.5 — тонны/3.5 < тонн.
        // Сумма по породам = total_volume_m3 (м³, не тонны).
        $this->assertEqualsWithDelta(
            array_sum($byRock), $result['total_volume_m3'], 1.0
        );
        // Объём разумный для 8 машин × 12 ч (не тонны: тонны дали бы ~5000).
        $this->assertLessThan(2500, $result['total_volume_m3']);
        $this->assertGreaterThan(500, $result['total_volume_m3']);
    }

    public function test_engine_reports_org_downtime_waits(): void
    {
        $dataset = ShiftDataset::load('2026-10-15-sinteticheskaya');
        $result = (new SimulationEngine($this->buildConfigFromDataset($dataset)))->run();

        $this->assertArrayHasKey('wait_loading_min', $result);
        $this->assertArrayHasKey('wait_unloading_min', $result);
        $this->assertGreaterThanOrEqual(0, $result['wait_loading_min']);
        $this->assertGreaterThanOrEqual(0, $result['wait_unloading_min']);
        // 8 машин на 4 забоя: очередь погрузки в течение смены случается
        // (при нуле метрика бессмысленна — модель не считает очередь).
        $this->assertGreaterThan(0, $result['wait_loading_min']);
    }

    public function test_dataset_events_limit_rock_flow(): void
    {
        // Грубая однозначная проверка применения событий: все 4 забоя
        // в простое всю смену → ни одного рейса, объём 0.
        // (Тонкая проверка через miner_kio некорректна: квоты round-robin
        // компенсируют занятость рабочих забоев — KIO может даже вырасти.)
        $dataset = ShiftDataset::load('2026-10-15-sinteticheskaya');
        $raw = $dataset->raw();

        // События «весь карьер стоит» — в формате конфига (entity_id, не ref).
        $raw['events'] = Miner::all()->map(fn ($m) => [
            'time' => '07:30', 'entity' => 'miner', 'entity_id' => $m->id,
            'duration_min' => 720,
        ])->all();

        $tmp = storage_path('app/sim-test-allstop.json');
        file_put_contents($tmp, json_encode($raw, JSON_UNESCAPED_UNICODE));
        $config = new SimulationConfig($tmp);
        $this->assertSame(4, count($config->events), 'Config должен распарсить 4 события');
        $result = (new SimulationEngine($config))->run();

        // Событие 07:30 применяется с тика 1 (на тике 0 его окно ещё не
        // наступило): единственные рейсы — назначения самого первого тика
        // (8 машин → 4 забоя, лимит 1 машина/забой = 4 рейса). Дальше
        // все забои недоступны до конца смены — новых назначений нет.
        $this->assertSame(4, $result['trips_count'], 'Всё после первого тика должно стоять; только 4 рейса первого тика');
    }

    public function test_guard_blocks_compare_in_production(): void
    {
        config(['app.demo_mode' => false]);
        $this->artisan('simulation:compare', ['dataset' => '2026-10-15-sinteticheskaya'])
            ->expectsOutputToContain('Демо-режим отключён')
            ->assertExitCode(1);
    }
}
