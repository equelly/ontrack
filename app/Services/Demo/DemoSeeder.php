<?php

namespace App\Services\Demo;

use App\Models\Rock;
use App\Models\Miner;
use App\Models\Dump;
use App\Models\Mashine;
use App\Models\Zone;
use App\Models\Truck;
use App\Models\TruckModel;
use App\Models\User;
use App\Models\MiningOrder;
use App\Models\MinerDumpDistance;
use App\Models\MinerRockQuality;
use App\Models\ServicePost;
use App\Models\SystemSetting;
use App\Services\RouteAssignmentService;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;

/**
 * DemoSeeder — засев демо-карьера для презентации Минцифры.
 *
 * prepare()  — полный пересев: чистит все демо-таблицы и создаёт целостный
 *              мир (породы, забои, перегрузки, зоны, самосвалы, расстояния,
 *              качество, пользователи) + начальное операционное состояние.
 * resetOperational() — между прогонами: чистит операционные данные смены
 *              (рейсы, паузы, оповещения, обваловки, отчёты, заявки ТО) и
 *              сбрасывает runtime-поля сущностей к подготовленным значениям.
 *              Справочники не трогает.
 *
 * Паттерны зеркалят DatabaseSeeder (MinerObserver flush, ручное создание
 * MiningOrder, ServicePost::createDefaultPosts и т.п.).
 */
class DemoSeeder
{
    /** Демо-таблицы для полного сброса (справочники enum-значений НЕ трогаем). */
    private const WIPE_TABLES = [
        // операционные
        'truck_trips', 'trip_pauses', 'miner_pauses', 'ai_alerts',
        'berm_requests', 'shift_reports', 'truck_planned_tasks',
        // маршрутизация
        'mining_orders', 'miner_dump_distances',
        // качество
        'miner_rock_quality', 'quality_metrics',
        // pivots
        'miner_rock', 'rock_zone',
        // сущности
        'zones', 'dumps', 'trucks', 'truck_models', 'miners', 'rocks', 'mashines',
        // пользователи и инфраструктура
        'users', 'service_posts', 'system_settings', 'orders',
        // системный справочник категорий заявок: пересев демо всегда
        // стартует с пустого справочника → фиксированные позиции (id 1/2/3)
        // от прогона к прогону одинаковые (режим сравнения). Сеется
        // заново сразу после wipeAll — OrderCategorySeeder.
        'categories',
    ];

    /** Операционные таблицы для мягкого сброса (demo:reset). */
    private const OPERATIONAL_TABLES = [
        'truck_trips', 'trip_pauses', 'miner_pauses', 'ai_alerts',
        'berm_requests', 'shift_reports', 'truck_planned_tasks',
    ];

    /** Журнал хронометража + архивы: демо-сброс чистит и их — события
     *  демо-прогонов не должны копиться между запусками (source='demo'
     *  и архивные копии трипов — данные песочницы). Может отсутствовать,
     *  если миграция 2026_12_02_150000 ещё не применена — сброс не падает
     *  (hasTable-guard в цикле truncate). */
    private const JOURNAL_TABLES = [
        'process_events', 'process_events_archive',
        'truck_trips_archive', 'trip_pauses_archive',
        'miner_pauses_archive', 'shift_reports_archive',
    ];

    public function prepare(): array
    {
        // Гарантируем актуальную схему (включая shift_reports) до очистки/засева.
        Artisan::call('migrate', ['--force' => true]);

        $this->wipeAll();

        // Мир карьера (породы/парк/забои/зоны/расстояния/качество) — из
        // database/seeders/data/quarry.json через InfrastructureImporter:
        // та же механика, что для загрузки реального карьера при внедрении
        // (одна честная работа — см. класс). wipe=true: полный пересев демо.
        $importer = new \App\Services\Simulation\InfrastructureImporter('quarry.json');
        $counts   = $importer->import(true);

        $this->seedReferenceData();               // enum-справочники + fe/s для «руда»
        $this->seedLimestoneMetrics();            // CaO/MgO для «известняк»
        $miners = Miner::all();
        $trucks = Truck::all();
        $this->seedMiningOrdersForWorld();
        $this->seedUsers($trucks, $miners);
        $this->seedDemoAccounts();
        $this->seedMashines($trucks, $miners);
        $this->seedServiceInfrastructure();
        $this->seedServiceOrders();
        $this->seedInitialState();

        return [
            'rocks' => $counts['rocks'],
            'miners' => $counts['miners'],
            'dumps' => $counts['dumps'],
            'zones' => $counts['zones'],
            'trucks' => $counts['trucks'],
            'miners_without_distance' => $this->minersWithoutDistance()->all(),
        ];
    }

    /**
     * Забои без записи расстояний до отвалов (miner_dump_distances).
     *
     * Маршрут «забой→отвал» без расстояния рассчитать нельзя: сервис
     * распределения блокирует такие пары (RouteAssignmentService:
     * NO_DISTANCE_DATA), а вкладка «Забои» панели диспетчера помечает
     * их красным бейджем «нет расстояний». После чистого пересева списка
     * быть не должно; непустой — сигнал о неполном quarry.json либо
     * оборудовании, добавленном вручную без расстояний.
     *
     * @return \Illuminate\Support\Collection<int, string>
     */
    public function minersWithoutDistance()
    {
        $names = Miner::whereNotIn('id', MinerDumpDistance::select('miner_id'))
            ->orderBy('id')
            ->pluck('name_miner');

        if ($names->isNotEmpty()) {
            Log::warning('Забои без расстояний до отвалов — исключены из распределения: ' . $names->implode(', '));
        }

        return $names;
    }

    public function resetOperational(): void
    {
        // Artisan::call НЕ бросает исключение при падении миграции — код
        // возврата молча глотался. Провал миграции теперь виден в логе
        // (демо продолжит работать: EventLogger отключает себя, если таблицы
        // журнала нет, — инцидент «все самосвалы в отстое», 2026-12-03).
        $migrateExit = Artisan::call('migrate', ['--force' => true]);
        if ($migrateExit !== 0) {
            Log::error("demo:reset — artisan migrate упал (код {$migrateExit}). Вывод:\n" . Artisan::output());
        }

        Schema::disableForeignKeyConstraints();
        foreach ([...self::OPERATIONAL_TABLES, ...self::JOURNAL_TABLES] as $t) {
            // Журнал/архивы могут отсутствовать (миграция не применена или
            // упала) — пропускаем, а не роняем сброс демо.
            if (!Schema::hasTable($t)) {
                continue;
            }
            DB::table($t)->truncate();
        }
        Schema::enableForeignKeyConstraints();

        // Сброс runtime-полей к подготовленным значениям (топливо — из
        // quarry.json, живой остаток на заправку в течение смены).
        $quarryTrucks = json_decode(
            (string) file_get_contents(database_path('seeders/data/quarry.json')), true
        )['trucks'] ?? [];
        $fuelByNumber = collect($quarryTrucks)->keyBy('code')
            ->map(fn ($t) => $t['fuel_level'] ?? 100);
        foreach (Truck::all() as $truck) {
            $fuel = $fuelByNumber[$truck->number] ?? 100;
            $truck->update([
                'status'             => 'free',
                'fuel_level'         => $fuel,
                'current_load'       => 0,
                'before_breakdown'   => null,
                'pause_started_at'   => null,
                'is_searching_route' => false,
            ]);
        }
        foreach (Miner::all() as $miner) {
            $miner->update(['status' => 'active', 'status_changed_at' => now()]);
        }

        // Источник параметров сброса — quarry.json (та же картина мира, что
        // при prepare): fill_fraction → случайная доля capacity, кратно вертушке.
        $quarry = json_decode(
            (string) file_get_contents(database_path('seeders/data/quarry.json')), true
        )['zones'] ?? [];
        $v = \App\Support\VolumeConverter::vertushkaM3();
        $zoneSpec = collect($quarry)->keyBy('code');

        foreach (Zone::all() as $zone) {
            $row = $zoneSpec[$zone->name_zone] ?? null;
            if ($row) {
                [$fMin, $fMax] = $row['fill_fraction'] ?? [0.25, 0.45];
                $frac = $fMin + mt_rand(0, 10000) / 10000 * max(0, $fMax - $fMin);
                $volume = (int) round($frac * $zone->capacity / $v) * $v;
            } else {
                // Пользовательские зоны без строки в quarry.json не трогаем.
                $volume = $zone->volume;
            }
            $zone->update([
                // Начальный объём зоны — РАНДОМНЫЙ (живой остаток): каждая
                // смена начинается с живым остатком, объём — ключевой
                // показатель для диспетчера (M1 у пола / M2 у потолка).
                'volume'              => $volume,
                'current_accumulated' => null,
                'accumulated_mass_t'  => 0,
                'delivery'            => $row['delivery'] ?? true,
                'capacity'            => $row['capacity_m3'] ?? $zone->capacity,
            ]);
        }
        foreach (Dump::all() as $dump) {
            $dump->update(['delivered_volume' => 0, 'trips_count' => 0]);
        }

        // MiningOrders: освобождаем truck-привязки, активность сохраняем.
        MiningOrder::query()->update(['truck_id' => null, 'zone_id' => null]);

        // Демо-заявки на ТО — материал MaintenancePlannerService.
        $this->seedServiceOrders();

        $this->assignInitialRoutes();
    }

    // ----- подготовка -----

    private function wipeAll(): void
    {
        Schema::disableForeignKeyConstraints();
        foreach (self::WIPE_TABLES as $t) {
            DB::table($t)->truncate();
        }
        Schema::enableForeignKeyConstraints();
    }


    /** Enum-справочники + fe/s для «руда» (идемпотентный ReferenceDataSeeder). */
    private function seedReferenceData(): void
    {
        try {
            Artisan::call('db:seed', ['class' => 'ReferenceDataSeeder', '--force' => true]);
        } catch (\Throwable $e) {
            // Enum-справочники могли быть засеяны ранее — не критично.
        }

        // Системные категории заявок на фиксированных позициях (id 1/2/3):
        // WIPE_TABLES затёр categories — восстанавливаем сразу, чтобы
        // каждый пересев демо-стенда давал одинаковые id (режим сравнения:
        // снимки и логи сопоставимы между прогонами без пересчёта ссылок).
        try {
            Artisan::call('db:seed', ['class' => 'OrderCategorySeeder', '--force' => true]);
        } catch (\Throwable $e) {
            // Не критично: Order::workingCategory() восстановит справочник
            // при первой же заявке.
        }
    }

    private function seedLimestoneMetrics(): void
    {
        $limestone = Rock::where('name_rock', 'известняк')->first();
        $limestoneId = $limestone?->id;
        if (!$limestoneId) {
            return;
        }
        DB::table('rocks')->where('id', $limestoneId)->update(['quality_controlled' => true]);
        foreach (DemoScenario::limestoneMetrics() as $i => $row) {
            DB::table('quality_metrics')->updateOrInsert(
                ['rock_id' => $limestoneId, 'key' => $row['key']],
                [
                    'rock_id'           => $limestoneId,
                    'key'               => $row['key'],
                    'label'             => $row['label'],
                    'direction'         => $row['direction'],
                    'unit'              => $row['unit'] ?? '%',
                    'default_target'    => $row['default_target'],
                    'default_tolerance' => $row['default_tolerance'] ?? 1,
                    'weight'            => $row['weight'] ?? 1.0,
                    'sensitivity'       => 0.5,
                    'dead_zone_pct'     => 0.3,
                    'is_active'         => true,
                    'sort_order'        => $row['sort_order'] ?? $i,
                ]
            );
        }
    }




    private function seedMashines($trucks, $miners): void
    {
        // Тип задаём явно: в mashines лежат ОБА вида техники, и без типа
        // автомобили получали бы экскаваторную комплектацию в заявках.
        // Карточку сразу привязываем к самосвалу/забою: иначе панели при
        // первой заявке создавали бы дубликат («Самосвал А001АА» рядом с А001АА).
        foreach ($trucks as $truck) {
            $mashine = Mashine::firstOrCreate(
                ['number' => $truck->number],
                ['type' => Mashine::TYPE_AUTOMOBILE],
            );
            $truck->update(['mashine_id' => $mashine->id]);
        }

        foreach ($miners as $miner) {
            $mashine = Mashine::firstOrCreate(
                ['number' => $miner->name_miner],
                ['type' => Mashine::TYPE_EXCAVATOR],
            );
            $miner->update(['mashine_id' => $mashine->id]);
        }
    }







    /**
     * Демо-заявки на обслуживание — материал для MaintenancePlannerService:
     * «осмотренные» (критичность и оценка времени уже стоят), статус new.
     * Метка «ДЕМО:» в content — маркер чистки при следующем ресете;
     * заявки, созданные руками, resetOperational не трогает.
     */
    private function seedServiceOrders(): void
    {
        try {
            DB::table('orders')
                ->where('content', 'like', 'ДЕМО:%')
                ->delete();

            $user = \App\Models\User::orderBy('id')->first();
            if (!$user) {
                return;
            }

            $mashineIds = \App\Models\Mashine::orderBy('id')->pluck('id');
            if ($mashineIds->count() < 3) {
                return;
            }

            // Демо-заявки — это «текущие» заявки, уже прошедшие осмотр
            // (критичность + оценка времени + инспектор): по целевому процессу
            // именно в таком виде они являются материалом планировщика ТО
            // (MaintenancePlannerService берёт активные заявки с оценкой).
            // Категория «текущие» — та же, в которую заявки попадают при
            // создании в панелях. Передаём её явно: у orders.category_id
            // дефолт id=1, которого на свежей базе не существует (пустой
            // справочник categories), и без явной категории FK молча роняет
            // вставку — снаружи остаётся только warning «не посеяны».
            // firstOrCreate — идемпотентно, categories не входит в WIPE_TABLES.
            $category = \App\Models\Order::currentCategory();

            // 90 + 45 + 45 = 180 мин = 3.0 ч: зажигает сценарий B (>=3 заявок,
            // >2 ч) — критичная и пара мелких, и окно для ТО при любом перекосе.
            $inspected = [
                [
                    'mashine_id'        => $mashineIds[9],
                    'content'           => 'ДЕМО: трещина на верхней секции стрелы',
                    'status'            => \App\Models\Order::STATUS_NEW,
                    'work_type'         => \App\Models\Order::WORK_MECHANIC,
                    'priority'          => \App\Models\Order::PRIORITY_CRITICAL,
                    'estimated_minutes' => 90,
                ],
                [
                    'mashine_id'        => $mashineIds[1],
                    'content'           => 'ДЕМО: износ тяги рулевой рейки',
                    'status'            => \App\Models\Order::STATUS_NEW,
                    'work_type'         => \App\Models\Order::WORK_TIRE_SERVICE,
                    'priority'          => \App\Models\Order::PRIORITY_MEDIUM,
                    'estimated_minutes' => 45,
                ],
                [
                    'mashine_id'        => $mashineIds[2],
                    'content'           => 'ДЕМО: плановое ТО-0 после капитального ремонта',
                    'status'            => \App\Models\Order::STATUS_NEW,
                    'work_type'         => \App\Models\Order::WORK_TO1,
                    'priority'          => \App\Models\Order::PRIORITY_MEDIUM,
                    'estimated_minutes' => 45,
                ],
            ];

            foreach ($inspected as $fields) {
                \App\Models\Order::create($fields + [
                    'category_id' => $category->id,
                    'user_id_req'  => $user->id,
                    'inspector_id' => $user->id,
                    'inspected_at' => now(),
                ]);
            }
        } catch (\Throwable $e) {
            \Illuminate\Support\Facades\Log::warning(
                'DemoSeeder: демо-заявки не посеяны',
                ['error' => $e->getMessage()]
            );
        }
    }

    /**
     * Маршруты (MiningOrder) по миру из quarry.json: для каждой пары
     * «забой → перегрузка» (miner_dump_distances) — зона этой перегрузки,
     * принимающая текущую породу забоя. Активны, вес 100.
     */
    private function seedMiningOrdersForWorld(): void
    {
        foreach (MinerDumpDistance::with(['miner.currentRock', 'dump'])->get() as $md) {
            $rock = $md->miner?->currentRock;
            if (!$rock) {
                continue;
            }
            $zone = Zone::where('dump_id', $md->dump_id)
                ->whereHas('rocks', fn ($q) => $q->where('rocks.id', $rock->id))
                ->first();
            if (!$zone) {
                continue;
            }
            MiningOrder::firstOrCreate(
                ['miner_id' => $md->miner_id, 'dump_id' => $md->dump_id],
                [
                    'zone_id'     => $zone->id,
                    'rock_id'     => $rock->id,
                    'distance_km' => $md->distance_km,
                    'active'      => true,
                    'weight'      => 100,
                ]
            );
        }
    }

    private function seedUsers($trucks, $miners): void
    {
        $users = [
            ['name' => 'Администратор', 'email' => 'admin@simqa.ru',      'role' => 'admin',      'position' => 'admin'],
            ['name' => 'Диспетчер',     'email' => 'dispatcher@simqa.ru', 'role' => 'operational', 'position' => 'dispatcher'],
            ['name' => 'Мастер',        'email' => 'master@simqa.ru',     'role' => 'operational', 'position' => 'master'],
            ['name' => 'Механик',       'email' => 'mechanic@simqa.ru',   'role' => 'maintenance', 'position' => 'mechanic'],
        ];
        foreach ($users as $u) {
            User::create(array_merge($u, ['password' => Hash::make('12345asdf')]));
        }

        // Водители — по одному на каждый самосвал.
        $i = 1;
        foreach ($trucks as $number => $truck) {
            $driver = User::create([
                'name'     => "Водитель {$number}",
                'email'    => "driver{$i}@simqa.ru",
                'password' => Hash::make('12345asdf'),
                'role'     => 'operational',
                'position' => 'driver',
            ]);
            $truck->update(['driver_id' => $driver->id]);
            $i++;
        }

        // Машинисты — по одному на забой.
        $i = 1;
        foreach ($miners as $name => $miner) {
            User::create([
                'name'     => "Машинист {$name}",
                'email'    => "operator{$i}@simqa.ru",
                'password' => Hash::make('12345asdf'),
                'role'     => 'operational',
                'position' => 'excavator_operator',
            ]);
            $i++;
        }
    }

    /**
     * Демо-аккаунты лендинга (блок 5 — интерактивный стенд): demo_disp/master/
     * service/driver/excavator/admin @simqa.ru, пароль demo12345. prepare() чистит
     * users целиком — поэтому пересоздаём их здесь, иначе вход в демо-панель
     * ломается после demo:prepare. Идемпотентно (updateOrCreate) — безопасно
     * и при db:seed, и при demo:prepare.
     */
    private function seedDemoAccounts(): void
    {
        try {
            Artisan::call('db:seed', ['class' => 'DemoAccountsSeeder', '--force' => true]);
        } catch (\Throwable $e) {
            Log::warning('DemoSeeder: демо-аккаунты лендинга не посеяны', ['error' => $e->getMessage()]);
        }
    }

    private function seedServiceInfrastructure(): void
    {
        ServicePost::createDefaultPosts();
        SystemSetting::setServicePostsSettings([
            'fueling_posts_count'       => 2,
            'maintenance_posts_count'   => 2,
            'tire_service_posts_count'  => 3,
            'to1_interval_hours'        => 250,
            'to2_interval_hours'        => 500,
            'empty_run_coefficient'     => 0.5,
        ]);

        // Демо-конфигурация порогов — через тот же SystemSetting, что и вкладка
        // «Настройки» диспетчера (НЕ функциональный код, только значения для демо):
        //  • порог ожидания на забое = 3 — canAssignToMiner блокирует назначение к
        //    забою, когда waiting_loading ≥ 3 (логика очереди водителей у забоя);
        //  • порог ожидания на зоне = 3 — симметрично для waiting_unloading;
        //  • порог ср. расстояния = 3 км — демо-карьер компактный (плечи 0.9–4.4 км),
        //    при дефолте 5 км AI-аномалия «ср. расстояние > порога» не сработала бы;
        //    с 3 км длинные плечи (ЭКГ-10→#3 4.1, ЭКГ-12→#1 4.4, ЭКГ-8И→#1 3.5,
        //    ЭКГ-5А→#2 3.3) триггерят алерт и демонстрируют AI-функцию в действии.
        SystemSetting::setMinerOverloadThreshold(3);
        SystemSetting::setZoneOverloadThreshold(3);
        SystemSetting::setAvgDistanceThreshold(3.0);
    }

    private function seedInitialState(): void
    {
        $this->assignInitialRoutes();
    }

    private function assignInitialRoutes(): void
    {
        try {
            app(RouteAssignmentService::class)->assignRoutesToAllFree();
        } catch (\Throwable $e) {
            // Назначение маршрутов может падать на пустых данных — логируем и идём дальше.
        }
    }
}