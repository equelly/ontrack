<?php
/**
 * TemplateParser — разбор ЗАПОЛНЕННОГО шаблона «историческая смена» (xlsx)
 * в конфиг ReplayEngine + JSON для CompareSimulation.
 *
 * Листы шаблона (download/shablon_smeny_v2.xlsx):
 *   Смена               — шапка + параметры + фактические KPI
 *   События              — поломки/простои/ТО
 *   Самосвалы            — парк
 *   Экскаваторы (забои)  — забои + порода + время погрузки
 *   Отвалы и зоны        — ёмкости + качество
 *   Расстояния           — пары забой↔отвал
 *
 * Standalone: xlsx читается как zip (simplexlsx-подобный парсер не тянем —
 * используем собственный мини-ридер sheet1..N + sharedStrings).
 * Полный разбор через openpyxl не нужен: значения простые.
 *
 * Выход:
 *   ['engine_cfg' => массив для ReplayEngine]
 *   ['compare_json' => массив SimulationConfig-совместимого JSON]
 *
 * Идентификаторы: забои/самосвалы — по №, отвалы/зоны — по именам.
 * В БД-клее (на машине пользователя) имена маппятся на id справочников.
 */

namespace App\Sim;

require_once __DIR__ . '/xlsx_minireader.php';

final class TemplateParser
{
    private array $sheets = []; // имя => [строки: [[B,C,D,...]]]

    public function __construct(string $xlsxPath)
    {
        $this->sheets = xlsx_read_all($xlsxPath);
    }

    public function parse(): array
    {
        $shift = $this->parseShift();
        $trucks = $this->parseTrucks();
        $miners = $this->parseMiners();
        $zones = $this->parseZones();
        $distances = $this->parseDistances();
        $events = $this->parseEvents($shift);
        $actual = $this->parseActualResults();

        // --- машиночитаемая нумерация ---
        // Забои: № из листа «Экскаваторы (забои)». Зоны: «Отвал / Зона».
        // Конфиг движка использует целочисленные id: miner = №, zone = счётчик.

        // зоны по ключу "отвал|зона" → id
        $zoneId = [];
        $zonesCfg = [];
        $zid = 0;
        foreach ($zones as $z) {
            $zid++;
            $zoneId[$z['dump'] . '|' . $z['zone']] = $zid;
            $zonesCfg[] = [
                'id' => $zid,
                'dump_id' => $z['dump'],          // dump_id = ИМЯ отвала (клеится в БД)
                'name' => $z['zone'],
                'volume' => $z['volume'],
                'capacity' => $z['capacity'],
                'delivery' => $z['delivery'],
                'accept_rocks' => $z['accept_rocks'],
                'target_quality' => $z['target_quality'],
                'current_accumulated' => $z['current_accumulated'],
            ];
        }

        // активные маршруты: все пары (забой × отвал) из «Расстояния»
        $ordersCfg = [];
        $oid = 0;
        foreach ($distances as $d) {
            $oid++;
            $ordersCfg[] = [
                'id' => $oid,
                'miner_id' => $d['miner_no'],
                'dump_id' => $d['dump'],
                'base_weight' => 100,
            ];
            // distances: miner_no → dump → km
        }
        $distancesMap = [];
        foreach ($distances as $d) {
            $distancesMap[$d['miner_no']][$d['dump']] = $d['km'];
        }

        $minersCfg = [];
        foreach ($miners as $m) {
            $minersCfg[] = [
                'id' => $m['no'],
                'name' => $m['name'],
                'rock_name' => $m['rock'],
                'load_volume_m3' => $m['load_volume'] ?? 50,
                'loading_time_min' => $m['loading_time'],
                'recommended_trucks' => $m['recommended'],
                'quality_params' => $m['quality_params'],
            ];
        }

        $trucksCfg = [];
        foreach ($trucks as $t) {
            if (!$t['in_shift']) {
                continue; // вне смены — не участвует
            }
            $trucksCfg[] = ['id' => $t['no'], 'number' => $t['name']];
        }

        $engineCfg = [
            'shift_start_min' => 0,
            'shift_minutes' => $shift['minutes'],
            'time_step_min' => 5,
            'avg_speed' => $shift['avg_speed'],
            'avg_load_time' => $shift['avg_load_time'],
            'avg_unload_time' => $shift['avg_unload_time'],
            'trucks' => $trucksCfg,
            'miners' => $minersCfg,
            'zones' => $zonesCfg,
            'orders' => $ordersCfg,
            'distances' => $distancesMap,
            'events' => $events,
        ];

        $compareJson = [
            'shift' => ['date' => $shift['date'], 'type' => $shift['type']],
            'metrics_from_modular' => [
                'avg_speed_kmh' => $shift['avg_speed'],
                'avg_load_time_min' => $shift['avg_load_time'],
                'avg_unload_time_min' => $shift['avg_unload_time'],
            ],
            'events' => array_map(fn($e) => [
                'time' => $e['time_hhmm'],
                'entity' => $e['entity'],
                'entity_id' => $e['entity_id'],
                'type' => $e['type'],
                'duration_min' => $e['duration_min'],
            ], $events),
            'actual_results' => $actual,
        ];

        return ['engine_cfg' => $engineCfg, 'compare_json' => $compareJson];
    }

    // ------------------------------------------------------------------
    // Лист «Смена» — секции «Шапка/Параметры/Итоги»
    // ------------------------------------------------------------------

    private function parseShift(): array
    {
        $rows = $this->sheets['Смена'] ?? [];
        $get = function (string $param) use ($rows) {
            foreach ($rows as $r) {
                if (\trim((string) ($r[0] ?? '')) === $param) {
                    return \trim((string) ($r[1] ?? ''));
                }
            }
            return '';
        };
        $num = function (string $param, float $default) use ($get) {
            $v = $get($param);
            return \is_numeric($v) ? (float) $v : $default;
        };

        // Смена = просто промежуток времени: «Смена — с ЧЧ:ММ» и «Смена — по ЧЧ:ММ».
        // Оба поля обязательны (в бланке помечены «да»); для старых файлов,
        // где они не заполнены, остаётся консервативный 12-часовой дефолт 08:00→20:00.
        // «Тип смены» оператором НЕ выбирается: ночь вычисляем из интервала —
        // смена захватывает промежуток 00:00–08:00 («типичный ночной хвост»).
        $start = $get('Смена — с') ?: ($get('Начало смены') ?: '08:00');
        $end = $get('Смена — по') ?: ($get('Конец смены') ?: '20:00');
        $minutes = $this->hhmmToMin($end) - $this->hhmmToMin($start);
        if ($minutes <= 0) {
            $minutes += 24 * 60; // смена перешла через полночь («по» на следующие сутки)
        }
        $type = $this->shiftTypeFromInterval($start, $minutes);

        return [
            'date' => $get('Дата') ?: \date('Y-m-d'),
            'type' => $type,
            'start' => $start,
            'minutes' => $minutes,
            'avg_speed' => $num('Средняя скорость движения', 25.0),
            'avg_load_time' => $num('Среднее время погрузки', 5.0),
            'avg_unload_time' => $num('Среднее время разгрузки', 3.0),
        ];
    }

    private function parseActualResults(): array
    {
        $rows = $this->sheets['Смена'] ?? [];
        $map = [
            'Среднее расстояние перевозки' => 'avg_distance',
            'Холостой пробег — всего' => 'total_empty_km',
            'Холостой пробег ' => 'empty_pct', // вторая строка «Холостой пробег» (%)
            'КИО самосвалов' => 'truck_kio',
            'КИО экскаваторов' => 'miner_kio',
            'Простои самосвалов — всего' => 'truck_pause_min',
            'Средний простой самосвала' => 'avg_truck_pause',
            'Простои экскаваторов — всего' => 'miner_idle_min',
            'Средний простой экскаватора' => 'avg_miner_idle',
            'Количество рейсов' => 'trips_count',
            'Объём горной массы' => 'total_volume',
            'Макс. голод зоны (мин)' => 'max_zone_starvation_min',
        ];
        $seen = [];
        $actual = [];
        foreach ($rows as $r) {
            $param = \trim((string) ($r[0] ?? ''));
            if ($param === '') {
                continue;
            }
            // «Холостой пробег»: строка 1 — «— всего» (км), строка 2 — «%»
            if ($param === 'Холостой пробег — всего') {
                $seen['empty'] = ($seen['empty'] ?? 0) + 1;
                $key = 'total_empty_km';
            } elseif ($param === 'Холостой пробег') {
                $seen['empty'] = ($seen['empty'] ?? 0) + 1;
                $key = ($seen['empty'] >= 2) ? 'empty_pct' : 'total_empty_km';
            } elseif (isset($map[$param])) {
                $key = $map[$param];
            } else {
                continue;
            }
            $val = \trim((string) ($r[1] ?? ''));
            if (\is_numeric($val)) {
                $actual[$key] = (float) $val;
            }
        }
        return $actual;
    }

    // ------------------------------------------------------------------
    // Справочники
    // ------------------------------------------------------------------

    private function parseTrucks(): array
    {
        $out = [];
        foreach ($this->sheetRows('Самосвалы') as $r) {
            $no = $this->toInt($r[0] ?? null);
            if ($no === null) {
                continue;
            }
            $inShiftRaw = \trim((string) ($r[5] ?? 'да'));
            $out[] = [
                'no' => $no,
                'name' => \trim((string) ($r[1] ?? '')) ?: ('№' . $no),
                'model' => \trim((string) ($r[2] ?? '')),
                'capacity_t' => $this->tofloat($r[3] ?? null),
                'volume_m3' => $this->tofloat($r[4] ?? null),
                'in_shift' => $inShiftRaw !== 'нет',
            ];
        }
        return $out;
    }

    private function parseMiners(): array
    {
        $out = [];
        foreach ($this->sheetRows('Экскаваторы (забои)') as $r) {
            $no = $this->toInt($r[0] ?? null);
            if ($no === null) {
                continue;
            }
            $activeRaw = \trim((string) ($r[5] ?? 'да'));
            if ($activeRaw === 'нет') {
                continue; // забой неактивен — маршрутов не даёт
            }
            $out[] = [
                'no' => $no,
                'name' => \trim((string) ($r[1] ?? '')) ?: ('Забой-' . $no),
                'excavator' => \trim((string) ($r[2] ?? '')),
                'rock' => \trim((string) ($r[3] ?? '')) ?: 'руда',
                'loading_time' => $this->tofloat($r[4] ?? null) ?: 5.0,
                'recommended' => 2,
                'quality_params' => null, // заполняется при наличии данных
            ];
        }
        return $out;
    }

    private function parseZones(): array
    {
        $out = [];
        foreach ($this->sheetRows('Отвалы и зоны') as $r) {
            $dump = \trim((string) ($r[0] ?? ''));
            $zone = \trim((string) ($r[1] ?? ''));
            if ($dump === '' || $zone === '') {
                continue;
            }
            $deliveryRaw = \trim((string) ($r[4] ?? 'да'));
            $acceptRaw = \trim((string) ($r[5] ?? ''));
            $accept = \array_values(\array_filter(\array_map('trim', \explode(',', $acceptRaw))));

            $feTarget = $this->tofloat($r[6] ?? null);
            $feTol = $this->tofloat($r[7] ?? null);
            $sMax = $this->tofloat($r[8] ?? null);

            $target = null;
            if ($feTarget !== null) {
                $target = ['fe' => [
                    'min' => $feTarget - ($feTol ?? 0.5),
                    'target' => $feTarget,
                    'max' => $feTarget + ($feTol ?? 0.5),
                ]];
                if ($sMax !== null) {
                    $target['s'] = ['max' => $sMax];
                }
            }

            $out[] = [
                'dump' => $dump,
                'zone' => $zone,
                'capacity' => $this->tofloat($r[2] ?? null) ?: 50000,
                'volume' => $this->tofloat($r[3] ?? null) ?: 0,
                'delivery' => $deliveryRaw !== 'нет',
                'accept_rocks' => $accept,
                'target_quality' => $target,
                'current_accumulated' => null,
            ];
        }
        return $out;
    }

    private function parseDistances(): array
    {
        $out = [];
        foreach ($this->sheetRows('Расстояния') as $r) {
            $minerNo = $this->toInt($r[0] ?? null);
            $dump = \trim((string) ($r[1] ?? ''));
            $km = $this->tofloat($r[2] ?? null);
            if ($minerNo === null || $dump === '' || $km === null || $km <= 0) {
                continue;
            }
            $out[] = ['miner_no' => $minerNo, 'dump' => $dump, 'km' => $km];
        }
        return $out;
    }

    private function parseEvents(array $shift): array
    {
        $out = [];
        foreach ($this->sheetRows('События') as $r) {
            $time = \trim((string) ($r[0] ?? ''));
            if (!\preg_match('/^\d{1,2}:\d{2}$/', $time)) {
                continue;
            }
            $entity = \trim((string) ($r[1] ?? '')) ?: 'самосвал';
            if (!\in_array($entity, ['самосвал', 'экскаватор'], true)) {
                continue; // «зона»/«прочее» — журнал, не движок
            }
            $entityId = $this->toInt($r[2] ?? null);
            $type = \trim((string) ($r[3] ?? '')) ?: 'простой';
            $duration = $this->toInt($r[4] ?? null) ?: 0;
            if ($entityId === null || $duration <= 0) {
                continue;
            }

            // минуты от начала смены: смена — просто интервал «с ... по ...»;
            // время после полуночи (t < start) — это смена, перешедшая полночь
            $t = $this->hhmmToMin($time);
            $start = $this->hhmmToMin($shift['start']);
            $timeMin = $t - $start;
            if ($timeMin < 0) {
                $timeMin += 24 * 60; // событие «после полуночи» ночной смены
            }

            $out[] = [
                'time_min' => $timeMin,
                'time_hhmm' => $time,
                'entity' => $entity === 'экскаватор' ? 'miner' : 'truck',
                'entity_id' => $entityId,
                'type' => $type,
                'duration_min' => $duration,
            ];
        }
        \usort($out, fn($a, $b) => $a['time_min'] <=> $b['time_min']);
        return $out;
    }

    // ------------------------------------------------------------------
    // Утилиты
    // ------------------------------------------------------------------

    /** Строки данных листа (без заголовка, колонки от B) */
    private function sheetRows(string $name): array
    {
        return $this->sheets[$name] ?? [];
    }

    private function hhmmToMin(string $hhmm): int
    {
        [$h, $m] = \array_pad(\explode(':', $hhmm), 2, 0);
        return ((int) $h) * 60 + (int) $m;
    }

    /**
     * Тип смены (день/ночь) из интервала — оператор его не выбирает.
     * Ночь = смена захватывает «ночной хвост» 00:00–08:00: либо начинается
     * после 19:00 (уходит за полночь), либо заканчивается к утру.
     * Полуночные пересечения уже учтены в $minutes (+24ч).
     */
    private function shiftTypeFromInterval(string $start, int $minutes): string
    {
        $s = $this->hhmmToMin($start);
        $e = $s + $minutes; // может быть > 24ч — сутки не важны, важен хвост
        $tail = $e % (24 * 60);
        $coversNightTail = ($tail > 0 && $tail < 8 * 60)   // конец в 00:00–08:00
            || ($s >= 19 * 60);                             // старт вечером 19:00+
        return $coversNightTail ? 'ночь' : 'день';
    }

    private function toInt($v): ?int
    {
        return \is_numeric($v) ? (int) $v : null;
    }

    private function tofloat($v): ?float
    {
        return \is_numeric($v) ? (float) $v : null;
    }
}
