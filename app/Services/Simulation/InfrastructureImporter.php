<?php

namespace App\Services\Simulation;

use App\Models\Dump;
use App\Models\Miner;
use App\Models\MinerDumpDistance;
use App\Models\MinerRockQuality;
use App\Models\Rock;
use App\Models\Zone;
use App\Models\Truck;
use App\Models\TruckModel;
use Illuminate\Support\Facades\DB;

/**
 * InfrastructureImporter — загрузка «мира карьера» из JSON-файла.
 *
 * ОДНА механика для двух задач (одна и та же работа, честная):
 *   1. Демо: DemoSeeder::prepare() строит мир из database/seeders/data/quarry.json
 *      (wipe + import) — воспроизводимый demo:reset.
 *   2. Внедрение: парк/породы/забои/зоны/расстояния реального карьера грузятся
 *      тем же импортером (updateOrCreate — идемпотентно, НЕ затирает ручные
 *      правки мастера).
 *
 * Формат database/seeders/data/quarry.json (v1):
 * {
 *   "version": 1,
 *   "rocks":  [{"code": "руда", "quality_controlled": true, "density": 3.5}],
 *   "truck_models": [{"code": "БелАЗ-75131", "brand": "БелАЗ", "model": "75131",
 *                      "load_capacity": 90, "fuel_capacity": 600, "fuel_consumption": 40}],
 *   "trucks": [{"code": "А001АА", "number": "А001АА", "model": "БелАЗ-75131"}],
 *   "miners": [{"code": "ЭКГ-10", "name": "ЭКГ-10", "rock": "руда",
 *                "capacity_per_trip": 25, "target_load_time": 180}],
 *   "dumps":  [{"code": "Перегрузка №1", "name": "Перегрузка №1"}],
 *   "zones":  [{"code": "Зона 1", "name": "Зона 1", "dump": "Перегрузка №1",
 *                "rocks": ["руда"], "capacity_m3": 22800, "fill_fraction": [0.25, 0.45],
 *                "delivery": true, "target_quality": {"fe": {"target": 55.0}}}],
 *   "distances": [{"miner": "ЭКГ-10", "dump": "Перегрузка №1", "km": 1.2}],
 *   "miner_quality": [{"miner": "ЭКГ-10", "rock": "руда",
 *                        "quality_params": {"fe": 56.1, "s": 0.9}}]
 * }
 *
 * ВАЖНО: сущности связываются по стабильным КОДАМ (code/name), не по id БД —
 * датасет переживает пересевы. fill_fraction — интервал случайного начального
 * заполнения (для демо-режима; вне демо берётся min).
 */
class InfrastructureImporter
{
    private array $json;
    private array $maps = [];

    /** Загрузить JSON мира карьера. */
    public function __construct(string $path)
    {
        $full = is_file($path)
            ? $path
            : database_path("seeders/data/{$path}" . (!str_ends_with($path, '.json') ? '.json' : ''));

        if (!is_file($full)) {
            throw new \InvalidArgumentException("Файл инфраструктуры не найден: {$path}");
        }
        $raw = file_get_contents($full);
        $json = json_decode((string) $raw, true);
        if (json_last_error() !== JSON_ERROR_NONE) {
            throw new \InvalidArgumentException("Ошибка JSON в {$path}: " . json_last_error_msg());
        }
        if ((int) ($json['version'] ?? 0) !== 1) {
            throw new \InvalidArgumentException("{$path}: version ожидается 1");
        }
        $this->json = $json;
    }

    /**
     * Импорт мира. $wipe=true — полное пересоздание (демо), false —
     * updateOrCreate по кодам (внедрение: не трогает ручные правки).
     *
     * @return array счётчики для отчёта
     */
    public function import(bool $wipe = false): array
    {
        if ($wipe) {
            $this->wipe();
        }
        // MinerObserver создаёт MiningOrder при Miner::create — мешает ручному
        // засеву (см. DemoSeeder::prepare, тот же приём).
        Miner::flushEventListeners();
        MinerDumpDistance::flushEventListeners();

        return [
            'rocks'        => $this->importRocks(),
            'truck_models' => $this->importTruckModels(),
            'trucks'       => $this->importTrucks(),
            'miners'       => $this->importMiners(),
            'dumps'        => $this->importDumps(),
            'zones'        => $this->importZones(),
            'distances'    => $this->importDistances(),
            'quality'      => $this->importMinerQuality(),
        ];
    }

    private function wipe(): void
    {
        // Тот же порядок, что DemoSeeder::WIPE_TABLES (FK-safe).
        $tables = [
            'truck_trips', 'trip_pauses', 'miner_pauses', 'ai_alerts',
            'berm_requests', 'shift_reports', 'truck_planned_tasks',
            'mining_orders', 'miner_dump_distances',
            'miner_rock_quality', 'quality_metrics',
            'miner_rock', 'rock_zone',
            'zones', 'dumps', 'trucks', 'truck_models', 'miners', 'rocks',
            'mashines',
        ];
        \Illuminate\Support\Facades\Schema::disableForeignKeyConstraints();
        foreach ($tables as $t) {
            if (\Illuminate\Support\Facades\Schema::hasTable($t)) {
                DB::table($t)->truncate();
            }
        }
        \Illuminate\Support\Facades\Schema::enableForeignKeyConstraints();
    }

    private function importRocks(): int
    {
        $n = 0;
        foreach ($this->json['rocks'] ?? [] as $r) {
            Rock::updateOrCreate(
                ['name_rock' => $r['code']],
                [
                    'quality_controlled' => (bool) ($r['quality_controlled'] ?? false),
                    'density'            => $r['density'] ?? null,
                ]
            );
            $n++;
        }
        return $n;
    }

    private function importTruckModels(): int
    {
        $n = 0;
        foreach ($this->json['truck_models'] ?? [] as $m) {
            TruckModel::updateOrCreate(
                ['full_name' => $m['code']],
                [
                    'brand'            => $m['brand'] ?? null,
                    'model'            => $m['model'] ?? null,
                    'load_capacity'    => $m['load_capacity'] ?? 90,
                    'fuel_capacity'    => $m['fuel_capacity'] ?? 600,
                    'fuel_consumption' => $m['fuel_consumption'] ?? 40,
                ]
            );
            $n++;
        }
        return $n;
    }

    private function importTrucks(): int
    {
        $n = 0;
        foreach ($this->json['trucks'] ?? [] as $t) {
            $model = TruckModel::where('full_name', $t['model'] ?? '')->first();
            if (!$model) {
                continue;
            }
            Truck::updateOrCreate(
                ['number' => $t['code']],
                [
                    'load_capacity'      => $t['load_capacity'] ?? $model->load_capacity,
                    'truck_model_id'     => $model->id,
                    'status'             => $t['status'] ?? 'free',
                    'fuel_level'         => $t['fuel_level'] ?? 100,
                ]
            );
            $n++;
        }
        return $n;
    }

    private function importMiners(): int
    {
        $n = 0;
        foreach ($this->json['miners'] ?? [] as $m) {
            $rock = Rock::where('name_rock', $m['rock'] ?? '')->first();
            $miner = Miner::updateOrCreate(
                ['name_miner' => $m['code']],
                [
                    'capacity_per_trip' => $m['capacity_per_trip'] ?? 50,
                    'target_load_time' => $m['target_load_time'] ?? 180,
                    'current_rock_id'  => $rock?->id,
                    'status'            => $m['status'] ?? 'active',
                ]
            );
            if ($rock) {
                $miner->rocks()->syncWithoutDetaching([$rock->id]);
            }
            $n++;
        }
        return $n;
    }

    private function importDumps(): int
    {
        $n = 0;
        foreach ($this->json['dumps'] ?? [] as $d) {
            Dump::updateOrCreate(
                ['name_dump' => $d['code']],
                ['delivered_volume' => 0, 'trips_count' => 0]
            );
            $n++;
        }
        return $n;
    }

    private function importZones(): int
    {
        $n = 0;
        foreach ($this->json['zones'] ?? [] as $z) {
            $dump = Dump::where('name_dump', $z['dump'] ?? '')->first();
            if (!$dump) {
                continue;
            }
            [$fillMin, $fillMax] = $z['fill_fraction'] ?? [0.25, 0.45];
            $capacity = (float) ($z['capacity_m3'] ?? 22800);
            // Начальный объём: интервал (демо живёт со случайным остатком;
            // внедрение — детерминированный min интервала). Приведение к
            // вертушке — естественная единица накопления зоны (см. DemoScenario).
            $frac = config('app.demo_mode')
                ? $fillMin + mt_rand(0, 10000) / 10000 * max(0, $fillMax - $fillMin)
                : $fillMin;
            $vertushka = \App\Support\VolumeConverter::vertushkaM3();
            $volume = (int) round($frac * $capacity / $vertushka) * (int) $vertushka;

            $zone = Zone::updateOrCreate(
                ['name_zone' => $z['code']],
                [
                    'dump_id'       => $dump->id,
                    'volume'        => $volume,
                    'capacity'      => $capacity,
                    'delivery'      => (bool) ($z['delivery'] ?? true),
                    'ship'          => false,
                ]
            );
            // Породы зоны (pivot rock_zone) — sync по кодам.
            $rockIds = Rock::whereIn('name_rock', $z['rocks'] ?? [])->pluck('id');
            $zone->rocks()->sync($rockIds->all());

            if (!empty($z['target_quality'])) {
                $zone->update(['target_quality' => $z['target_quality']]);
            }
            $n++;
        }
        return $n;
    }

    private function importDistances(): int
    {
        $n = 0;
        foreach ($this->json['distances'] ?? [] as $d) {
            $miner = Miner::where('name_miner', $d['miner'] ?? '')->first();
            $dump  = Dump::where('name_dump', $d['dump'] ?? '')->first();
            if (!$miner || !$dump) {
                continue;
            }
            MinerDumpDistance::updateOrCreate(
                ['miner_id' => $miner->id, 'dump_id' => $dump->id],
                ['distance_km' => (float) $d['km']]
            );
            $n++;
        }
        return $n;
    }

    private function importMinerQuality(): int
    {
        $n = 0;
        foreach ($this->json['miner_quality'] ?? [] as $q) {
            $miner = Miner::where('name_miner', $q['miner'] ?? '')->first();
            $rock  = Rock::where('name_rock', $q['rock'] ?? '')->first();
            if (!$miner || !$rock) {
                continue;
            }
            MinerRockQuality::updateOrCreate(
                ['miner_id' => $miner->id, 'rock_id' => $rock->id],
                ['quality_params' => $q['quality_params'] ?? []]
            );
            $n++;
        }
        return $n;
    }
}
