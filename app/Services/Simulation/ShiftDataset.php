<?php

namespace App\Services\Simulation;

use Illuminate\Support\Facades\Storage;

/**
 * ShiftDataset — датасет исторической/синтетической смены (формат v1).
 *
 * Файл: database/seeders/data/shifts/<name>.json (или absolute path).
 *
 * Структура v1:
 * {
 *   "version": 1,
 *   "origin": "synthetic",            // synthetic | historical — пометка источника
 *   "shift": {"date": "2026-10-15", "type": "day"},   // day|night
 *   "metrics": {                      // фактические параметры смены (из «Modular»)
 *     "avg_speed_kmh": 24.5,
 *     "avg_load_time_min": 5.2,
 *     "avg_unload_time_min": 3.1
 *   },
 *   "events": [                       // события простоя: entity truck|miner
 *     {"time": "08:15", "entity": "truck", "entity_ref": "А003АС",
 *      "type": "org_downtime", "duration_min": 20}
 *   ],
 *   "actual_results": {                // «ЧЁРНЫЙ ЯЩИК» — факт, вскрытый ПОСЛЕ прогона
 *     "trips_count": 138,
 *     "total_volume_m3": 6900,
 *     "volume_by_rock_m3": {"руда": 2530, "вскрыша": 1990, ...},
 *     "avg_distance_km": 3.6,
 *     "empty_pct": 48.9,
 *     "truck_kio_pct": 84.3,
 *     "miner_kio_pct": 47.7,
 *     "wait_loading_min": 410,         // орг. простой: ожидание погрузки
 *     "wait_unloading_min": 280        // орг. простой: ожидание разгрузки
 *   }
 * }
 *
 * entity_ref — стабильная ссылка (номер самосвала / имя забоя), НЕ id из БД:
 * датасеты живут дольше строк БД. CompareSimulation резолвит refs в id.
 *
 * Валидация: строгая на уровне структуры (ключи, типы, диапазоны), НЕ на
 * уровне правдоподобия чисел — факты не должны подгоняться под систему.
 */
class ShiftDataset
{
    public const ORIGIN_SYNTHETIC  = 'synthetic';
    public const ORIGIN_HISTORICAL = 'historical';

    private array $json;

    private function __construct(array $json)
    {
        $this->json = $json;
    }

    /**
     * Загрузить и провалидировать датасет.
     *
     * @param string $path  путь к JSON (absolute/relative) или имя из database/seeders/data/shifts/
     * @throws \InvalidArgumentException структурная ошибка файла
     */
    public static function load(string $path): self
    {
        // Relative-имя резолвится к database/seeders/data/shifts/ — только
        // в Laravel-контексте (в чистом PHPUnit database_path() недоступен).
        $full = is_file($path)
            ? $path
            : (function_exists('app') && app()->bound('path.database')
                ? database_path("seeders/data/shifts/{$path}" . (!str_ends_with($path, '.json') ? '.json' : ''))
                : null);

        if (!$full || !is_file($full)) {
            throw new \InvalidArgumentException("Файл датасета не найден: {$path}");
        }

        $raw = file_get_contents($full);
        $json = json_decode((string) $raw, true);
        if (json_last_error() !== JSON_ERROR_NONE) {
            throw new \InvalidArgumentException("Ошибка JSON в {$path}: " . json_last_error_msg());
        }

        $errors = (new self($json))->validate();
        if ($errors) {
            throw new \InvalidArgumentException(
                "Датасет {$path} не прошёл валидацию:\n  - " . implode("\n  - ", $errors)
            );
        }

        return new self($json);
    }

    /** Все файлы датасетов в database/seeders/data/shifts (для списка в UI). */
    public static function list(): array
    {
        $dir = database_path('seeders/data/shifts');
        if (!is_dir($dir)) {
            return [];
        }
        $out = [];
        foreach (glob($dir . '/*.json') ?: [] as $f) {
            try {
                $ds = self::load($f);
                $out[basename($f, '.json')] = [
                    'origin' => $ds->origin(),
                    'date'  => $ds->shiftDate(),
                    'label' => $ds->origin() === self::ORIGIN_SYNTHETIC
                        ? basename($f, '.json') . ' (синтетический)'
                        : basename($f, '.json') . ' (историческая)',
                ];
            } catch (\InvalidArgumentException $e) {
                // битый файл не должен ломать весь список — просто пропускаем
            }
        }
        ksort($out);
        return $out;
    }

    // ----- геттеры -----

    public function version(): int
    {
        return (int) ($this->json['version'] ?? 0);
    }

    public function origin(): string
    {
        return (string) ($this->json['origin'] ?? '');
    }

    public function isSynthetic(): bool
    {
        return $this->origin() === self::ORIGIN_SYNTHETIC;
    }

    public function shiftType(): string
    {
        return (string) ($this->json['shift']['type'] ?? 'day');
    }

    public function shiftDate(): string
    {
        return (string) ($this->json['shift']['date'] ?? date('Y-m-d'));
    }

    public function metrics(): array
    {
        return $this->json['metrics'] ?? [];
    }

    public function events(): array
    {
        return $this->json['events'] ?? [];
    }

    /** «Чёрный ящик» — фактические результаты смены. */
    public function actualResults(): array
    {
        return $this->json['actual_results'] ?? [];
    }

    public function raw(): array
    {
        return $this->json;
    }

    // ----- валидация -----

    private function validate(): array
    {
        $errors = [];
        $j = $this->json;

        if (($j['version'] ?? null) !== 1) {
            $errors[] = "version: ожидается 1, получено " . var_export($j['version'] ?? null, true);
        }

        $origin = $j['origin'] ?? null;
        if (!in_array($origin, [self::ORIGIN_SYNTHETIC, self::ORIGIN_HISTORICAL], true)) {
            $errors[] = "origin: ожидается synthetic|historical, получено " . var_export($origin, true);
        }

        $shift = $j['shift'] ?? null;
        if (!is_array($shift) || empty($shift['date']) || empty($shift['type'])) {
            $errors[] = 'shift: обязательны date (Y-m-d) и type (day|night)';
        } elseif (!in_array($shift['type'], ['day', 'night'], true)) {
            $errors[] = "shift.type: ожидается day|night, получено '{$shift['type']}'";
        } elseif (!preg_match('/^\d{4}-\d{2}-\d{2}$/', (string) $shift['date'])) {
            $errors[] = "shift.date: ожидается Y-m-d, получено '{$shift['date']}'";
        }

        $m = $j['metrics'] ?? null;
        if (!is_array($m)) {
            $errors[] = 'metrics: отсутствует или не объект';
        } else {
            foreach (['avg_speed_kmh', 'avg_load_time_min', 'avg_unload_time_min'] as $k) {
                if (!isset($m[$k]) || !is_numeric($m[$k]) || (float) $m[$k] <= 0) {
                    $errors[] = "metrics.{$k}: обязательное число > 0";
                }
            }
        }

        $events = $j['events'] ?? null;
        if ($events !== null) {
            if (!is_array($events)) {
                $errors[] = 'events: ожидается массив';
            } else {
                foreach ($events as $i => $ev) {
                    foreach (self::eventErrors($i, $ev) as $e) {
                        $errors[] = $e;
                    }
                }
            }
        }

        $ar = $j['actual_results'] ?? null;
        if (!is_array($ar) || empty($ar)) {
            $errors[] = 'actual_results: обязательный «чёрный ящик» с фактом смены';
        } else {
            foreach (['trips_count', 'total_volume_m3'] as $k) {
                if (!isset($ar[$k]) || !is_numeric($ar[$k]) || (int) $ar[$k] < 0) {
                    $errors[] = "actual_results.{$k}: обязательное число ≥ 0";
                }
            }
            $vbr = $ar['volume_by_rock_m3'] ?? null;
            if (!is_array($vbr) || empty($vbr)) {
                $errors[] = 'actual_results.volume_by_rock_m3: обязательные объёмы по породам';
            } else {
                foreach ($vbr as $rock => $vol) {
                    if (!is_numeric($vol) || (float) $vol < 0) {
                        $errors[] = "actual_results.volume_by_rock_m3.{$rock}: число ≥ 0";
                    }
                }
            }
            foreach (['wait_loading_min', 'wait_unloading_min'] as $k) {
                if (!isset($ar[$k]) || !is_numeric($ar[$k]) || (int) $ar[$k] < 0) {
                    $errors[] = "actual_results.{$k}: орг. простой, обязательное число ≥ 0";
                }
            }
        }

        return $errors;
    }

    /** @return string[] ошибки одного события */
    private static function eventErrors(int $i, $ev): array
    {
        $errors = [];
        if (!is_array($ev)) {
            return ["events[{$i}]: ожидается объект"];
        }
        // HH:MM — с проверкой диапазона (25:99 не пройдёт).
        $t = (string) ($ev['time'] ?? '');
        $ok = preg_match('/^(\d{2}):(\d{2})$/', $t, $m)
            && (int) $m[1] < 24 && (int) $m[2] < 60;
        if (!isset($ev['time']) || !$ok) {
            $errors[] = "events[{$i}].time: ожидается HH:MM (00–23:00–59)";
        }
        if (!in_array($ev['entity'] ?? null, ['truck', 'miner'], true)) {
            $errors[] = "events[{$i}].entity: ожидается truck|miner";
        }
        if (empty($ev['entity_ref'])) {
            $errors[] = "events[{$i}].entity_ref: обязательна стабильная ссылка (номер/имя)";
        }
        if (!isset($ev['duration_min']) || !is_numeric($ev['duration_min']) || (int) $ev['duration_min'] <= 0) {
            $errors[] = "events[{$i}].duration_min: число > 0";
        }

        return $errors;
    }
}
