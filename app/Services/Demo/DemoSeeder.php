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

        // MinerObserver создаёт MiningOrder при Miner::create — мешает ручному засеву.
        // MinerDumpDistanceObserver — то же при создании дистанций (seedDistances):
        // его заявки (active=false, zone_id/rock_id=null) перехватывают firstOrCreate
        // в seedMiningOrders, и сценарные значения (active/зона/порода) молча не
        // применяются. Чистим оба обсервера на время засева — в runtime они работают.
        Miner::flushEventListeners();
        MinerDumpDistance::flushEventListeners();

        $rocks  = $this->seedRocks();
        $this->seedReferenceData();               // enum-справочники + fe/s для «руда»
        $this->seedLimestoneMetrics($rocks);      // CaO/MgO для «известняк»
        $models = $this->seedTruckModels();
        $trucks = $this->seedTrucks($models);
        $miners = $this->seedMiners($rocks);
        $this->seedMinerRockQuality($miners, $rocks);
        $dumps  = $this->seedDumps();
        $zones  = $this->seedZones($dumps, $rocks);
        $this->seedZoneTargets($zones);
        $this->seedDistances($miners, $dumps);
        $this->seedMiningOrders($miners, $dumps, $zones, $rocks);
        $this->seedUsers($trucks, $miners);
        $this->seedDemoAccounts();
        $this->seedMashines($trucks, $miners);
        $this->seedServiceInfrastructure();
        $this->seedServiceOrders();
        $this->seedInitialState();

        return [
            'rocks' => $rocks->count(),
            'miners' => $miners->count(),
            'dumps' => $dumps->count(),
            'zones' => $zones->count(),
            'trucks' => $trucks->count(),
        ];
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

        // Сброс runtime-полей к подготовленным значениям.
        $scenarioFuel = collect(DemoScenario::trucks())->keyBy('number');
        foreach (Truck::all() as $truck) {
            $fuel = $scenarioFuel[$truck->number]['fuel'] ?? 100;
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

        $scenarioDelivery = collect(DemoScenario::zones())->keyBy('name');
        foreach (Zone::all() as $zone) {
            $row = $scenarioDelivery[$zone->name_zone] ?? null;
            $zone->update([
                // Начальный объём зоны — РАНДОМНЫЙ (DemoScenario::zones
                // теперь отдаёт случайные доли capacity, а не 0): каждая
                // смена начинается с живым остатком, объём — ключевой
                // показатель для диспетчера (M1 у пола / M2 у потолка).
                'volume'              => $row['volume'] ?? 0,
                'current_accumulated' => null,
                'accumulated_mass_t'  => 0,
                'delivery'            => $row['delivery'] ?? true,
                // Демо-зоны: capacity теперь в м³ (сценарий). Старые базы,
                // посеянные до унификации единиц, имеют capacity=60 «поездов» —
                // ре-сид приводит их к 22 800 м³. Пользовательские зоны без
                // сценарной строки не трогаем (их capacity уже в м³).
                'capacity'            => $row['capacity'] ?? $zone->capacity,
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

    private function seedRocks()
    {
        $rocks = collect();
        foreach (DemoScenario::rocks() as $r) {
            $rocks->push(Rock::create([
                'name_rock'          => $r['name'],
                'quality_controlled' => $r['quality_controlled'],
                'density'            => $r['density'] ?? null,
            ]));
        }
        return $rocks->keyBy('name_rock');
    }

    /** Enum-справочники + fe/s для «руда» (идемпотентный ReferenceDataSeeder). */
    private function seedReferenceData(): void
    {
        try {
            Artisan::call('db:seed', ['class' => 'ReferenceDataSeeder', '--force' => true]);
        } catch (\Throwable $e) {
            // Enum-справочники могли быть засеяны ранее — не критично.
        }
    }

    private function seedLimestoneMetrics($rocks): void
    {
        $limestoneId = $rocks['известняк']->id ?? null;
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

    private function seedTruckModels()
    {
        $models = collect();
        foreach (DemoScenario::truckModels() as $m) {
            $models->push(TruckModel::create($m));
        }
        return $models;
    }

    private function seedTrucks($models)
    {
        $trucks = collect();
        foreach (DemoScenario::trucks() as $t) {
            $trucks->push(Truck::create([
                'number'             => $t['number'],
                'load_capacity'      => $t['load_capacity'],
                'truck_model_id'     => $models[$t['model']]->id,
                'status'             => 'free',
                'fuel_level'         => $t['fuel'],
                'mileage'            => rand(1000, 5000),
                'mileage_since_fuel' => rand(100, 800),
                'moto_minutes'       => rand(6000, 30000),
                'moto_minutes_since_to' => rand(6000, 15000),
                'last_to_type'       => $t['load_capacity'] >= 136 ? 'TO-2' : 'TO-1',
            ]));
        }
        return $trucks->keyBy('number');
    }

    private function seedMiners($rocks)
    {
        $miners = collect();
        foreach (DemoScenario::miners() as $m) {
            $rock = $rocks[$m['rock']];
            $miner = Miner::create([
                'name_miner'         => $m['name'],
                'capacity_per_trip'  => $m['capacity_per_trip'],
                'target_load_time'   => $m['target_load_time'],
                'current_rock_id'    => $rock->id,
                'status'             => 'active',
            ]);
            $miner->rocks()->attach([$rock->id]);
            $miners->push($miner);
        }
        return $miners->keyBy('name_miner');
    }

    private function seedMashines($trucks, $miners): void
    {
        foreach ($trucks as $truck) {
            Mashine::firstOrCreate(['number' => $truck->number]);
        }

        foreach ($miners as $miner) {
            Mashine::firstOrCreate(['number' => $miner->name_miner]);
        }
    }


    private function seedMinerRockQuality($miners, $rocks): void
    {
        foreach (DemoScenario::minerRockQuality() as $minerIdx => $params) {
            $miner = $miners->values()[$minerIdx] ?? null;
            $rockName = DemoScenario::miners()[$minerIdx]['rock'] ?? null;
            if (!$miner || !$rockName) {
                continue;
            }
            $rock = $rocks[$rockName] ?? null;
            if (!$rock) {
                continue;
            }
            MinerRockQuality::updateOrCreate(
                ['miner_id' => $miner->id, 'rock_id' => $rock->id],
                ['quality_params' => $params]
            );
        }
    }

    private function seedDumps()
    {
        $dumps = collect();
        foreach (DemoScenario::dumps() as $name) {
            $dumps->push(Dump::create([
                'name_dump'        => $name,
                'delivered_volume' => 0,
                'trips_count'      => 0,
            ]));
        }
        return $dumps;
    }

    private function seedZones($dumps, $rocks)
    {
        $zones = collect();
        foreach (DemoScenario::zones() as $z) {
            $zone = Zone::create([
                'dump_id'  => $dumps[$z['dump']]->id,
                'name_zone'=> $z['name'],
                'volume'   => $z['volume'],
                'capacity' => $z['capacity'],
                'delivery' => $z['delivery'],
                'ship'     => false,
            ]);
            $zone->rocks()->attach([$rocks[$z['rock']]->id]);
            $zones->push($zone);
        }
        return $zones->keyBy('name_zone');
    }

    private function seedZoneTargets($zones): void
    {
        foreach (DemoScenario::zoneTargetQuality() as $zoneName => $targets) {
            $zone = $zones[$zoneName] ?? null;
            if ($zone) {
                $zone->update(['target_quality' => $targets]);
            }
        }
    }

    private function seedDistances($miners, $dumps): void
    {
        $minerList = $miners->values();
        foreach (DemoScenario::distances() as $mi => $row) {
            $miner = $minerList[$mi] ?? null;
            if (!$miner) {
                continue;
            }
            foreach ($row as $di => $km) {
                MinerDumpDistance::firstOrCreate(
                    ['miner_id' => $miner->id, 'dump_id' => $dumps[$di]->id],
                    ['distance_km' => $km]
                );
            }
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

    private function seedMiningOrders($miners, $dumps, $zones, $rocks): void
    {
        $minerList = $miners->values();
        foreach (DemoScenario::miners() as $mi => $mdef) {
            $miner = $minerList[$mi];
            $rock = $rocks[$mdef['rock']];
            foreach (DemoScenario::distances()[$mi] as $di => $km) {
                // Зона на этой перегрузке, принимающая породу забоя.
                $zone = $zones->first(fn ($z) => $z->dump_id === $dumps[$di]->id
                    && $z->rocks->pluck('id')->contains($rock->id));
                if (!$zone) {
                    continue;
                }
                MiningOrder::firstOrCreate(
                    ['miner_id' => $miner->id, 'dump_id' => $dumps[$di]->id],
                    [
                        'zone_id'     => $zone->id,
                        'rock_id'     => $rock->id,
                        'distance_km' => $km,
                        'active'      => true,
                        'weight'      => 100,
                    ]
                );
            }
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