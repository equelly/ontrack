<?php

namespace App\Console\Commands;

use App\Models\ProcessEvent;
use App\Services\EventLogger;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * process-events:check — полная диагностика журнала хронометража.
 *
 * Инцидент 2026-12-03, этап 2: демо едет, таблица есть, БД/схема/миграция
 * подтверждены, но самотест записи FAIL в обеих ветках. Значит вставка
 * падает, а ошибка спрятана в catch EventLogger'а (laravel.log). Чтобы не
 * гадать по логу вслепую, команда САМА показывает причину:
 *
 *   3а. Фактические колонки process_events против миграции в коде —
 *       ловит дрейф схемы (таблица создана старой версией патча);
 *   3б. Сырая вставка через Query Builder — печатает настоящий SQLSTATE
 *       (нет колонки, NOT NULL, права, duplicate key…);
 *   3в. Вставка через модель ProcessEvent — отделяет проблемы модели
 *       (fillable/casts) от проблем БД;
 *   4.  Самотест обеих веток EventLogger (прямая и afterCommit);
 *   5.  Хвост laravel*.log по слову «EventLogger» — что ловал catch.
 *
 * Вся диагностика печатается в консоль напрямую: сбой самого логирования
 * не сможет спрятать причину. selftest-записи видно обычным SELECT'ом;
 * `--clean` удаляет их.
 */
class ProcessEventsCheck extends Command
{
    protected $signature = 'process-events:check {--clean : удалить selftest-записи после проверки}';

    protected $description = 'Диагностика журнала process_events: соединение/схема/колонки + сырая вставка с выводом ошибки + самотест';

    /** Колонки process_events по миграции в коде (2026_12_02_150000). */
    private const EXPECTED_COLUMNS = [
        'id', 'occurred_at', 'actor_id', 'actor_role', 'entity_type', 'entity_id',
        'entity_label', 'action', 'old_value', 'new_value', 'context', 'source', 'created_at',
    ];

    public function handle(): int
    {
        $this->info('▶ Диагностика журнала хронометража (process_events)');

        // ===== 1. Куда смотрит приложение =====
        $connName = (string) config('database.default');
        $cfg      = config("database.connections.{$connName}", []);

        $live = ['database' => '?', 'schema' => '?', 'search_path' => '?'];
        try {
            $live['database']    = DB::select('select current_database() as s')[0]->s ?? '?';
            $live['schema']      = DB::select('select current_schema() as s')[0]->s ?? '?';
            $live['search_path'] = DB::select('show search_path')[0]->search_path ?? '?';
        } catch (\Throwable $e) {
            $this->error('БД недоступна: ' . $e->getMessage());
            return self::FAILURE;
        }

        $this->table(['Параметр', 'Значение'], [
            ['Соединение (database.default)', $connName],
            ['БД из конфига', ($cfg['database'] ?? '?') . ' @ ' . ($cfg['host'] ?? '?') . ':' . ($cfg['port'] ?? '?')],
            ['БД фактически (current_database())', $live['database']],
            ['current_schema()', $live['schema']],
            ['search_path', $live['search_path']],
            ['app.demo_mode', config('app.demo_mode') ? 'true' : 'false'],
        ]);
        $this->newLine();
        $this->line("SELECT вручную выполняйте в БД <info>{$live['database']}</info> — иначе смотрите не туда, куда пишет приложение.");

        // ===== 2. Видит ли приложение таблицу =====
        $hasTable = Schema::hasTable('process_events');
        $anySchemas = DB::selectOne(
            "select string_agg(table_schema, ', ') as schemas from information_schema.tables where table_name = 'process_events'"
        )?->schemas;

        $migrated = DB::table('migrations')
            ->where('migration', 'like', '%create_process_events_tables%')
            ->exists();

        $this->table(['Проверка', 'Результат'], [
            ['Schema::hasTable(process_events)', $hasTable ? 'ДА' : 'НЕТ'],
            ['Таблица существует в схемах (information_schema)', $anySchemas ?? '— нигде'],
            ['Миграция create_process_events_tables', $migrated ? 'применена' : 'НЕ найдена'],
        ]);
        $this->newLine();

        if (!$hasTable) {
            $this->warn('EventLogger НЕ видит таблицу по каталогу — события не писались именно поэтому.');
            if ($anySchemas) {
                $this->warn("Таблица существует, но в схеме {$anySchemas}, а соединение смотрит на {$live['schema']}.");
                $this->line('Решение: перенесите таблицу в рабочую схему или поправьте search_path соединения в config/database.php.');
            } elseif (!$migrated) {
                $this->line('Решение: <info>php artisan migrate</info> (или перезапустите демо — demo:reset мигрирует сам).');
            }
            return self::FAILURE;
        }

        // ===== 3. Что уже в журнале =====
        $count = DB::table('process_events')->count();
        $this->info("Записей в журнале: {$count}");
        $this->newLine();

        // ===== 3а. Фактические колонки против миграции в коде =====
        $columns = DB::table('information_schema.columns')
            ->where('table_schema', $live['schema'])
            ->where('table_name', 'process_events')
            ->orderBy('ordinal_position')
            ->get(['column_name', 'data_type', 'is_nullable']);

        $this->table(
            ['Колонка (фактически в БД)', 'тип', 'null'],
            $columns->map(fn ($c) => [
                $c->column_name,
                $c->data_type,
                $c->is_nullable === 'YES' ? 'да' : 'NOT NULL',
            ])->all(),
        );
        $this->newLine();

        $missing = array_values(array_diff(self::EXPECTED_COLUMNS, $columns->pluck('column_name')->all()));
        $extra   = array_values(array_diff($columns->pluck('column_name')->all(), self::EXPECTED_COLUMNS));

        if ($missing !== [] || $extra !== []) {
            $this->warn('✗ Схема таблицы в БД ОТЛИЧАЕТСЯ от миграции в коде — вставка падает на расхождении.');
            if ($missing !== []) {
                $this->warn('  Нет колонок: ' . implode(', ', $missing));
            }
            if ($extra !== []) {
                $this->warn('  Лишние колонки: ' . implode(', ', $extra));
            }
            if ($count === 0) {
                $this->line('  Журнал пуст — пересоздайте таблицу по миграции из кода (без потерь):');
                $this->line('    psql:   DROP TABLE process_events;');
                $this->line("    psql:   DELETE FROM migrations WHERE migration = '2026_12_02_150000_create_process_events_tables';");
                $this->line('    shell:  php artisan migrate');
            } else {
                $this->line('  В журнале есть данные — добавьте недостающие колонки вручную:');
                $this->line('    psql: ALTER TABLE process_events ADD COLUMN <имя> <тип>;  -- по списку «Нет колонок» выше');
            }
            $this->newLine();
        } else {
            $this->line('Схема совпадает с миграцией в коде.');
            $this->newLine();
        }

        // ===== 3б. Сырая вставка (мимо EventLogger): показать настоящий SQLSTATE =====
        $rawOk = true;
        try {
            DB::table('process_events')->insert([
                'occurred_at'  => now(),
                'actor_id'     => null,
                'actor_role'   => null,
                'entity_type'  => 'journal',
                'entity_id'    => null,
                'entity_label' => 'process-events:check',
                'action'       => 'selftest_raw',
                'old_value'    => null,
                'new_value'    => 'прямая вставка Query Builder',
                'context'      => null,
                'source'       => 'system',
            ]);
            $this->info('✓ Прямая вставка через Query Builder прошла.');
        } catch (\Throwable $e) {
            $rawOk = false;
            $this->error('✗ Прямая вставка падает — ПРИЧИНА НА УРОВНЕ БД (это и есть ответ):');
            $this->line('  ' . mb_substr($e->getMessage(), 0, 600));
            $this->newLine();
        }

        // ===== 3в. Вставка через модель =====
        $modelOk = true;
        if ($rawOk) {
            try {
                ProcessEvent::create([
                    'occurred_at'  => now(),
                    'actor_id'     => null,
                    'actor_role'   => null,
                    'entity_type'  => 'journal',
                    'entity_id'    => null,
                    'entity_label' => 'process-events:check',
                    'action'       => 'selftest_model',
                    'old_value'    => null,
                    'new_value'    => 'вставка через модель ProcessEvent',
                    'context'      => null,
                    'source'       => 'system',
                ]);
                $this->info('✓ Вставка через модель ProcessEvent прошла.');
            } catch (\Throwable $e) {
                $modelOk = false;
                $this->error('✗ ProcessEvent::create падает (QueryBuilder работает) — проблема в модели:');
                $this->line('  ' . mb_substr($e->getMessage(), 0, 600));
                $this->newLine();
            }
        }
        $this->newLine();

        // ===== 4. Самотест EventLogger: обе ветки записи =====
        $before = DB::table('process_events')->count();

        EventLogger::log(
            entityType: 'journal',
            entityId: null,
            action: 'selftest',
            newValue: 'запись вне транзакции',
            entityLabel: 'process-events:check',
            source: 'system',
        );
        $okDirect = $rawOk && (DB::table('process_events')->count() === $before + 1);

        DB::transaction(function () {
            EventLogger::log(
                entityType: 'journal',
                entityId: null,
                action: 'selftest',
                newValue: 'запись внутри транзакции (afterCommit)',
                entityLabel: 'process-events:check',
                source: 'system',
            );
        });
        $okAfterCommit = $rawOk && (DB::table('process_events')->count() === $before + ($okDirect ? 2 : 1));

        $this->table(['Ветка записи', 'Результат'], [
            ['Вне транзакции (прямая)', $okDirect ? 'PASS — строка записана' : 'FAIL — строка НЕ появилась'],
            ['Внутри DB::transaction (afterCommit)', $okAfterCommit ? 'PASS — строка записана' : 'FAIL — событие потеряно'],
        ]);
        $this->newLine();

        // ===== 5. Хвост логов: что ловал catch EventLogger =====
        $this->line('Последние записи со словом «EventLogger» в storage/logs/*.log:');
        $logLines = $this->collectEventLoggerLogLines();
        if ($logLines !== []) {
            foreach ($logLines as $line) {
                $this->line('  ' . $line);
            }
        } else {
            $this->line('  — ничего не найдено');
        }
        $this->newLine();

        // ===== Вердикт =====
        $allOk = $rawOk && $modelOk && $okDirect && $okAfterCommit;

        if ($allOk) {
            $this->info('✓ Запись журнала полностью работоспособна: БД, модель и обе ветки EventLogger пишут.');
            $this->line('Если журнал был пуст — теперь события пойдут: выполните реальное действие '
                . '(смена статуса, назначение маршрута) и проверьте SELECT * FROM process_events '
                . "ORDER BY id DESC LIMIT 10 в БД <info>{$live['database']}</info>. Учтите: demo:reset "
                . 'очищает журнал в начале каждого прогона демо.');
        } elseif (!$rawOk) {
            $this->error('✗ Итог: вставка падает на уровне БД — причина напечатана выше, в разделе '
                . '«Прямая вставка». Устраните её (схема/права/констрейнт) — события заработают.');
        } elseif (!$modelOk) {
            $this->error('✗ Итог: проблема в модели ProcessEvent — причина напечатана выше, в разделе '
                . '«Вставка через модель». Сверьте app/Models/ProcessEvent.php с патчем.');
        } else {
            $this->error('✗ Итог: БД и модель пишут, но EventLogger теряет события — смотрите записи '
                . 'EventLogger из лога выше («log() упал на входе» = исключение до вставки).');
        }

        if ($this->option('clean')) {
            $deleted = DB::table('process_events')->where('action', 'like', 'selftest%')->delete();
            $this->info("selftest-записей удалено: {$deleted}");
        }

        return $allOk ? self::SUCCESS : self::FAILURE;
    }

    /**
     * Хвост логов (до двух свежих файлов, последний 128 КБ) по слову
     * «EventLogger»: что реально ловили catch-блоки журнала.
     *
     * @return list<string>
     */
    private function collectEventLoggerLogLines(): array
    {
        $files = glob(storage_path('logs/laravel*.log')) ?: [];
        if ($files === []) {
            return [];
        }
        usort($files, fn ($a, $b) => filemtime($b) <=> filemtime($a));

        $lines = [];
        foreach (array_slice($files, 0, 2) as $file) {
            $size = filesize($file) ?: 0;
            $fh = @fopen($file, 'r');
            if ($fh === false) {
                continue;
            }
            fseek($fh, max(0, $size - 131072));
            $tail = stream_get_contents($fh) ?: '';
            fclose($fh);

            foreach (explode("\n", $tail) as $line) {
                if (str_contains($line, 'EventLogger')) {
                    $lines[] = '[' . basename($file) . '] ' . mb_substr($line, 0, 500);
                }
            }
        }

        return array_slice($lines, -10);
    }
}
