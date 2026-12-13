<?php

namespace App\Console\Commands;

use App\Console\Traits\GuardsDemoMode;
use App\Models\Miner;
use App\Models\Truck;
use App\Services\Simulation\ShiftDataset;
use App\Services\Simulation\SimulationConfig;
use App\Services\Simulation\SimulationEngine;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Storage;

/**
 * Сравнение систем распределения: факт («чёрный ящик» датасета) vs наша
 * система (SimulationEngine).
 *
 * Запуск: php artisan simulation:compare {dataset}
 *   dataset — путь к JSON (absolute/relative) или имя из database/seeders/data/shifts/
 *   (например: 2026-10-15-sinteticheskaya).
 *
 * Формат датасета v1 — см. ShiftDataset. Ключевое:
 *   - origin=synthetic — пометка «синтетический» (цифр нет, не выдаём за историю);
 *   - actual_results — «ЧЁРНЫЙ ЯЩИК»: факт смены печатается только ПОСЛЕ
 *     прогона симуляции (система не подгоняется под факт);
 *   - события — по стабильным ссылкам entity_ref (номер самосвала/имя забоя),
 *     не по id БД: датасеты переживают пересевы.
 *
 * Инфраструктура (забои, самосвалы, зоны, расстояния, породы, delivery)
 * загружается из БД — мир построен demo:prepare (quarry.json через
 * InfrastructureImporter) или мастером при внедрении.
 *
 * Только демо-среда (GuardsDemoMode): прогоны исторических данных —
 * инструмент демо-стенда. Демо и рабочая среда разделены и используют
 * одно ядро (SimulationEngine, симуляция в памяти без записи в БД).
 */
class CompareSimulation extends Command
{
    use GuardsDemoMode;

    protected $signature = 'simulation:compare {dataset}';
    protected $description = 'Сравнение: факт (чёрный ящик датасета) vs симуляция (наша система)';

    public function handle(): int
    {
        if (!$this->checkDemoMode('simulation:compare')) {
            return self::FAILURE;
        }

        // 1. Датасет (валидированный ShiftDataset v1)
        try {
            $dataset = ShiftDataset::load($this->argument('dataset'));
        } catch (\InvalidArgumentException $e) {
            $this->error($e->getMessage());
            return self::FAILURE;
        }

        $this->info("=== Сравнение систем распределения ===");
        $this->info('Датасет: ' . $this->argument('dataset'));
        $this->info('Источник: ' . ($dataset->isSynthetic() ? 'СИНТЕТИЧЕСКИЙ' : 'историческая смена'));
        if ($dataset->isSynthetic()) {
            $this->line('  (синтетический факт: цифр истории нет, модель «как работала система без WRR»)');
        }

        // 2. Конфиг симуляции: БД-инфраструктура + метрики смены из датасета
        $config = $this->buildConfig($dataset);
        if (!$config) {
            return self::FAILURE;
        }

        $this->info("\nЗагрузка данных...");
        $this->info('  Смена: ' . $config->shiftStart->format('d.m H:i') . ' → ' . $config->shiftEnd->format('d.m H:i'));
        $this->info("  Забоев: {$config->miners->count()}");
        $this->info("  Самосвалов: {$config->trucks->count()}");
        $this->info("  Зон: {$config->zones->count()}");
        $this->info("  Событий простоя: " . count($dataset->events()));
        $this->info("  Средняя скорость: {$config->avgSpeed} км/ч");
        $this->info("  Время погрузки: {$config->avgLoadTime} мин / разгрузки: {$config->avgUnloadTime} мин");

        // 3. Прогон НАШЕЙ системы (до вскрытия чёрного ящика!)
        $this->info("\nЗапуск симуляции нашей системы...");
        $engine = new SimulationEngine($config);
        $simulated = $engine->run();

        // 4. Вскрытие чёрного ящика — факт печатается только после прогона
        $actual = $dataset->actualResults();
        $this->info("\n" . str_repeat('=', 80));
        $this->info('ЧЁРНЫЙ ЯЩИК ВСКРЫТ: факт смены');
        $this->info(str_repeat('=', 80));
        $this->info('  рейсов: ' . ($actual['trips_count'] ?? '—') . ', объём: ' . ($actual['total_volume_m3'] ?? '—') . ' м³');
        $byRock = $actual['volume_by_rock_m3'] ?? [];
        foreach ($byRock as $rock => $vol) {
            $this->info("    {$rock}: {$vol} м³");
        }
        $this->info('  ожидание погрузки: ' . ($actual['wait_loading_min'] ?? '—') . ' мин');
        $this->info('  ожидание разгрузки: ' . ($actual['wait_unloading_min'] ?? '—') . ' мин');

        // 5. Сравнительная таблица
        $this->info("\n" . str_repeat('=', 80));
        $this->info('СРАВНИТЕЛЬНАЯ ТАБЛИЦА: факт vs наша система');
        $this->info(str_repeat('=', 80));

        $headers = ['Метрика', 'Факт', 'Система (наша)', 'Δ (система к факту)'];
        $rows = [
            ['Рейсов', $actual['trips_count'] ?? '—', $simulated['trips_count'], $this->diff($actual['trips_count'] ?? 0, $simulated['trips_count'])],
            ['Объём за смену (м³)', $actual['total_volume_m3'] ?? '—', $simulated['total_volume_m3'], $this->diff($actual['total_volume_m3'] ?? 0, $simulated['total_volume_m3'])],
            ['Ср. расстояние (км)', $actual['avg_distance_km'] ?? '—', $simulated['avg_distance'], $this->diff($actual['avg_distance_km'] ?? 0, $simulated['avg_distance'])],
            ['Холостой пробег (км)', $actual['total_empty_km'] ?? '—', $simulated['total_empty_km'], $this->diff($actual['total_empty_km'] ?? 0, $simulated['total_empty_km'])],
            ['КИО самосвалов (%)', $actual['truck_kio_pct'] ?? '—', $simulated['truck_kio'], $this->diff($actual['truck_kio_pct'] ?? 0, $simulated['truck_kio'])],
            ['КИО экскаваторов (%)', $actual['miner_kio_pct'] ?? '—', $simulated['miner_kio'], $this->diff($actual['miner_kio_pct'] ?? 0, $simulated['miner_kio'])],
            ['Ожидание погрузки (мин)', $actual['wait_loading_min'] ?? '—', $simulated['wait_loading_min'], $this->diff($actual['wait_loading_min'] ?? 0, $simulated['wait_loading_min'])],
            ['Ожидание разгрузки (мин)', $actual['wait_unloading_min'] ?? '—', $simulated['wait_unloading_min'], $this->diff($actual['wait_unloading_min'] ?? 0, $simulated['wait_unloading_min'])],
        ];

        // Объёмы по породам — отдельной секцией (породы факта и системы)
        $rocksActual = $actual['volume_by_rock_m3'] ?? [];
        $rocksSim = $simulated['volume_by_rock_m3'] ?? [];
        foreach (array_unique([...array_keys($rocksActual), ...array_keys($rocksSim)]) as $rock) {
            $rows[] = [
                "Объём: {$rock} (м³)",
                $rocksActual[$rock] ?? 0,
                $rocksSim[$rock] ?? 0,
                $this->diff($rocksActual[$rock] ?? 0, $rocksSim[$rock] ?? 0),
            ];
        }

        $this->table($headers, $rows);

        // 6. JSON-результат для UI/документации
        $result = [
            'dataset'     => $this->argument('dataset'),
            'origin'      => $dataset->origin(),
            'shift'       => $dataset->raw()['shift'],
            'parameters'  => [
                'avg_speed'       => $config->avgSpeed,
                'avg_load_time'   => $config->avgLoadTime,
                'avg_unload_time' => $config->avgUnloadTime,
                'time_step_min'   => $config->timeStepMinutes,
            ],
            'actual'    => $actual,
            'simulated' => $simulated,
        ];

        $basename = pathinfo((string) $this->argument('dataset'), PATHINFO_FILENAME);
        $filename = "simulation/result_{$basename}.json";
        Storage::put($filename, json_encode($result, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT));
        $this->info("\nРезультат сохранён: storage/app/{$filename}");

        return self::SUCCESS;
    }

    /**
     * Конфиг симуляции из датасета v1: метрики + события (entity_ref → id БД).
     */
    private function buildConfig(ShiftDataset $dataset): ?SimulationConfig
    {
        // Совместимость: SimulationConfig читает старый формат (metrics_from_modular,
        // entity_id). Датасет v1 конвертируется на лету.
        $events = [];
        foreach ($dataset->events() as $ev) {
            // Сначала готовый entity_id из датасета (import:shift резолвит
            // события на лету по свежезасеянным справочникам), с проверкой
            // существования; fallback — стабильная entity_ref.
            $id = !empty($ev['entity_id']) && $this->entityExists($ev['entity'], (int) $ev['entity_id'])
                ? (int) $ev['entity_id']
                : null;
            if ($id === null) {
                $id = $this->resolveEntityId($ev['entity'], $ev['entity_ref']);
            }
            if ($id === null) {
                $this->warn("  ⚠ событие пропущено: {$ev['entity']} «{$ev['entity_ref']}» не найден в БД");
                continue;
            }
            $events[] = [
                'time'         => $ev['time'],
                'entity'       => $ev['entity'],
                'entity_id'    => $id,
                'type'         => $ev['type'] ?? 'org_downtime',
                'duration_min' => (int) $ev['duration_min'],
            ];
        }

        $payload = [
            'shift' => $dataset->raw()['shift'],
            'metrics_from_modular' => [
                'avg_speed_kmh'     => $dataset->metrics()['avg_speed_kmh'],
                'avg_load_time_min' => $dataset->metrics()['avg_load_time_min'],
                'avg_unload_time_min' => $dataset->metrics()['avg_unload_time_min'],
            ],
            'events' => $events,
            'actual_results' => $dataset->actualResults(),
        ];

        // Тот же путь загрузки, что раньше (SimulationConfig читает JSON-файл):
        // пишем во временный файл и отдаём конструктору.
        $tmp = storage_path('app/simulation-compare-tmp.json');
        if (!is_dir(dirname($tmp))) {
            mkdir(dirname($tmp), 0775, true);
        }
        file_put_contents($tmp, json_encode($payload, JSON_UNESCAPED_UNICODE));
        try {
            return new SimulationConfig($tmp);
        } catch (\InvalidArgumentException $e) {
            $this->error($e->getMessage());
            return null;
        } finally {
            @unlink($tmp);
        }
    }

    /** Существует ли сущность с этим id (проверка entity_id из датасета). */
    private function entityExists(string $entity, int $id): bool
    {
        if ($entity === 'truck') {
            return Truck::whereKey($id)->exists();
        }
        if ($entity === 'miner') {
            return Miner::whereKey($id)->exists();
        }
        return false;
    }

    /** entity_ref (номер самосвала / имя забоя) → id в БД. */
    private function resolveEntityId(string $entity, string $ref): ?int
    {
        if ($entity === 'truck') {
            return Truck::where('number', $ref)->value('id');
        }
        if ($entity === 'miner') {
            return Miner::where('name_miner', $ref)->value('id');
        }
        return null;
    }

    /**
     * Разница в % (система к факту).
     */
    private function diff($actual, $simulated): string
    {
        if ($actual == 0) return '—';
        $pct = round((($simulated - $actual) / $actual) * 100, 1);
        $sign = $pct > 0 ? '+' : '';
        return "{$sign}{$pct}%";
    }
}
