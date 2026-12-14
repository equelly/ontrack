<?php

namespace Database\Seeders;

use App\Models\Rock;
use App\Models\Miner;
use App\Models\Dump;
use App\Models\Zone;
use App\Models\Truck;
use App\Models\TruckModel;
use App\Models\User;
use App\Models\MiningOrder;
use App\Models\MinerDumpDistance;
use App\Models\ServicePost;
use App\Models\SystemSetting;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\Hash;

class DatabaseSeeder extends Seeder
{
    public function run(): void
    {
        // -1. Системные категории заявок — фиксированные id 1/2/3
        // («текущие»/«выполненные»/«отклонено»). Первым шагом — чтобы ни
        // одна параллельная сущность не заняла эти id. На них опирается
        // orders.category_id (DEFAULT 1 + FK) и фильтры панелей.
        $this->call(OrderCategorySeeder::class);

        // 0. Породы — ДО ReferenceDataSeeder.
        // ВАЖНО: ReferenceDataSeeder::seedQualityMetrics() ищет rocks WHERE
        // name_rock='руда' и иначе молча пропускает → quality_metrics для руды
        // не создаётся, подсистема контроля качества тихо отключена.
        // Породы не имеют FK на enum-справочники → безопасно создать их первыми.
        $rocks = collect([
            Rock::create(['name_rock' => 'руда']),
            Rock::create(['name_rock' => 'вскрыша']),
            Rock::create(['name_rock' => 'песчаник']),
            Rock::create(['name_rock' => 'руда_S']),
            Rock::create(['name_rock' => 'руда_ЦПТ']),
        ])->keyBy('name_rock');

        // 1. Заполняем справочники enum-значений (truck_statuses, miner_statuses, etc.)
        // ВАЖНО: должно быть ДО создания miners/dumps/zones/trucks — иначе FK на
        // enum-колонки (status и пр.) не сработает.
        $this->call(ReferenceDataSeeder::class);

        // 2. Отключаем MinerObserver — он создаёт MiningOrder автоматически
        // при Miner::create(), что мешает DatabaseSeeder (duplicate violation).
        // DatabaseSeeder создаст MiningOrder вручную с правильными zone_id, rock_id.
        Miner::flushEventListeners();

        // Забои
        $minerNames = ['ЭКГ-13', 'ЭКГ-15', 'ЭКГ-17', 'ЭКГ-18', 'ЭКГ-19', 'ЭКГ-20', 'ЭКГ-25', 'ЭКГ-31', 'П-449', 'П-450'];
        $miners = collect();
        foreach ($minerNames as $name) {
            $miners->push(Miner::create([
                'name_miner' => $name,
                'capacity_per_trip' => 50.00,
                'status' => 'active'
            ]));
        }

        // Назначаем породы забоям (разделяем экскаваторы по типам работ)
        foreach ($miners as $index => $miner) {
            if ($index < 4) {
                // Первые 4 экскаватора копают только руду
                $miner->rocks()->attach([
                    $rocks['руда']->id,
                    $rocks['руда_S']->id,
                    $rocks['руда_ЦПТ']->id,
                ]);
            } elseif ($index < 8) {
                // Следующие 4 экскаватора — на вскрыше
                $miner->rocks()->attach([$rocks['вскрыша']->id]);
            } else {
                // Остальные копают песчаник
                $miner->rocks()->attach([$rocks['песчаник']->id]);
            }
        }

        // Перегрузки
        $dumps = collect([
            Dump::create(['name_dump' => 'Перегрузка №6', 'delivered_volume' => 0, 'trips_count' => 0]),
            Dump::create(['name_dump' => 'Перегрузка №10', 'delivered_volume' => 0, 'trips_count' => 0]),
        ]);

        // Зоны с ЧЁТКИМ технологическим разделением — ОДНА порода на зону!
        // Нельзя смешивать породы в одной зоне.
        $zones = collect();
        foreach ($dumps as $dump) {
            // Зона 1: Только руда
            $zone1 = Zone::create([
                'dump_id' => $dump->id,
                'name_zone' => "Зона 1",
                'volume' => 0, 'capacity' => 10000, 'delivery' => true, 'ship' => false
            ]);
            $zone1->rocks()->attach([$rocks['руда']->id]);
            $zones->push($zone1);

            // Зона 2: Только руда_S
            $zone2 = Zone::create([
                'dump_id' => $dump->id,
                'name_zone' => "Зона 2",
                'volume' => 0, 'capacity' => 10000, 'delivery' => true, 'ship' => false
            ]);
            $zone2->rocks()->attach([$rocks['руда_S']->id]);
            $zones->push($zone2);

            // Зона 3: Только вскрыша
            $zone3 = Zone::create([
                'dump_id' => $dump->id,
                'name_zone' => "Зона 3",
                'volume' => 0, 'capacity' => 10000, 'delivery' => true, 'ship' => false
            ]);
            $zone3->rocks()->attach([$rocks['вскрыша']->id]);
            $zones->push($zone3);

            // Зона 4: Только песчаник
            $zone4 = Zone::create([
                'dump_id' => $dump->id,
                'name_zone' => "Зона 4",
                'volume' => 0, 'capacity' => 10000, 'delivery' => true, 'ship' => false
            ]);
            $zone4->rocks()->attach([$rocks['песчаник']->id]);
            $zones->push($zone4);

            // Зона 5: Только руда_ЦПТ
            $zone5 = Zone::create([
                'dump_id' => $dump->id,
                'name_zone' => "Зона 5",
                'volume' => 0, 'capacity' => 10000, 'delivery' => true, 'ship' => false
            ]);
            $zone5->rocks()->attach([$rocks['руда_ЦПТ']->id]);
            $zones->push($zone5);
        }


        // Модели самосвалов
        $truckModels = collect([
            TruckModel::create([
                'brand' => 'БелАЗ',
                'model' => '75131',
                'full_name' => 'БелАЗ-75131',
                'fuel_capacity' => 600,
                'fuel_consumption' => 40,
                'load_capacity' => 90
            ]),
            TruckModel::create([
                'brand' => 'БелАЗ',
                'model' => '75303',
                'full_name' => 'БелАЗ-75303',
                'fuel_capacity' => 800,
                'fuel_consumption' => 55,
                'load_capacity' => 136
            ]),
        ]);

        // Самосвалы
        $truckNumbers = ['А001АА', 'А002АВ', 'А003АС', 'А004АЕ', 'А005АН', 'В001ВВ', 'В002ВС', 'В003ВЕ'];
        $trucks = collect();
        foreach ($truckNumbers as $i => $number) {
            $trucks->push(Truck::create([
                'number' => $number,
                'load_capacity' => $i % 2 === 0 ? 90 : 136,
                'truck_model_id' => $truckModels[$i % 2]->id,
                'status' => 'free',
                'fuel_level' => 100,
                // Пробег и мото-часы (начальные значения для тестирования)
                'mileage' => rand(1000, 5000),
                'mileage_since_fuel' => rand(100, 800),
                'moto_minutes' => rand(6000, 30000), // 100-500 мото-часов
                'moto_minutes_since_to' => rand(6000, 15000), // 100-250 мото-часов с последнего ТО
                'last_to_type' => $i % 2 === 0 ? 'TO-1' : 'TO-2',
            ]));
        }

        // Маршруты (mining_orders) — Логичное распределение
        foreach ($miners as $miner) {
            // 1. Выбираем ОДНУ случайную породу, которую СЕЙЧАС копает этот экскаватор
            $currentRock = $miner->rocks->random();

            // 1.5. Устанавливаем current_rock_id для забоя (нужно для RouteAssignmentService)
            $miner->update(['current_rock_id' => $currentRock->id]);

            // 2. Выбираем перегрузку, на которой есть зона с подходящей породой
            $dump = $dumps->random();

            // 3. Находим зону СТРОГО на выбранной перегрузке, которая принимает породу забоя
            // ВАЖНО: порода зоны должна совпадать с породой забоя!
            $zone = Zone::where('dump_id', $dump->id)
                ->where('delivery', true)
                ->whereHas('rocks', function ($q) use ($currentRock) {
                    $q->where('rocks.id', $currentRock->id);
                })
                ->inRandomOrder()
                ->first();

            // Если на этой перегрузке нет зоны с подходящей породой — пробуем другую
            if (!$zone) {
                foreach ($dumps as $altDump) {
                    $zone = Zone::where('dump_id', $altDump->id)
                        ->where('delivery', true)
                        ->whereHas('rocks', function ($q) use ($currentRock) {
                            $q->where('rocks.id', $currentRock->id);
                        })
                        ->inRandomOrder()
                        ->first();
                    if ($zone) {
                        $dump = $altDump;
                        break;
                    }
                }
            }

            if ($zone) {
                $distance = rand(10, 60) / 10;

                // Создаём запись расстояния забой→отвал (mining_orders требует это)
                MinerDumpDistance::firstOrCreate(
                    ['miner_id' => $miner->id, 'dump_id' => $dump->id],
                    ['distance_km' => $distance]
                );

                // MiningOrder — MinerObserver уже создаёт маршруты при Miner::create().
                // Используем try/catch + update — надёжнее чем updateOrCreate на PostgreSQL
                // (Observer может создать в savepoint, updateOrCreate не видит).
                $order = MiningOrder::where('miner_id', $miner->id)
                    ->where('dump_id', $dump->id)
                    ->first();

                if ($order) {
                    // Observer уже создал — обновляем с правильными данными
                    $order->update([
                        'zone_id'     => $zone->id,
                        'rock_id'     => $currentRock->id,
                        'distance_km' => $distance,
                        'active'      => true
                    ]);
                } else {
                    // Не найден — создаём
                    MiningOrder::create([
                        'miner_id'    => $miner->id,
                        'dump_id'     => $dump->id,
                        'zone_id'     => $zone->id,
                        'rock_id'     => $currentRock->id,
                        'distance_km' => $distance,
                        'active'      => true
                    ]);
                }
            }
        }


        // Пользователи
        User::create([
            'name' => 'Администратор',
            'email' => 'admin@simqa.ru',
            'password' => Hash::make('12345asdf'),
            'role' => 'admin',
            'position' => 'admin'
        ]);

        User::create([
            'name' => 'Диспетчер',
            'email' => 'dispatcher@simqa.ru',
            'password' => Hash::make('12345asdf'),
            'role' => 'operational',
            'position' => 'dispatcher'
        ]);

        // Водители
        for ($i = 0; $i < 4; $i++) {
            $user = User::create([
                'name' => "Водитель {$trucks[$i]->number}",
                'email' => "driver" . ($i + 1) . "@simqa.ru",
                'password' => Hash::make('12345asdf'),
                'role' => 'operational',
                'position' => 'driver'
            ]);
            $trucks[$i]->update(['driver_id' => $user->id]);
        }

        // Машинисты
        for ($i = 0; $i < 3; $i++) {
            User::create([
                'name' => "Машинист {$miners[$i]->name_miner}",
                'email' => "operator" . ($i + 1) . "@simqa.ru",
                'password' => Hash::make('12345asdf'),
                'role' => 'operational',
                'position' => 'excavator_operator'
            ]);
        }

        // Мастер
        User::create([
            'name' => 'Мастер',
            'email' => 'master@simqa.ru',
            'password' => Hash::make('12345asdf'),
            'role' => 'operational',
            'position' => 'master'
        ]);

        // Механик
        User::create([
            'name' => 'Механик',
            'email' => 'mechanic@simqa.ru',
            'password' => Hash::make('12345asdf'),
            'role' => 'maintenance',
            'position' => 'mechanic'
        ]);

        // Электрик
        User::create([
            'name' => 'Электрик',
            'email' => 'electric@simqa.ru',
            'password' => Hash::make('12345asdf'),
            'role' => 'maintenance',
            'position' => 'electric'
        ]);

        // Диспетчер по обслуживанию
        User::create([
            'name' => 'Диспетчер ТО',
            'email' => 'maint_dispatcher@simqa.ru',
            'password' => Hash::make('12345asdf'),
            'role' => 'maintenance',
            'position' => 'maintenance_dispatcher'
        ]);

        // Сервисные посты
        ServicePost::createDefaultPosts();

        // Настройки системы (пороги, количество постов)
        SystemSetting::setServicePostsSettings([
            'fueling_posts_count' => 2,
            'maintenance_posts_count' => 2,
            'tire_service_posts_count' => 3,
            'to1_interval_hours' => 250,
            'to2_interval_hours' => 500,
            'empty_run_coefficient' => 0.5,
        ]);

        // Демо-аккаунты для лендинга (блок 5): demo_disp/master/service/driver/excavator
        // Отдельный сидер — можно перезапускать независимо:
        //   php artisan db:seed --class=DemoAccountsSeeder
        $this->call(DemoAccountsSeeder::class);
    }
}