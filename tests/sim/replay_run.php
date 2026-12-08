<?php
/**
 * replay_run.php — CLI replay-конвейер (standalone, без Laravel).
 *
 *   php replay_run.php import <шаблон.xlsx> <out.json>
 *       — разбор заполненного шаблона → конфиг ReplayEngine + compare-JSON
 *
 *   php replay_run.php run <out.json>
 *       — replay смены через реальный WRR-скорер, печатает таблицу
 *         «факт vs наша система» (11 KPI) в консоль
 *
 *   php replay_run.php batch <директория_с_json>
 *       — прогон всех *.json + агрегация средних по сменам
 *
 * БД-клей (справочники Laravel) подключается на машине пользователя —
 * здесь движок питается файловым конфигом 1:1.
 */

namespace App\Sim;

require_once __DIR__ . '/RealWrrScore.php';
require_once __DIR__ . '/ReplayEngine.php';
require_once __DIR__ . '/TemplateParser.php';

const KPI_KEYS = [
    'avg_distance'    => 'Среднее расстояние (км)',
    'total_empty_km'  => 'Холостой пробег — всего (км)',
    'empty_pct'       => 'Холостой пробег (%)',
    'truck_kio'       => 'КИО самосвалов (%)',
    'miner_kio'       => 'КИО экскаваторов (%)',
    'truck_pause_min' => 'Простои самосвалов (мин)',
    'avg_truck_pause' => 'Средний простой самосвала (мин)',
    'miner_idle_min'  => 'Простои экскаваторов (мин)',
    'avg_miner_idle'  => 'Средний простой экскаватора (мин)',
    'trips_count'     => 'Рейсов (шт)',
    'total_volume'    => 'Объём горной массы (м³)',
];

function cmdImport(string $xlsxPath, string $outJson): int
{
    $parser = new TemplateParser($xlsxPath);
    $parsed = $parser->parse();

    \file_put_contents($outJson, \json_encode(
        $parsed,
        \JSON_PRETTY_PRINT | \JSON_UNESCAPED_UNICODE | \JSON_UNESCAPED_SLASHES
    ));
    $cfg = $parsed['engine_cfg'];
    \printf("Импорт: %s\n  забоев=%d самосвалов=%d зон=%d маршрутов=%d событий=%d\n",
        \basename($xlsxPath),
        \count($cfg['miners']), \count($cfg['trucks']), \count($cfg['zones']),
        \count($cfg['orders']), \count($cfg['events']));
    \printf("  Параметры: скорость=%.1f погрузка=%.0f разгрузка=%.0f смена=%d мин\n",
        $cfg['avg_speed'], $cfg['avg_load_time'], $cfg['avg_unload_time'], $cfg['shift_minutes']);
    \printf("  Конфиг сохранён: %s\n", $outJson);
    return 0;
}

function cmdRun(string $jsonPath): array
{
    $parsed = \json_decode(\file_get_contents($jsonPath), true);
    if (!\is_array($parsed) || !isset($parsed['engine_cfg'])) {
        fwrite(STDERR, "Некорректный конфиг: {$jsonPath}\n");
        exit(1);
    }
    $engine = new ReplayEngine($parsed['engine_cfg']);
    $simulated = $engine->run();
    $actual = $parsed['compare_json']['actual_results'] ?? [];

    printCompareTable($actual, $simulated, \basename($jsonPath));
    return ['actual' => $actual, 'simulated' => $simulated];
}

/**
 * fact — прогон «как без системы» (policy=dispatcher: ближайший отвал,
 * первая зона). Обе колонки сравнения рождаются из ОДНОЙ физики движка,
 * различаются только решения. Печатает KPI факта в JSON (для записи
 * итогов в шаблон и для отчёта).
 */
function cmdFact(string $jsonPath, bool $asJson = false): array
{
    $parsed = \json_decode(\file_get_contents($jsonPath), true);
    if (!\is_array($parsed) || !isset($parsed['engine_cfg'])) {
        fwrite(STDERR, "Некорректный конфиг: {$jsonPath}\n");
        exit(1);
    }
    $cfg = $parsed['engine_cfg'];
    $cfg['policy'] = 'dispatcher';
    $result = (new ReplayEngine($cfg))->run();

    if ($asJson) {
        echo \json_encode($result, \JSON_UNESCAPED_UNICODE), "\n";
    } else {
        \printf("Факт (без системы): рейсов=%d объём=%.0f м³ КИО самосвалов=%.1f%% КИО забоев=%.1f%%\n",
            $result['trips_count'], $result['total_volume'], $result['truck_kio'], $result['miner_kio']);
    }
    return $result;
}

function cmdBatch(string $dir): int
{
    $files = \glob(\rtrim($dir, '/') . '/*.json');
    if ($files === [] || $files === false) {
        \fwrite(\STDERR, "Нет *.json в {$dir}\n");
        return 1;
    }
    \sort($files);
    $sums = ['actual' => [], 'simulated' => []];
    $n = 0;
    foreach ($files as $f) {
        $r = \json_decode(\file_get_contents($f), true);
        if (!\is_array($r) || !isset($r['engine_cfg'])) {
            continue;
        }
        $n++;
        $sim = (new ReplayEngine($r['engine_cfg']))->run();
        $act = $r['compare_json']['actual_results'] ?? [];
        foreach (KPI_KEYS as $k => $label) {
            $sums['simulated'][$k] = ($sums['simulated'][$k] ?? 0) + (float) ($sim[$k] ?? 0);
            $sums['actual'][$k] = ($sums['actual'][$k] ?? 0) + (float) ($act[$k] ?? 0);
        }
    }
    if ($n === 0) {
        \fwrite(\STDERR, "Валидных конфигов не найдено\n");
        return 1;
    }
    $avg = [];
    foreach (KPI_KEYS as $k => $label) {
        $avg['actual'][$k] = \round($sums['actual'][$k] / $n, 1);
        $avg['simulated'][$k] = \round($sums['simulated'][$k] / $n, 1);
    }
    $avg['simulated']['label'] = 'Replay — среднее по ' . $n . ' сменам';
    printCompareTable($avg['actual'], $avg['simulated'], "БАТЧ: {$n} смен (среднее)");
    return 0;
}

function printCompareTable(array $actual, array $simulated, string $title): void
{
    \printf("\n=== %s ===\n", $title);
    \printf("%-36s %14s %14s %12s\n", 'Метрика', 'Факт', 'Наша система', 'Разница');
    echo \str_repeat('-', 80), "\n";
    foreach (KPI_KEYS as $k => $label) {
        $a = $actual[$k] ?? null;
        $s = $simulated[$k] ?? null;
        if ($a === null && $s === null) {
            continue;
        }
        $aStr = $a === null ? '—' : \number_format((float) $a, 1, '.', ' ');
        $sStr = $s === null ? '—' : \number_format((float) $s, 1, '.', ' ');
        $dStr = ($a !== null && $s !== null)
            ? \sprintf('%+6.1f%%', ((float) $s - (float) $a) / \max(\abs((float) $a), 0.001) * 100)
            : '—';
        \printf("%-36s %14s %14s %12s\n", $label, $aStr, $sStr, $dStr);
    }
    $simLabel = $simulated['label'] ?? 'система';
    echo \str_repeat('-', 80), "\n  Источник: {$simLabel}\n";
}

$cmd = $argv[1] ?? '';
$PHP = $argv[0];

if ($cmd === 'import' && isset($argv[2], $argv[3])) {
    exit(cmdImport($argv[2], $argv[3]));
} elseif ($cmd === 'run' && isset($argv[2])) {
    cmdRun($argv[2]);
    exit(0);
} elseif ($cmd === 'fact' && isset($argv[2])) {
    // php replay_run.php fact <config.json> [--json]
    cmdFact($argv[2], in_array('--json', $argv, true));
    exit(0);
} elseif ($cmd === 'batch' && isset($argv[2])) {
    exit(cmdBatch($argv[2]));
} else {
    fwrite(STDERR, "Использование:\n  php {$PHP} import <шаблон.xlsx> <out.json>\n  php {$PHP} run <out.json>\n  php {$PHP} fact <out.json> [--json]\n  php {$PHP} batch <директория>\n");
    exit(1);
}
