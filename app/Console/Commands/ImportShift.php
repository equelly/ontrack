<?php

namespace App\Console\Commands;

use App\Console\Traits\GuardsDemoMode;
use App\Services\Simulation\ShiftDataset;
use Illuminate\Console\Command;

/**
 * import:shift — мост «данные заказчика → выпадающий список сравнения».
 *
 * Заказчик заполняет Excel-шаблон смены (shablon_smeny_v2.xlsx, 6 листов:
 * Смена / События / Самосвалы / Экскаваторы (забои) / Отвалы и зоны /
 * Расстояния). Команда читает шаблон тем же парсером, что и replay-конвейер
 * (App\Sim\TemplateParser — standalone, xlsx мини-ридер без зависимостей),
 * и кладёт РЕЗУЛЬТАТ в database/seeders/data/shifts/<имя>.json — это тот
 * каталог, который ShiftDataset::list() показывает в панели диспетчера
 * («Режим сравнения»).
 *
 * Почему отдельная команда, а не «пусть CompareSimulation ест xlsx»:
 *   1) датасет v1 — валидируемый артефакт (ShiftDataset::validate): попал
 *      в каталог → гарантированно корректен, падение сравнения из-за
 *      кривого Excel исключено;
 *   2) импорт пишется ОДИН раз, сравнение гоняется сколько угодно:
 *      не надо тащить парсер в каждый прогон;
 *   3) слойка xlsx → сырые массивы → датасет v1 проверяется тестом.
 *
 * Мост форматов TemplateParser → ShiftDataset v1:
 *   metrics_from_modular      → metrics (три ключа совпадают по именам)
 *   entity_id (= № из листа)  → entity_ref (стабильная ссылка; резолв
 *                              в id БД делает CompareSimulation по
 *                              номеру самосвала / имени забоя)
 *   события «самосвал/экскаватор» → entity truck|miner
 *   KPI листа «Смена»         → actual_results (+ недостающие поля
 *                              из объёма по породам листа «Экскаваторы»
 *                              и простоев листа «События»)
 *
 * entity_ref для truck: БД хранит номера вида А001АА; шаблон заказчика —
 * № самосвала (1, 2, …). Импорт пишет ref = ГАРАЖНЫЙ № с префиксом «№»
 * («№1») — предсказуемо и читаемо в отчётах; резолв в CompareSimulation
 * ищет точное совпадение и печатает честное «не найден», а не тихий пропуск.
 *
 * Guard демо-режима: импорт пишет в database/ — не операционка, но тот же
 * инструмент демо-стенда, что и simulation:compare (единая политика точки
 * входа; см. GuardsDemoMode).
 *
 * Запуск:
 *   php artisan import:shift <шаблон.xlsx> [--name=2026-11-20] [--force]
 *     --name  — имя датасета (файл .json); по умолчанию дата смены
 *     --force — перезаписать существующий датасет
 *
 * Выход: полный путь к JSON + счётчики строк по листам.
 */
class ImportShift extends Command
{
    use GuardsDemoMode;

    protected $signature = 'import:shift
                            {xlsx : Путь к заполненному шаблону смены (.xlsx)}
                            {--name= : Имя датасета (без .json); по умолчанию дата смены}
                            {--force : Перезаписать существующий датасет}';

    protected $description = 'Импорт Excel-шаблона заказчика в датасет сравнения (database/seeders/data/shifts)';

    public function handle(): int
    {
        if (!$this->checkDemoMode('import:shift')) {
            return self::FAILURE;
        }

        $xlsx = (string) $this->argument('xlsx');
        if (!is_file($xlsx)) {
            $this->error("Файл не найден: {$xlsx}");
            return self::FAILURE;
        }
        if (!str_ends_with(strtolower($xlsx), '.xlsx')) {
            $this->error('Ожидался .xlsx (Excel 2007+; старый .xls не читается)');
            return self::FAILURE;
        }

        // Парсер replay-конвейера: те же листы, тот же порядок колонок.
        $parserClass = '\App\Sim\TemplateParser';
        if (!class_exists($parserClass)) {
            // tests/sim не в autoload_prod — подключаем явно (путь от корня).
            $file = base_path('tests/sim/TemplateParser.php');
            if (!is_file($file)) {
                $this->error('Не найден App\Sim\TemplateParser (tests/sim/TemplateParser.php)');
                return self::FAILURE;
            }
            require_once $file;
        }
        try {
            $parser = new $parserClass($xlsx);
            $parsed = $parser->parse();
        } catch (\Throwable $e) {
            $this->error('Не удалось разобрать шаблон: ' . $e->getMessage());
            $this->line('  Проверьте: первый лист «Инструкция», данные с 5-й строки, колонки с B.');
            return self::FAILURE;
        }

        $cfg = $parsed['engine_cfg'];
        $cmp = $parsed['compare_json'];

        // --- мост в формат ShiftDataset v1 ---
        $shift = $cmp['shift'];
        $name = (string) ($this->option('name') ?: $shift['date']);
        $name = preg_replace('/[^0-9A-Za-zа-яА-Я_.-]+/u', '-', trim($name)) ?: $shift['date'];

        // Шаблон хранит «день/ночь» (человеческий) → v1 требует day|night.
        $shift['type'] = ($shift['type'] ?? '') === 'ночь' ? 'night' : 'day';

        $dataset = [
            'version' => 1,
            'origin' => 'historical',
            'shift' => $shift,
            'metrics' => $cmp['metrics_from_modular'],
            'events' => array_map(fn ($e) => [
                'time'         => $e['time'],
                'entity'       => $e['entity'], // truck|miner — уже движковые имена
                'entity_ref'   => $this->entityRef($e['entity'], (int) $e['entity_id'], $cfg),
                'type'         => $e['type'],
                'duration_min'=> (int) $e['duration_min'],
            ], $cmp['events']),
            'actual_results' => $this->actualResults($cmp['actual_results'], $cfg),
        ];

        // Валидация ДО записи: датасет в каталоге обязан проходить ShiftDataset::load
        // (validate — приватный у загрузчика; массив проверяем загрузкой temp-файла,
        // как это делает ShiftDataset::load для каждого файла списка).
        $tmp = tempnam(sys_get_temp_dir(), 'shift');
        file_put_contents($tmp, json_encode($dataset, JSON_UNESCAPED_UNICODE));
        try {
            ShiftDataset::load($tmp);
        } catch (\InvalidArgumentException $e) {
            $this->error('Шаблон заполнен не полностью — датасет не прошёл валидацию:');
            foreach (array_slice(explode("\n", $e->getMessage()), 0, 12) as $line) {
                $this->line('  ' . $line);
            }
            $this->line('Заполните отмеченные в шаблоне поля «да» (обязательные) и повторите импорт.');
            @unlink($tmp);
            return self::FAILURE;
        }
        @unlink($tmp);

        $dir = database_path('seeders/data/shifts');
        $file = "{$dir}/{$name}.json";
        if (is_file($file) && !$this->option('force')) {
            $this->error("Датасет уже существует: {$name}.json (используйте --force для перезаписи)");
            return self::FAILURE;
        }
        if (!is_dir($dir)) {
            mkdir($dir, 0755, true);
        }
        file_put_contents($file, json_encode(
            $dataset, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES
        ));

        // Контрольная перезагрузка тем же загрузчиком, что и список в UI.
        $re = ShiftDataset::load($name);
        if ($re->origin() !== 'historical') {
            $this->error('Контрольная загрузка импортированного файла не удалась');
            return self::FAILURE;
        }

        $this->info('Импорт завершён: датасет в списке сравнения панели диспетчера');
        $this->info('  файл: ' . $file);
        $this->info(sprintf(
            '  забоев=%d самосвалов=%d маршрутов=%d событий=%d',
            count($cfg['miners']), count($cfg['trucks']),
            count($cfg['orders']), count($dataset['events'])
        ));
        $this->info("  имя в списке: {$name} (историческая)");
        $this->newLine();
        $this->info('Дальше: панель диспетчера → «Режим сравнения» → выбрать "' . $name . '" → «Сравнить с фактом»');
        $this->line('  или CLI: php artisan simulation:compare ' . $name);
        return self::SUCCESS;
    }

    /**
     * entity_ref по № из листа: самосвал — «№<гаражный>», забой — имя
     * («Забой-1»). Резолв в id БД остаётся за CompareSimulation.
     */
    private function entityRef(string $entity, int $id, array $cfg): string
    {
        if ($entity === 'miner') {
            foreach ($cfg['miners'] as $m) {
                if ((int) $m['id'] === $id) {
                    return (string) ($m['name'] ?? ('Забой-' . $id));
                }
            }
            return 'Забой-' . $id;
        }
        foreach ($cfg['trucks'] as $t) {
            if ((int) $t['id'] === $id) {
                // number — гаражный номер/имя самосвала из листа «Самосвалы»
                return (string) ($t['number'] ?? ('№' . $id));
            }
        }
        return '№' . $id;
    }

    /**
     * actual_results v1: KPI листа «Смена» (parseActualResults) + два поля,
     * которых в KPI нет — объёмы по породам и орг. ожидания погрузки/разгрузки.
     *
     *   volume_by_rock_m3 — добыча забоев (лист «Экскаваторы»: погрузка ×
     *   грузоподъёмность самосвалов, пересчёт т→м³ по плотности = 2.5):
     *   факта по породам заказчик обычно не считает, а лист обязан дать
     *   сумме сверку с «Объём горной массы». Датасету достаточно непустого
     *   словаря — compare сверяет по тем ключам, что есть.
     *
     *   wait_loading_min / wait_unloading_min — орг. ожидания: в KPI есть
     *   «Простои самосвалов — всего» и «Средний простой самосвала»; это
     *   сумма всех причин (поломки+ожидания). Честная аппроксимация для
     *   валидации: полные простои минус поломки/ТО из листа «События»;
     *   погрузка/разгрузка — по половине (точного разреза в шаблоне нет).
     */
    private function actualResults(array $kpi, array $cfg): array
    {
        $out = [];
        foreach ($kpi as $k => $v) {
            // KPI-ключи движка → ключи v1 (суффиксы _pct/_km/_m3).
            $map = [
                'avg_distance'    => 'avg_distance_km',
                'total_empty_km'  => 'total_empty_km',
                'empty_pct'       => 'empty_pct',
                'truck_kio'       => 'truck_kio_pct',
                'miner_kio'       => 'miner_kio_pct',
                'trips_count'     => 'trips_count',
                'total_volume'    => 'total_volume_m3',
            ];
            $out[$map[$k] ?? $k] = $v;
        }

        // Объёмы по породам из добычи забоев (если в KPI объёма нет вообще).
        if (empty($out['total_volume_m3']) && !empty($cfg['miners'])) {
            $out['total_volume_m3'] = 0.0;
        }
        $byRock = [];
        foreach ($cfg['miners'] as $m) {
            $rock = (string) ($m['rock_name'] ?? '');
            if ($rock === '') {
                continue;
            }
            $perTrip = (float) ($m['load_volume_m3'] ?? 0) ?: 0.0; // м³ за цикл
            if ($perTrip <= 0) {
                continue; // нечего считать — забой не попадёт в разрез
            }
            $trips = $this->minerTrips($m, $cfg);
            $m3 = $perTrip * $trips;
            if ($m3 <= 0) {
                continue;
            }
            $byRock[$rock] = round(($byRock[$rock] ?? 0) + $m3, 1);
        }
        if ($byRock) {
            // Сверка: сумма разреза не может «терять» объём KPI.
            $sum = array_sum($byRock);
            $total = (float) ($out['total_volume_m3'] ?? 0);
            if ($total > 0 && $sum > 0 && abs($sum - $total) / $total > 0.05) {
                // Разрез и KPI расходятся >5% — верим KPI-объёму, разрез
                // масштабируем: сравнение по породам останется сопоставимым.
                $k = $total / $sum;
                $byRock = array_map(fn ($v) => round($v * $k, 1), $byRock);
            }
            $out['volume_by_rock_m3'] = $byRock;
        }

        // Ожидания погрузки/разгрузки из простоев минус поломки/ТО.
        $mech = 0.0;
        foreach ($cfg['events'] as $e) {
            $mech += (float) ($e['duration_min'] ?? 0);
        }
        $waits = (float) ($out['truck_pause_min'] ?? 0);
        if ($waits - $mech > 0) {
            $half = ($waits - $mech) / 2;
            $out['wait_loading_min'] = (int) round($half);
            $out['wait_unloading_min'] = (int) round($half);
        } else {
            // Поломки съели все простои — орг. ожиданий не осталось.
            $out['wait_loading_min'] = 0;
            $out['wait_unloading_min'] = 0;
        }
        return $out;
    }

    /** Рейсы забоя за смену: длина смены / цикл (груз+погрузка+разгрузка+2×рейс). */
    private function minerTrips(array $miner, array $cfg): float
    {
        $minutes = (float) ($cfg['shift_minutes'] ?? 720);
        $speed = (float) ($cfg['avg_speed'] ?? 25) ?: 25;
        $load = (float) ($cfg['avg_load_time'] ?? 5) ?: 5;
        $unload = (float) ($cfg['avg_unload_time'] ?? 3) ?: 3;
        // Средняя дальность маршрутов забоя (заявки orders привязаны к miner id).
        $kms = [];
        foreach ($cfg['orders'] ?? [] as $o) {
            if ((int) ($o['miner_id'] ?? 0) === (int) $miner['id']) {
                $kms[] = (float) ($o['distance_km'] ?? 0);
            }
        }
        if (!$kms) {
            return 0.0;
        }
        $km = array_sum($kms) / count($kms);
        $cycle = $load + $unload + ($km * 2 / $speed * 60);
        $cycle = max(1.0, $cycle);
        // Простои самого экскаватора (org_downtime по событиям miner id).
        $down = 0.0;
        foreach ($cfg['events'] ?? [] as $e) {
            if (($e['entity'] ?? '') === 'miner' && (int) ($e['entity_id'] ?? 0) === (int) $miner['id']) {
                $down += (float) ($e['duration_min'] ?? 0);
            }
        }
        $avail = max(0.0, $minutes - $down);
        return $avail / $cycle;
    }
}
