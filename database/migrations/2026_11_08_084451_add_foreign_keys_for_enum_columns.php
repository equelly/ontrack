<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\DB;
use Symfony\Component\Console\Output\ConsoleOutput;

/**
 * Добавляет Foreign Key constraints на enum-колонки.
 *
 * Запускать ПОСЛЕ ReferenceDataSeeder — иначе FK не сработает
 * (нет значений в справочниках для существующих данных).
 *
 * Стратегия:
 *   1. КОНВЕРТАЦИЯ ENUM → VARCHAR: MySQL ENUM тип несовместим с VARCHAR для FK.
 *      Поэтому сначала ALTER COLUMN TYPE ENUM → VARCHAR(50) с тем же collation.
 *      Сохраняем default value и nullable.
 *   2. ВЫРАВНИВАНИЕ COLLATION: обе колонки (table.column и refTable.refColumn)
 *      должны иметь ИДЕНТИЧНЫЙ collation, иначе FK упадёт с errno 150.
 *   3. Проверка orphaned values — если в колонке есть значения которых нет
 *      в справочнике, FK пропускается + warning.
 *
 * FK на string column (value) — работает в MySQL и PostgreSQL.
 */
return new class extends Migration
{
    /**
     * Вывод в консоль (Migration не имеет $this->command как Seeder).
     */
    private function output(string $message, string $type = 'info'): void
    {
        $out = new ConsoleOutput();
        $style = match ($type) {
            'warn'    => 'comment',
            'error'   => 'error',
            default   => 'info',
        };
        $out->writeln("<{$style}>{$message}</{$style}>");
    }

    public function up(): void
    {
        // 1. trucks.status → truck_statuses.value
        $this->addForeignKey('trucks', 'status', 'truck_statuses', 'value');

        // 2. mining_orders.status → mining_order_statuses.value
        $this->addForeignKey('mining_orders', 'status', 'mining_order_statuses', 'value');

        // 3. truck_planned_tasks.task_type → truck_planned_task_types.value
        $this->addForeignKey('truck_planned_tasks', 'task_type', 'truck_planned_task_types', 'value');

        // 4. dispatch_overrides.type → dispatch_override_types.value
        $this->addForeignKey('dispatch_overrides', 'type', 'dispatch_override_types', 'value');

        // 5. trip_pauses.type → trip_pause_types.value
        $this->addForeignKey('trip_pauses', 'type', 'trip_pause_types', 'value');

        // 6. service_posts.type → service_post_types.value
        $this->addForeignKey('service_posts', 'type', 'service_post_types', 'value');

        // 7. berm_requests.status → berm_request_statuses.value
        $this->addForeignKey('berm_requests', 'status', 'berm_request_statuses', 'value');
    }

    public function down(): void
    {
        Schema::table('trucks',              fn (Blueprint $t) => $t->dropForeign(['status']));
        Schema::table('mining_orders',       fn (Blueprint $t) => $t->dropForeign(['status']));
        Schema::table('truck_planned_tasks', fn (Blueprint $t) => $t->dropForeign(['task_type']));
        Schema::table('dispatch_overrides',  fn (Blueprint $t) => $t->dropForeign(['type']));
        Schema::table('trip_pauses',         fn (Blueprint $t) => $t->dropForeign(['type']));
        Schema::table('service_posts',       fn (Blueprint $t) => $t->dropForeign(['type']));
        Schema::table('berm_requests',       fn (Blueprint $t) => $t->dropForeign(['status']));
    }

    /**
     * Безопасно добавить FK constraint.
     *
     * Шаги:
     *   1. Проверить существование колонки и справочника
     *   2. Если колонка ENUM → конвертировать в VARCHAR(50)
     *   3. Выровнять collation обеих колонок
     *   4. Проверить orphaned values
     *   5. Добавить FK
     */
    private function addForeignKey(string $table, string $column, string $refTable, string $refColumn): void
    {
        if (!Schema::hasColumn($table, $column)) {
            $this->output("  ⚠ Колонка {$table}.{$column} не существует — пропускаем FK", 'warn');
            return;
        }

        if (!Schema::hasTable($refTable)) {
            $this->output("  ⚠ Таблица {$refTable} не существует — пропускаем FK для {$table}.{$column}", 'warn');
            return;
        }

        // Шаг 1: Конвертация ENUM → VARCHAR (MySQL-specific)
        $this->convertEnumToVarchar($table, $column);

        // Шаг 2: Выровнять collation обеих колонок
        $this->alignCollation($table, $column, $refTable, $refColumn);

        // Шаг 3: Проверка целостности данных перед добавлением FK
        $orphanedValues = DB::table($table)
            ->whereNotNull($column)
            ->whereNotIn($column, fn ($q) => $q->select($refColumn)->from($refTable))
            ->select($column)
            ->distinct()
            ->pluck($column);

        if ($orphanedValues->isNotEmpty()) {
            $this->output(
                "  ⚠ НЕ добавлен FK {$table}.{$column} → {$refTable}.{$refColumn}\n" .
                "    Найдены значения без соответствия в справочнике: " .
                $orphanedValues->implode(', '),
                'warn'
            );
            return;
        }

        // Шаг 4: Добавить FK
        try {
            Schema::table($table, function (Blueprint $t) use ($column, $refTable, $refColumn) {
                $t->foreign($column)
                    ->references($refColumn)
                    ->on($refTable)
                    ->onDelete('RESTRICT')
                    ->onUpdate('CASCADE');
            });
            $this->output("  ✓ FK: {$table}.{$column} → {$refTable}.{$refColumn}");
        } catch (\Throwable $e) {
            $this->output(
                "  ⚠ Ошибка добавления FK {$table}.{$column} → {$refTable}.{$refColumn}: " . $e->getMessage(),
                'warn'
            );
        }
    }

    /**
     * Конвертировать MySQL ENUM колонку в VARCHAR(50).
     *
     * MySQL ENUM тип несовместим с VARCHAR для FK constraints.
     * Сохраняем default value и nullable.
     *
     * Только для MySQL. PostgreSQL использует VARCHAR с CHECK или нативный enum тип.
     */
    private function convertEnumToVarchar(string $table, string $column): void
    {
        if (DB::getDriverName() !== 'mysql') {
            return;
        }

        $columnInfo = DB::selectOne("
            SELECT DATA_TYPE, COLUMN_DEFAULT, IS_NULLABLE, COLUMN_TYPE
            FROM information_schema.COLUMNS
            WHERE TABLE_SCHEMA = DATABASE()
              AND TABLE_NAME = ?
              AND COLUMN_NAME = ?
        ", [$table, $column]);

        if (!$columnInfo) {
            return;
        }

        $dataType = strtolower($columnInfo->DATA_TYPE);

        // Если уже VARCHAR — ничего не делаем
        if ($dataType === 'varchar') {
            return;
        }

        // Если ENUM — конвертируем
        if ($dataType === 'enum') {
            // Сохраняем default и nullable
            $nullable = $columnInfo->IS_NULLABLE === 'YES' ? 'NULL' : 'NOT NULL';
            $defaultClause = '';
            if ($columnInfo->COLUMN_DEFAULT !== null) {
                $escapedDefault = addslashes($columnInfo->COLUMN_DEFAULT);
                $defaultClause = "DEFAULT '{$escapedDefault}'";
            }

            DB::statement(
                "ALTER TABLE `{$table}` MODIFY `{$column}` VARCHAR(50) {$nullable} {$defaultClause}"
            );

            $this->output("  ℹ Конвертирован ENUM → VARCHAR(50): {$table}.{$column}");
        }
    }

    /**
     * Выровнять collation обеих колонок.
     *
     * MySQL требует IDENTICAL collation для FK. Если collation отличается — errno 150.
     * Берём collation из referenced колонки (справочника) и применяем к table.column.
     */
    private function alignCollation(string $table, string $column, string $refTable, string $refColumn): void
    {
        if (DB::getDriverName() !== 'mysql') {
            return;
        }

        // Получить collation referenced колонки (справочника)
        $refInfo = DB::selectOne("
            SELECT COLLATION_NAME, CHARACTER_SET_NAME, COLUMN_DEFAULT, IS_NULLABLE
            FROM information_schema.COLUMNS
            WHERE TABLE_SCHEMA = DATABASE()
              AND TABLE_NAME = ?
              AND COLUMN_NAME = ?
        ", [$refTable, $refColumn]);

        if (!$refInfo || !$refInfo->COLLATION_NAME) {
            return;
        }

        // Получить текущий collation table.column
        $curInfo = DB::selectOne("
            SELECT COLLATION_NAME
            FROM information_schema.COLUMNS
            WHERE TABLE_SCHEMA = DATABASE()
              AND TABLE_NAME = ?
              AND COLUMN_NAME = ?
        ", [$table, $column]);

        // Если collation уже совпадает — ничего не делаем
        if ($curInfo && $curInfo->COLLATION_NAME === $refInfo->COLLATION_NAME) {
            return;
        }

        // ALTER table.column чтобы collation совпадал с referenced
        $charset = $refInfo->CHARACTER_SET_NAME;
        $collation = $refInfo->COLLATION_NAME;

        // Получить default и nullable для table.column (сохраняем)
        $colInfo = DB::selectOne("
            SELECT COLUMN_DEFAULT, IS_NULLABLE
            FROM information_schema.COLUMNS
            WHERE TABLE_SCHEMA = DATABASE()
              AND TABLE_NAME = ?
              AND COLUMN_NAME = ?
        ", [$table, $column]);

        $nullable = $colInfo && $colInfo->IS_NULLABLE === 'YES' ? 'NULL' : 'NOT NULL';
        $defaultClause = '';
        if ($colInfo && $colInfo->COLUMN_DEFAULT !== null) {
            $escapedDefault = addslashes($colInfo->COLUMN_DEFAULT);
            $defaultClause = "DEFAULT '{$escapedDefault}'";
        }

        DB::statement(
            "ALTER TABLE `{$table}` MODIFY `{$column}` VARCHAR(50) " .
            "CHARACTER SET {$charset} COLLATE {$collation} {$nullable} {$defaultClause}"
        );

        $this->output("  ℹ Выровнен collation {$table}.{$column} → {$collation}");
    }
};
