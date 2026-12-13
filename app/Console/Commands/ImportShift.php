<?php

namespace App\Console\Commands;

use App\Console\Traits\GuardsDemoMode;
use App\Models\Miner;
use App\Models\Truck;
use App\Services\Simulation\ShiftDataset;
use Illuminate\Console\Command;

/**
 * import:shift — мост «данные заказчика → БД + датасет сравнения».
 *
 * Заказчик заполняет Excel-шаблон смены (6 листов: Смена / События /
 * Самосвалы / Экскаваторы (забои) / Отвалы и зоны / Расстояния). Команда:
 *
 *   1) СИДИРУЕТ СПРАВОЧНИКИ из шаблона в БД — породы, модели, парк,
 *      забои, отвалы, зоны, коридоры — через InfrastructureImporter:
 *      updateOrCreate по стабильным кодам, идемпотентно. Тот же контракт,
 *      что у демо-карьера: повторный импорт ничего не затирает, ручные
 *      правки мастера (ёмкости, статусы) не трогает. Тем самым снимается
 *      прежнее ошибочное требование «номера в Excel должны совпадать с
 *      БД»: Excel заказчика и есть источник правды на момент смены.
 *
 *   2) Пишет датасет v1 в database/seeders/data/shifts/<имя>.json —
 *      каталог, который ShiftDataset::list() показывает в выпадающем
 *      списке «Режим сравнения» панели диспетчера.
 *
 *   3) Резолвит события в id БД ПРЯМО при импорте (сущности только что
 *      засеяны — резолв не может «не найтись») и кладёт в датасет ОБА
 *      поля: entity_id (готовый id — CompareSimulation берёт его сразу)
 *      и entity_ref (стабильная ссылка — датасет переживает пересевы).
 *
 * Слой моста TemplateParser → инфраструктура (формат quarry.json v1):
 *   лист «Самосвалы» (№/имя/модель/т/м³/в смене) → trucks + truck_models
 *   лист «Экскаваторы (забои)» (№/имя/модель/порода/погрузка)
 *     → miners + rocks (capacity_per_trip = погрузка м³)
 *   лист «Отвалы и зоны» (отвал/зона/вместимость/объём/доставка/породы/
 *     Fe±допуск/S max) → dumps + zones (+ target_quality)
 *   лист «Расстояния» (№ забоя/отвал/км) → distances (коридоры)
 *
 * Guard демо-режима: импорт пишет в database/ и справочники БД — тот же
 * инструмент демо-стенда, что simulation:compare (единая политика входа;
 * см. GuardsDemoMode).
 *
 * Запуск:
 *   php artisan import:shift <шаблон.xlsx> [--name=2026-11-20] [--force]
 *     --name  — имя датасета (файл .json); по умолчанию дата смены
 *     --force — перезаписать существующий датасет (сидер идемпотентен:
 *               повторный импорт обновляет те же записи, дублей не даёт)
 *
 * Выход: счётчики засеянных справочников, путь к JSON, события с резолвом.
 */
class ImportShift extends Command
{
    use GuardsDemoMode;

    protected $signature = 'import:shift
                            {xlsx? : Путь к заполненному шаблону смены (.xlsx); без пути — свежий из storage/app/simulation/templates}
                            {--name= : Имя датасета (без .json); по умолчанию дата смены}
                            {--force : Перезаписать существующий датасет}';

    protected $description = 'Импорт Excel-шаблона заказчика: сидирование справочников карьера в БД + датасет сравнения (database/seeders/data/shifts)';

    public function handle(): int
    {
        if (!$this->checkDemoMode('import:shift')) {
            return self::FAILURE;
        }

        $xlsx = (string) ($this->argument('xlsx') ?: '');
        if ($xlsx === '') {
            // Без пути: свежий заполненный шаблон из storage/app/simulation/templates/
            // (последний по времени изменения .xlsx — туда заказчик/оператор
            // кладёт файлы; каталог переживает деплой, вне git: это данные).
            $xlsx = $this->latestTemplate();
            if ($xlsx === '') {
                $this->error('Не указан путь к шаблону, а storage/app/simulation/templates/ пуст.');
                $this->line('  Положите туда заполненный .xlsx (или укажите путь: php artisan import:shift <файл.xlsx>).');
                return self::FAILURE;
            }
            $this->info("Шаблон не указан — беру свежий: {$xlsx}");
        }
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

        // --- 1. Сидирование справочников карьера из шаблона ---
        $seeded = $this->seedInfrastructure($cfg);
        $this->info('Справочники карьера засеяны из шаблона (updateOrCreate — идемпотентно):');
        $this->info(sprintf(
            '  породы=%d модели=%d самосвалы=%d забои=%d отвалы=%d зоны=%d коридоры=%d',
            $seeded['rocks'], $seeded['truck_models'], $seeded['trucks'],
            $seeded['miners'], $seeded['dumps'], $seeded['zones'], $seeded['distances']
        ));

        // --- 2. Мост в формат ShiftDataset v1 ---
        $shift = $cmp['shift'];
        $name = (string) ($this->option('name') ?: $shift['date']);
        $name = preg_replace('/[^0-9A-Za-zа-яА-Я_.-]+/u', '-', trim($name)) ?: $shift['date'];

        // Тип смены вычислен парсером из интервала «с ... по ...» (перевод
        // «день/ночь» → day|night формата v1); оператор его не выбирает.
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
                'entity_id'    => $this->resolveEntityId($e['entity'], (int) $e['entity_id'], $cfg),
                'type'         => $e['type'],
                'duration_min'=> (int) $e['duration_min'],
            ], $cmp['events']),
            'actual_results' => $this->actualResults($cmp['actual_results'], $cfg),
        ];

        // Контроль резолва: после сидирования теряться нечему — но если
        // лист «События» ссылается на №, которого нет в листах парка/забоев,
        // честно печатаем и выбрасываем (валидация v1 к entity_id строга).
        $lost = array_filter($dataset['events'], fn ($e) => $e['entity_id'] === null);
        if ($lost) {
            foreach ($lost as $e) {
                $this->warn("  ⚠ событие без резолва: {$e['entity']} «{$e['entity_ref']}» не в листах шаблона — пропущено");
            }
            $dataset['events'] = array_values(array_filter($dataset['events'], fn ($e) => $e['entity_id'] !== null));
        }

        // Валидация ДО записи: датасет в каталоге обязан проходить ShiftDataset::load
        // (validate приватный у загрузчика — проверяем загрузкой temp-файла).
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

    // ------------------------------------------------------------------
    // Каталог шаблонов заказчика
    // ------------------------------------------------------------------

    /**
     * Свежий .xlsx из storage/app/simulation/templates/ (последний mtime).
     *
     * Каталог — единственное место хранения ЗАПОЛНЕННЫХ шаблонов: туда их
     * кладёт заказчик/оператор (scp/web-загрузка); вне git — это данные, не
     * код; переживает деплой в докере через bind-mount storage.
     * Первого запуска каталога нет (git пустые каталоги не хранит, storage/
     * игнорируется) — создаём сами, чтобы «положить файл и запустить команду»
     * не требовало отдельного шага mkdir.
     */
    private function latestTemplate(): string
    {
        $dir = storage_path('app/simulation/templates');
        if (!is_dir($dir) && !@mkdir($dir, 0755, true)) {
            return '';
        }
        $files = glob("{$dir}/*.xlsx") ?: [];
        if (!$files) {
            return '';
        }
        usort($files, fn ($a, $b) => filemtime($b) <=> filemtime($a));
        return (string) $files[0];
    }

    // ------------------------------------------------------------------
    // Сидирование справочников
    // ------------------------------------------------------------------

    /**
     * Мир карьера из engine_cfg шаблона → InfrastructureImporter.
     *
     * Тот же формат quarry.json (v1), та же механика updateOrCreate:
     * сущности связываются по стабильным кодам (number/name_miner/
     * name_zone/name_dump); повторный импорт обновляет существующие
     * записи, дублей не создаёт, ручные правки не затирает.
     */
    private function seedInfrastructure(array $cfg): array
    {
        $rocks = [];
        $miners = [];
        foreach ($cfg['miners'] as $m) {
            $rock = (string) ($m['rock_name'] ?? '');
            if ($rock !== '') {
                $rocks[$rock] = true;
            }
            $miners[] = [
                'code' => (string) $m['name'],
                'rock' => $rock,
                'capacity_per_trip' => (int) ($m['load_volume_m3'] ?? 50) ?: 50,
                'target_load_time' => (int) round(((float) ($m['loading_time_min'] ?? 5)) * 60) ?: 300,
            ];
        }

        $truckModels = [];
        $trucks = [];
        foreach ($cfg['trucks'] as $t) {
            $model = (string) ($t['model'] ?? '');
            if ($model === '') {
                $model = 'Самосвал (модель не указана)';
            }
            $truckModels[$model] = true;
            $trucks[] = [
                'code' => (string) $t['number'],
                'model' => $model,
            ];
        }

        $dumps = [];
        $zones = [];
        foreach ($cfg['zones'] as $z) {
            $dump = (string) ($z['dump_id'] ?? '');
            if ($dump !== '') {
                $dumps[$dump] = true;
            }
            // fill_fraction: интервал [min, max] начального заполнения —
            // берём фактический остаток зоны из листа (volume/capacity),
            // вне демо-режима импортер возьмёт min интервала.
            $frac = max(0.0, min(1.0, ((float) ($z['volume'] ?? 0)) / max(1.0, (float) ($z['capacity'] ?? 1))));
            $tq = $z['target_quality'] ?? null;
            $zone = [
                'code' => (string) $z['name'],
                'dump' => $dump,
                'rocks' => array_values(array_filter((array) ($z['accept_rocks'] ?? []), 'strlen')),
                'capacity_m3' => (float) ($z['capacity'] ?? 22800) ?: 22800,
                'fill_fraction' => [$frac, $frac],
                'delivery' => (bool) ($z['delivery'] ?? true),
            ];
            // target_quality движка {fe:{min,target,max}, s:{max}} → формат
            // quarry.json (импортер пишет как есть).
            if (is_array($tq) && isset($tq['fe']['target'])) {
                $zone['target_quality'] = ['fe' => (float) $tq['fe']['target']];
                if (isset($tq['s']['max'])) {
                    $zone['target_quality']['s'] = (float) $tq['s']['max'];
                }
            }
            $zones[] = $zone;
        }

        $distances = [];
        foreach ($cfg['orders'] as $o) {
            $minerName = $this->minerNameById((int) $o['miner_id'], $cfg);
            $dump = (string) ($o['dump_id'] ?? '');
            $km = $this->distanceFor((int) $o['miner_id'], $dump, $cfg);
            if ($minerName === null || $dump === '' || $km === null) {
                continue;
            }
            $distances[] = ['miner' => $minerName, 'dump' => $dump, 'km' => $km];
        }

        $world = [
            'version' => 1,
            'rocks' => array_map(fn ($r) => [
                'code' => $r,
                // quality_controlled: руды с контролем качества; остальное —
                // как в шаблоне не указано, честно false (движок не строит
                // регуляторы K_q для вскрыши — тот же принцип, что в демо).
                'quality_controlled' => str_contains($r, 'руда'),
                'density' => 2.5,
            ], array_keys($rocks)),
            'truck_models' => array_map(fn ($m) => [
                'code' => $m,
                'brand' => trim((string) (explode('-', $m)[0] ?? $m)),
                'model' => trim((string) strstr($m, '-')) ?: $m,
                'load_capacity' => 90,
                'fuel_capacity' => 600,
                'fuel_consumption' => 40,
            ], array_keys($truckModels)),
            'trucks' => $trucks,
            'miners' => $miners,
            'dumps' => array_map(fn ($d) => ['code' => $d], array_keys($dumps)),
            'zones' => $zones,
            'distances' => $distances,
            'miner_quality' => [],
        ];

        $tmp = tempnam(sys_get_temp_dir(), 'quarry') . '.json';
        file_put_contents($tmp, json_encode($world, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));

        $importer = new \App\Services\Simulation\InfrastructureImporter($tmp);
        $counts = $importer->import(false); // БЕЗ wipe: идемпотентное обновление

        @unlink($tmp);
        return $counts;
    }

    private function minerNameById(int $id, array $cfg): ?string
    {
        foreach ($cfg['miners'] as $m) {
            if ((int) $m['id'] === $id) {
                return (string) $m['name'];
            }
        }
        return null;
    }

    private function distanceFor(int $minerId, string $dump, array $cfg): ?float
    {
        $km = $cfg['distances'][$minerId][$dump] ?? null;
        return $km !== null ? (float) $km : null;
    }

    // ------------------------------------------------------------------
    // Резолв событий
    // ------------------------------------------------------------------

    /** Стабильная ссылка (переживает пересевы): имя/номер из листа. */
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
                return (string) ($t['number'] ?? ('№' . $id));
            }
        }
        return '№' . $id;
    }

    /**
     * id в БД ПОСЛЕ сидирования: тот же резолв, что у CompareSimulation
     * (Truck::number / Miner::name_miner), только по свежим записям из
     * шаблона. Сущность только что создана/обновлена сидером — не найдётся
     * разве что если лист «События» ссылается на №, отсутствующий в листах
     * парка/забоев (см. контроль в handle()).
     */
    private function resolveEntityId(string $entity, int $id, array $cfg): ?int
    {
        $ref = $this->entityRef($entity, $id, $cfg);
        if ($entity === 'truck') {
            return Truck::where('number', $ref)->value('id');
        }
        return Miner::where('name_miner', $ref)->value('id');
    }

    // ------------------------------------------------------------------
    // actual_results v1
    // ------------------------------------------------------------------

    /**
     * KPI листа «Смена» + недостающие поля:
     *   volume_by_rock_m3 — разрез по породам из добычи забоев (лист
     *   «Экскаваторы»: погрузка м³ × циклы), свёрстан с «Объёмом горной
     *   массы» (расхождение >5% — масштабируем к KPI-объёму);
     *   wait_loading_min / wait_unloading_min — орг. ожидания: простои
     *   минус поломки/ТО из листа «События», по половине (точного разреза
     *   в шаблоне нет).
     */
    private function actualResults(array $kpi, array $cfg): array
    {
        $out = [];
        foreach ($kpi as $k => $v) {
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
                continue;
            }
            $trips = $this->minerTrips($m, $cfg);
            $m3 = $perTrip * $trips;
            if ($m3 <= 0) {
                continue;
            }
            $byRock[$rock] = round(($byRock[$rock] ?? 0) + $m3, 1);
        }
        if ($byRock) {
            $sum = array_sum($byRock);
            $total = (float) ($out['total_volume_m3'] ?? 0);
            if ($total > 0 && $sum > 0 && abs($sum - $total) / $total > 0.05) {
                $k = $total / $sum;
                $byRock = array_map(fn ($v) => round($v * $k, 1), $byRock);
            }
            $out['volume_by_rock_m3'] = $byRock;
        }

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
        $kms = [];
        foreach ($cfg['orders'] ?? [] as $o) {
            if ((int) ($o['miner_id'] ?? 0) === (int) $miner['id']) {
                $km = $this->distanceFor((int) $o['miner_id'], (string) $o['dump_id'], $cfg);
                if ($km !== null) {
                    $kms[] = $km;
                }
            }
        }
        if (!$kms) {
            return 0.0;
        }
        $km = array_sum($kms) / count($kms);
        $cycle = $load + $unload + ($km * 2 / $speed * 60);
        $cycle = max(1.0, $cycle);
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
