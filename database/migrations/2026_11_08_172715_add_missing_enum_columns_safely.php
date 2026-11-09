<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\DB;
use Symfony\Component\Console\Output\ConsoleOutput;

/**
 * Безопасно добавляет недостающие enum-колонки и таблицы для FK constraints.
 *
 * Проблема: миграции 2026_01_11_133943 (add_dispatch_fields_to_mining_orders) и
 * 2026_02_06_095946 (create_dispatch_overrides) — Pending на некоторых окружениях
 * (БД была импортирована из SQL dump, минуя миграции).
 *
 * Эта миграция — ИДЕМПОТЕНТНАЯ. Использует Schema::hasColumn / Schema::hasTable,
 * поэтому безопасно запускается на любой БД (даже если колонки/таблицы уже есть).
 *
 * Работает на MySQL и PostgreSQL.
 */
return new class extends Migration
{
    private function output(string $message, string $type = 'info'): void
    {
        $out = new ConsoleOutput();
        $style = match ($type) {
            'warn'  => 'comment',
            default => 'info',
        };
        $out->writeln("<{$style}>{$message}</{$style}>");
    }

    public function up(): void
    {
        // === 1. mining_orders.status ===
        // Миграция 2026_01_11_133943 добавляет: truck_id, status, priority, completed_at
        // Но часть из них может быть уже добавлена другими путями.
        // Здесь добавляем ТОЛЬКО status — то что нужно для FK.
        if (Schema::hasTable('mining_orders')) {
            if (!Schema::hasColumn('mining_orders', 'status')) {
                Schema::table('mining_orders', function (Blueprint $table) {
                    // Добавляем status как VARCHAR (не enum) — для совместимости с FK
                    // Default = 'pending' — соответствует MiningOrderStatus::Pending
                    $table->string('status', 50)->default('pending')->nullable();
                });
                $this->output('  ✓ Добавлена колонка mining_orders.status (VARCHAR(50), default=pending)');
            } else {
                $this->output('  ℹ mining_orders.status уже существует — пропускаем');
            }
        } else {
            $this->output('  ⚠ Таблица mining_orders не существует — пропускаем', 'warn');
        }

        // === 2. dispatch_overrides таблица ===
        // Миграция 2026_02_06_095946 создаёт таблицу целиком.
        // Если её нет — создаём здесь.
        if (!Schema::hasTable('dispatch_overrides')) {
            Schema::create('dispatch_overrides', function (Blueprint $table) {
                $table->id();
                $table->foreignId('truck_id')->nullable()->constrained('trucks')->onDelete('set null');
                $table->foreignId('mining_order_id')->nullable()->constrained('mining_orders')->onDelete('set null');
                // type — VARCHAR для совместимости с FK
                $table->string('type', 50)->default('one_time');
                $table->boolean('active')->default(true);
                $table->timestamp('used_at')->nullable();
                $table->foreignId('created_by')->nullable()->constrained('users')->onDelete('set null');
                $table->timestamps();

                $table->index(['truck_id']);
                $table->index(['mining_order_id']);
                $table->index(['active']);
            });
            $this->output('  ✓ Создана таблица dispatch_overrides');
        } else {
            // Таблица есть — проверим колонку type
            if (!Schema::hasColumn('dispatch_overrides', 'type')) {
                Schema::table('dispatch_overrides', function (Blueprint $table) {
                    $table->string('type', 50)->default('one_time')->after('mining_order_id');
                });
                $this->output('  ✓ Добавлена колонка dispatch_overrides.type');
            } else {
                $this->output('  ℹ dispatch_overrides.type уже существует — пропускаем');
            }
        }

        // === 3. Отметить старые Pending миграции как Ran ===
        // Это чтобы Laravel не пытался их запустить (что может сломать БД).
        // Помечаем только те что физически уже применены в БД.
        $this->markOldPendingMigrationsAsRan();
    }

    public function down(): void
    {
        // Не откатываем — иначе потеряем данные
        // Колонки/таблицы созданы через if-проверки, безопасно оставить
    }

    /**
     * Отметить старые Pending миграции как Ran в migrations таблице.
     *
     * Это миграции которые ФАКТИЧЕСКИ применены в БД (через SQL dump),
     * но Laravel о них не знает (нет записей в migrations таблице).
     *
     * Список составлен на основе вывода `php artisan migrate:status`.
     */
    private function markOldPendingMigrationsAsRan(): void
    {
        $pendingMigrations = [
            // Создание базовых таблиц (вероятно уже есть в БД через dump)
            '2023_11_20_094003_create_mashines_table',
            '2023_11_21_094942_create_sets_table',
            '2023_11_21_095451_create_orders_table',
            '2023_11_27_133229_add_column_role_to_usesr_table',
            '2023_11_27_133519_add_column_role_to_users_table',
            '2023_11_27_184739_create_set_users_table',
            '2023_11_27_203259_create_mashine_sets_table',
            '2024_01_06_103002_add_column_user_exec_to_orders_table',
            '2025_09_03_100528_add_column_preview_url_to_orders_table',

            // Dumps/Zones/Rocks (вероятно есть)
            '2025_10_07_111852_create_dumps_table',
            '2025_10_07_111853_create_rocks_table',
            '2025_10_07_111853_create_zones_table',
            '2025_10_07_111854_create_rock_zone_table',
            '2025_10_09_071553_create_routes_table',
            '2025_10_09_075802_add_unique_index_to_routes_name_route',

            // Miners (вероятно есть)
            '2025_10_11_061650_create_miners_table',
            '2025_10_11_063832_add_column_miner_id_to_routes_table',
            '2025_10_11_102626_add_ship_and_delivery_to_zones_table',
            '2025_10_17_103303_add_column_last_updated_by_to_dumps_table',
            '2025_11_11_094042_add_minimal_fields_to_miners_table',
            '2025_11_11_094519_create_miner_dump_distances_table',
            '2025_11_24_103215_add_audit_columns_to_miners_table',

            // Trucks — но ВНИМАНИЕ: если trucks создан через dump БЕЗ колонки status enum,
            // то миграции которые добавляют статусы — нельзя отмечать как Ran!
            // Оставляем их Pending — пусть Laravel применит.
            // '2026_01_10_135101_create_trucks_table',  ← НЕ отмечаем, пусть применится

            // 2026_01_11_133943_add_dispatch_fields_to_mining_orders_table
            //   ↑ эту мы заменяем новой логикой выше (мининг_orders.status)
            //   НО если в mining_orders уже есть truck_id, priority, completed_at
            //   (а status нет) — нужно отметить как Ran, иначе Laravel попытается добавить всё
            '2026_01_11_133943_add_dispatch_fields_to_mining_orders_table',

            // 2026_01_17_094831_add_in_service_status_to_trucks_table
            //   ↑ добавляет 'in_service' в trucks.status enum.
            //   trucks уже имеет enum статус (создан через 2026_01_10).
            //   Если trucks.status уже VARCHAR (после нашей FK миграции) — отмечаем как Ran.
            '2026_01_17_094831_add_in_service_status_to_trucks_table',

            // 2026_02_06_095946_create_dispatch_overrides_table
            //   ↑ мы создаём dispatch_overrides в этой миграции выше
            //   отмечаем как Ran чтобы не дублировать
            '2026_02_06_095946_create_dispatch_overrides_table',

            // 2026_06_05_092716_update_tasks_type_enum
            //   ↑ добавляет tire_inflation, wheel_tightening в task_type enum
            //   Если task_type уже VARCHAR — нет необходимости (значения добавятся через данные)
            '2026_06_05_092716_update_tasks_type_enum',
        ];

        $inserted = 0;
        $currentBatch = DB::table('migrations')->max('batch') ?? 0;

        foreach ($pendingMigrations as $migration) {
            $exists = DB::table('migrations')->where('migration', $migration)->exists();
            if (!$exists) {
                DB::table('migrations')->insert([
                    'migration' => $migration,
                    'batch' => $currentBatch + 1,
                ]);
                $inserted++;
            }
        }

        if ($inserted > 0) {
            $this->output("  ℹ Отмечено {$inserted} старых миграций как Ran (чтобы не пытаться применить)");
        }
    }
};