<?php

namespace App\Livewire\Traits\Dispatcher;

use App\Events\ShiftReset;
use App\Models\Truck;
use App\Models\Rock;
use App\Models\SystemSetting;
use App\Models\ServicePost;
use App\Models\TruckPlannedTask;
use App\Models\TruckTrip;
use App\Models\TripPause;
use App\Models\MinerPause;
use App\Models\ShiftReport;
use App\Enums\Service\ServicePostType;
use App\Enums\Truck\TruckPlannedTaskType;
use App\Services\ServiceSchedulingService;
use App\Services\EventLogger;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;

trait WithSettings
{
    /**
     * Справочник пород — кешируется на 1 час (почти не меняется).
     */
    public function getRocksProperty()
    {
        return \Illuminate\Support\Facades\Cache::remember('dispatcher.rocks', 3600, function () {
            return Rock::all();
        });
    }

    public function loadThresholds(): void
    {
        $thresholds = SystemSetting::getOverloadThresholds();
        $this->minerThreshold = $thresholds['miner_threshold'];
        $this->zoneThreshold = $thresholds['zone_threshold'];
    }

    /**
     * Автосохранение при изменении ползунка забоя
     */
    public function updatedMinerThreshold(int $value): void
    {
        $this->saveMinerThreshold($value);
    }

    /**
     * Сохранить порог забоя
     */
    private function saveMinerThreshold(int $value): void
    {
        if ($value < 1 || $value > 20) {
            $this->dispatch('notify', ['type' => 'error', 'message' => 'Порог должен быть от 1 до 20']);
            return;
        }

        SystemSetting::setMinerOverloadThreshold($value);

        $this->dispatch('notify', [
            'type' => 'success',
            'message' => "Порог забоя установлен: {$value}",
        ]);
    }

    /**
     * Автосохранение при изменении ползунка зоны
     */
    public function updatedZoneThreshold(int $value): void
    {
        $this->saveZoneThreshold($value);
    }

    /**
     * Сохранить пороги ожидания (забой + зона) — кнопкой из UI.
     * Заменяет прежнее автосохранение через wire:model.live.
     */
    public function saveThresholds(): void
    {
        if ($this->minerThreshold < 1 || $this->minerThreshold > 20) {
            $this->dispatch('notify', ['type' => 'error', 'message' => 'Порог ожидания на забое: от 1 до 20']);
            return;
        }
        if ($this->zoneThreshold < 1 || $this->zoneThreshold > 20) {
            $this->dispatch('notify', ['type' => 'error', 'message' => 'Порог ожидания в зоне: от 1 до 20']);
            return;
        }

        SystemSetting::setMinerOverloadThreshold($this->minerThreshold);
        SystemSetting::setZoneOverloadThreshold($this->zoneThreshold);

        $this->dispatch('notify', [
            'type' => 'success',
            'message' => "Пороги перегруженности сохранены: забой {$this->minerThreshold}, зона {$this->zoneThreshold}",
        ]);
    }

    /**
     * Сохранить порог среднего расстояния перевозки — кнопкой из UI.
     * Шаг до сотых (0.01).
     */
    public function saveAvgDistanceThreshold(): void
    {
        if ($this->avgDistanceThreshold < 0.01 || $this->avgDistanceThreshold > 50.0) {
            $this->dispatch('notify', ['type' => 'error', 'message' => 'Порог среднего расстояния: от 0.01 до 50 км']);
            return;
        }

        SystemSetting::setAvgDistanceThreshold($this->avgDistanceThreshold);

        $this->dispatch('notify', [
            'type' => 'success',
            'message' => "Порог среднего расстояния установлен: {$this->avgDistanceThreshold} км",
        ]);
    }

    // ==========================================
    // УСРЕДНЕНИЕ ГРУЗОПОТОКОВ ПО КАЧЕСТВУ (K_q)
    // ==========================================

    /**
     * Загрузить регуляторы качества в панель (mount + после сохранения).
     */
    public function loadQualityAveragingSettings(): void
    {
        $this->qualityAveragingEnabled = SystemSetting::isQualityAveragingEnabled();
        $this->kqDeadzoneFraction = SystemSetting::getKqDeadzoneFraction();
    }

    /**
     * Тумблер «усреднение грузопотоков по качеству» — вкл/выкл K_q в весе WRR.
     *
     * Выключено → система распределяет только по расстоянию/свободному объёму
     * (контрольный режим «без усреднения»); включено → вес маршрута
     * корректируется качеством породы (зелёные бейджи weight_source=system).
     */
    public function toggleQualityAveraging(): void
    {
        $was = SystemSetting::isQualityAveragingEnabled();
        SystemSetting::setQualityAveragingEnabled(!$was);
        $this->loadQualityAveragingSettings();

        // Хронометраж: диспетчер переключил режим распределения.
        EventLogger::log(
            entityType: 'reference',
            entityId: null,
            action: 'quality_averaging_toggled',
            oldValue: $was ? 'вкл' : 'выкл',
            newValue: !$was ? 'вкл' : 'выкл',
            entityLabel: 'Усреднение грузопотоков по качеству',
        );

        $this->dispatch('notify', [
            'type' => 'success',
            'message' => !$was
                ? 'Усреднение по качеству включено: вес маршрута корректируется по балансу Fe/S зоны'
                : 'Усреднение по качеству выключено: распределение только по расстоянию и объёму',
        ]);
    }

    /**
     * Сохранить буферную величину K_q (мёртвую зону) — кнопкой из UI.
     *
     * Пустое поле = «по метрикам»: каждая метрика берёт свой dead_zone_pct
     * (настройка «Породы и качество» в админке). Число 0–1 — глобальный
     * буфер: пока накопленное качество зоны в пределах буфера от цели,
     * вес маршрута не корректируется (K_q = 1).
     */
    public function saveKqDeadzone(): void
    {
        if ($this->kqDeadzoneFraction !== null
            && ($this->kqDeadzoneFraction < 0 || $this->kqDeadzoneFraction > 1)) {
            $this->dispatch('notify', ['type' => 'error', 'message' => 'Буфер K_q: доля от 0 до 1 (например, 0.30 = 30% коридора)']);
            return;
        }

        $old = SystemSetting::getKqDeadzoneFraction();
        SystemSetting::setKqDeadzoneFraction($this->kqDeadzoneFraction);
        $this->loadQualityAveragingSettings();

        // Хронометраж: диспетчер изменил буфер мёртвой зоны K_q.
        EventLogger::log(
            entityType: 'reference',
            entityId: null,
            action: 'kq_deadzone_updated',
            oldValue: $old === null ? 'по метрикам' : sprintf('%.2f', $old),
            newValue: $this->kqDeadzoneFraction === null ? 'по метрикам' : sprintf('%.2f', $this->kqDeadzoneFraction),
            entityLabel: 'Буфер усреднения по качеству',
        );

        $this->dispatch('notify', [
            'type' => 'success',
            'message' => $this->kqDeadzoneFraction === null
                ? 'Буфер K_q: по метрикам (per-metric из справочника качества)'
                : sprintf('Буфер K_q установлен: %.0f%% коридора', $this->kqDeadzoneFraction * 100),
        ]);
    }

    /**
     * Сохранить порог зоны
     */
    private function saveZoneThreshold(int $value): void
    {
        if ($value < 1 || $value > 20) {
            $this->dispatch('notify', ['type' => 'error', 'message' => 'Порог должен быть от 1 до 20']);
            return;
        }

        SystemSetting::setZoneOverloadThreshold($value);

        $this->dispatch('notify', [
            'type' => 'success',
            'message' => "Порог зоны установлен: {$value}",
        ]);
    }

    /**
     * Загрузить настройки сервисных постов
     */
    public function loadServicePostSettings(): void
    {
        $settings = SystemSetting::getServicePostsSettings();
        $this->fuelingPostsCount = $settings['fueling_posts_count'];
        $this->maintenancePostsCount = $settings['maintenance_posts_count'];
        $this->tireServicePostsCount = $settings['tire_service_posts_count'];
        $this->to1IntervalHours = $settings['to1_interval_hours'];
        $this->to2IntervalHours = $settings['to2_interval_hours'];
        $this->emptyRunCoefficient = $settings['empty_run_coefficient'];
    }

    /**
     * Получить статус сервисных постов
     */
    public function getServicePostsStatusProperty(): array
    {
        $posts = ServicePost::with('currentTruck')->get();

        $result = [
            'fueling' => [],
            'maintenance' => [],
            'tire_service' => [],
        ];

        foreach ($posts as $post) {
            $result[$post->type->value][] = [
                'id' => $post->id,
                'name' => $post->name,
                'is_occupied' => $post->is_occupied,
                'truck' => $post->currentTruck?->number,
                'minutes_until_free' => $post->getMinutesUntilFree(),
            ];
        }

        return $result;
    }

    /**
     * Получить очередь на обслуживание
     */
    public function getServiceQueueProperty(): array
    {
        $tasks = TruckPlannedTask::with('truck')
            ->where('completed', false)
            ->orderBy('queue_position')
            ->get();

        $result = [
            'fueling' => [],
            'maintenance' => [],
            'tire_inflation' => [],
            'wheel_tightening' => [],
        ];

        foreach ($tasks as $task) {
            if (!isset($result[$task->task_type->value])) {
                continue;
            }

            $result[$task->task_type->value][] = [
                'id' => $task->id,
                'truck' => $task->truck?->number,
                'position' => $task->queue_position,
                'started_at' => $task->started_at?->format('H:i'),
                'duration' => $task->getDuration(),
                'to_type' => $task->to_type,
            ];
        }

        return $result;
    }

    /**
     * Автосохранение количества постов заправки
     */
    public function updatedFuelingPostsCount(int $value): void
    {
        $this->saveServicePostCount('fueling', $value);
    }

    /**
     * Автосохранение количества постов ТО
     */
    public function updatedMaintenancePostsCount(int $value): void
    {
        $this->saveServicePostCount('maintenance', $value);
    }

    /**
     * Автосохранение количества постов шиномонтажа
     */
    public function updatedTireServicePostsCount(int $value): void
    {
        $this->saveServicePostCount('tire_service', $value);
    }

    /**
     * Сохранить количество постов
     */
    private function saveServicePostCount(string $type, int $value): void
    {
        if ($value < 1 || $value > 10) {
            $this->dispatch('notify', ['type' => 'error', 'message' => 'Количество постов должно быть от 1 до 10']);
            return;
        }

        // Старое число постов — для журнала (до записи новой настройки).
        $oldCount = match($type) {
            'fueling' => SystemSetting::getFuelingPostsCount(),
            'maintenance' => SystemSetting::getMaintenancePostsCount(),
            'tire_service' => SystemSetting::getTireServicePostsCount(),
        };

        match($type) {
            'fueling' => SystemSetting::setFuelingPostsCount($value),
            'maintenance' => SystemSetting::setMaintenancePostsCount($value),
            'tire_service' => SystemSetting::setTireServicePostsCount($value),
        };

        // Хронометраж: диспетчер/мастер изменил число постов обслуживания.
        EventLogger::log(
            entityType: 'reference',
            entityId: null,
            action: 'service_posts_updated',
            oldValue: $type . ': ' . $oldCount,
            newValue: $type . ': ' . $value,
            entityLabel: 'Посты обслуживания',
        );

        // Синхронизируем посты в базе
        $this->syncServicePosts();

        $this->dispatch('notify', [
            'type' => 'success',
            'message' => "Количество постов обновлено: {$value}",
        ]);
    }

    /**
     * Синхронизировать посты в базе с настройками
     */
    private function syncServicePosts(): void
    {
        // Убедимся что количество постов соответствует настройкам
        $types = [
            'fueling' => ['type' => ServicePostType::Fueling, 'count' => $this->fuelingPostsCount],
            'maintenance' => ['type' => ServicePostType::Maintenance, 'count' => $this->maintenancePostsCount],
            'tire_service' => ['type' => ServicePostType::TireService, 'count' => $this->tireServicePostsCount],
        ];

        foreach ($types as $data) {
            $existing = ServicePost::ofType($data['type'])->count();
            $needed = $data['count'];

            if ($existing < $needed) {
                // Добавляем недостающие посты
                for ($i = $existing + 1; $i <= $needed; $i++) {
                    ServicePost::create([
                        'type' => $data['type'],
                        'name' => match($data['type']) {
                            ServicePostType::Fueling => "Заправка {$i}",
                            ServicePostType::Maintenance => "ТО {$i}",
                            ServicePostType::TireService => "Шиномонтаж {$i}",
                        },
                    ]);
                }
            }
        }
    }

    /**
     * Отправить грузовик на обслуживание
     */
    public function sendToService(int $truckId, string $taskType, ?string $toType = null): void
    {
        $truck = Truck::find($truckId);
        if (!$truck) {
            $this->dispatch('notify', ['type' => 'error', 'message' => 'Грузовик не найден']);
            return;
        }

        $service = app(ServiceSchedulingService::class);
        $taskTypeEnum = TruckPlannedTaskType::from($taskType);
        $task = $service->createTask($truck, $taskTypeEnum, $toType);

        // Если есть свободный пост - сразу начинаем
        if ($service->hasFreePost($taskTypeEnum)) {
            $service->startService($task);
        }

        $this->loadData();
        $this->dispatch('notify', [
            'type' => 'success',
            'message' => "Грузовик {$truck->number} отправлен на {$task->getTypeLabel()}",
        ]);
    }

    /**
     * Завершить обслуживание.
     *
     * После завершения ТО статус грузовика меняется в БД на STATUS_FREE,
     * а ServiceSchedulingService::completeService() бродкастит
     * DispatcherNotification на канал 'dispatcher'. Существующий JS-слушатель
     * Echo.channel('dispatcher').listen('.truck-updated') ловит событие и
     * дёргает refresh-dispatcher-data → loadData() → статус самосвала
     * обновляется в реальном времени во вкладке «Самосвалы» у всех
     * открытых панелей диспетчера.
     */
    public function completeServiceTask(int $taskId): void
    {
        $task = TruckPlannedTask::find($taskId);
        if (!$task) {
            $this->dispatch('notify', ['type' => 'error', 'message' => 'Задача не найдена']);
            return;
        }

        $service = app(ServiceSchedulingService::class);
        $service->completeService($task);

        $this->loadData();
        $this->dispatch('notify', [
            'type' => 'success',
            'message' => "Обслуживание завершено",
        ]);
    }

    /**
     * Отменить задачу из очереди
     */
    public function cancelServiceTask(int $taskId): void
    {
        $task = TruckPlannedTask::find($taskId);
        if (!$task) {
            $this->dispatch('notify', ['type' => 'error', 'message' => 'Задача не найдена']);
            return;
        }

        $service = app(ServiceSchedulingService::class);
        $service->cancelTask($task);

        $this->loadData();
        $this->dispatch('notify', [
            'type' => 'info',
            'message' => "Задача отменена",
        ]);
    }

    // =========================================
    // ПЛАНИРОВАНИЕ ОБСЛУЖИВАНИЯ НА СМЕНУ
    // =========================================

    /**
     * Запустить планирование обслуживания на смену
     */
    public function runShiftPlanning(): void
    {
        try {
            // Начало новой смены — сбросить ЗАКРЫТУЮ аналитику прошлой смены
            // (завершённые рейсы/простои, отчёты), чтобы графики/KPI начинались
            // с чистого листа. Живой процесс (незавершённые рейсы, статусы
            // грузовиков/забоев) НЕ трогаем — он продолжается в новой смене.
            // Планирование (mining_orders) и справочники не трогаем.
            // resetShiftAnalytics() broadcast'ит ShiftReset → master + графики
            // сбросятся без F5.
            $this->resetShiftAnalytics();

            $result = $this->planningService->planShift();

            $this->loadData();

            $message = "Запланировано: {$result['planned']} задач";
            if ($result['queued'] > 0) {
                $message .= ", в очереди: {$result['queued']}";
            }

            // Живые рейсы пережили смену — диспетчер должен видеть, сколько
            // самосвалов сейчас в пути/на погрузке и новых назначений не ждёт.
            $activeTrips = TruckTrip::whereNull('completed_at')->count();
            if ($activeTrips > 0) {
                $message .= ", продолжают рейс: {$activeTrips}";
            }

            // Хронометраж: кто запланировал смену и что из этого вышло
            // (задачи/очередь/живые рейсы, аналитика в архив — отдельным
            // событием внутри resetShiftAnalytics).
            EventLogger::log(
                entityType: 'shift',
                entityId: null,
                action: 'planned',
                newValue: "задач: {$result['planned']}, в очереди: {$result['queued']}, живых рейсов: {$activeTrips}",
                entityLabel: 'Планирование смены',
            );

            $this->dispatch('notify', [
                'type' => 'success',
                'message' => $message,
            ]);

        } catch (\Exception $e) {
            Log::error('Shift planning error', ['error' => $e->getMessage()]);
            $this->dispatch('notify', [
                'type' => 'error',
                'message' => 'Ошибка планирования: ' . $e->getMessage(),
            ]);
        }
    }

    /**
     * Сброс АНАЛИТИКИ прошлой смены (НЕ демо): переносит завершённые рейсы,
     * закрытые паузы и отчёты в АРХИВ-таблицы и удаляет их из рабочих.
     * Живой процесс НЕ трогает.
     *
     * Привязан к «Планировать смену» (runShiftPlanning). Реальность, не игра:
     * смена сменилась, а самосвал физически едет с породой, экскаватор грузит,
     * кто-то стоит в поломке/ТО. Незавершённые рейсы (completed_at IS NULL)
     * и ОТКРЫТЫЕ паузы (ended_at IS NULL) принадлежат новой смене — их закроет
     * владелец статуса (водитель/экскаваторщик; диспетчер — только force,
     * например при сбое связи). Раньше здесь удалялись ВСЕ truck_trips →
     * «Едет к забою» без маршрута и намертво зависшая кнопка «Получить
     * маршрут» (она видна только в free/completed).
     *
     * Что уносим в архив (закрытая аналитика прошлой смены, хранится вечно):
     *   - truck_trips с completed_at ≠ null → truck_trips_archive
     *     (+ их trip_pauses → trip_pauses_archive);
     *   - miner_pauses с ended_at ≠ null → miner_pauses_archive;
     *   - shift_reports → shift_reports_archive.
     * Архив-таблицы — копии без FK: журнал хронометража не имеет права
     * каскадно теряться при удалении справочников. KPI/графики считаются по
     * рабочим таблицам и после переноса видят «чистый лист» — как раньше.
     *
     * Что сохраняем (операционное состояние):
     *   - незавершённые рейсы и их паузы — продолжаются в новой смене;
     *   - открытые простои забоев — забой реально стоит;
     *   - статусы грузовиков/забоев, planned_tasks, ai_alerts, berm_requests.
     *
     * Всё в одной DB::transaction: либо архив+чистка целиком, либо ничего.
     * Архив-таблицы могут отсутствовать (миграция 2026_12_02_150000 не
     * применена/упала) — тогда без архива, просто чистим рабочие таблицы:
     * кнопка «Планировать смену» не имеет права падать на half-migrated БД.
     * broadcast ShiftReset → master + другие dispatcher инстансы сбросят
     * графики без F5; своя панель обновится через loadData() в
     * runShiftPlanning + analytics-refreshed event.
     */
    public function resetShiftAnalytics(): void
    {
        $archiveReady = Schema::hasTable('truck_trips_archive')
            && Schema::hasTable('trip_pauses_archive')
            && Schema::hasTable('miner_pauses_archive')
            && Schema::hasTable('shift_reports_archive');

        if (!$archiveReady) {
            Log::warning('resetShiftAnalytics: архив-таблицы хронометража отсутствуют — '
                . 'чистка без архивирования (примените миграцию 2026_12_02_150000)');
        }

        $stats = DB::transaction(function () use ($archiveReady) {
            $now = now();

            // Счётчики — ДО переноса (для события хронометража).
            $stats = [
                'trips'        => TruckTrip::whereNotNull('completed_at')->count(),
                'trip_pauses'  => TripPause::whereIn(
                    'truck_trip_id',
                    TruckTrip::whereNotNull('completed_at')->select('id')
                )->count(),
                'miner_pauses' => MinerPause::whereNotNull('ended_at')->count(),
                'reports'      => ShiftReport::count(),
            ];

            // 1-4. Перенос в архив — только если архив-таблицы есть.
            //      type — Postgres enum, в архиве varchar → CAST(... AS text);
            //      quality_snapshot json → jsonb.
            if ($archiveReady) {
                // Паузы завершённых рейсов → архив (до рейсов: ссылаются на них).
                DB::statement("
                    INSERT INTO trip_pauses_archive
                        (source_id, truck_trip_id, truck_id, type, reason, notes,
                         started_at, ended_at, duration_seconds, archived_at)
                    SELECT id, truck_trip_id, truck_id, CAST(type AS text), reason, notes,
                           started_at, ended_at, duration_seconds, ?
                    FROM trip_pauses
                    WHERE truck_trip_id IN (SELECT id FROM truck_trips WHERE completed_at IS NOT NULL)
                ", [$now]);

                // Завершённые рейсы → архив.
                DB::statement("
                    INSERT INTO truck_trips_archive
                        (source_id, truck_id, driver_id, miner_id, dump_id, zone_id, rock_id,
                         mining_order_id, load_volume, distance_km, empty_run_km,
                         started_at, paused_at, pause_type, wait_start, load_start,
                         loaded_at, unloading_started_at, completed_at, quality_snapshot, archived_at)
                    SELECT id, truck_id, driver_id, miner_id, dump_id, zone_id, rock_id,
                           mining_order_id, load_volume, distance_km, empty_run_km,
                           started_at, paused_at, pause_type, wait_start, load_start,
                           loaded_at, unloading_started_at, completed_at,
                           CAST(quality_snapshot AS jsonb), ?
                    FROM truck_trips
                    WHERE completed_at IS NOT NULL
                ", [$now]);

                // Закрытые простои забоев → архив.
                DB::statement("
                    INSERT INTO miner_pauses_archive
                        (source_id, miner_id, type, reason, started_at, ended_at,
                         duration_seconds, started_by, ended_by, archived_at)
                    SELECT id, miner_id, type, reason, started_at, ended_at,
                           duration_seconds, started_by, ended_by, ?
                    FROM miner_pauses
                    WHERE ended_at IS NOT NULL
                ", [$now]);

                // Отчёты смен → архив.
                DB::statement("
                    INSERT INTO shift_reports_archive
                        (source_id, shift_date, started_at, ended_at, status,
                         totals, by_rock, by_dump, by_miner, by_truck, events_log, archived_at)
                    SELECT id, shift_date, started_at, ended_at, status,
                           totals, by_rock, by_dump, by_miner, by_truck, events_log, ?
                    FROM shift_reports
                ", [$now]);
            }

            // 5. Чистка рабочих таблиц (то же условие выборки, что у архива).
            DB::statement("DELETE FROM trip_pauses WHERE truck_trip_id IN (SELECT id FROM truck_trips WHERE completed_at IS NOT NULL)");
            DB::statement("DELETE FROM truck_trips WHERE completed_at IS NOT NULL");
            DB::statement("DELETE FROM miner_pauses WHERE ended_at IS NOT NULL");
            DB::statement("DELETE FROM shift_reports");

            return $stats;
        });

        // Хронометраж: смена спланирована, закрытая аналитика ушла в архив
        // (или просто удалена — если архив-таблицы ещё не мигрированы).
        EventLogger::log(
            entityType: 'shift',
            entityId: null,
            action: 'analytics_archived',
            newValue: sprintf(
                'рейсов: %d, пауз рейсов: %d, простоев забоев: %d, отчётов: %d%s',
                $stats['trips'], $stats['trip_pauses'], $stats['miner_pauses'], $stats['reports'],
                $archiveReady ? '' : ' (без архива — миграция не применена)',
            ),
            entityLabel: 'Сброс аналитики смены',
        );

        broadcast(new ShiftReset());
    }

    /**
     * Статистика очередей обслуживания
     */
    public function getQueueStatsProperty(): array
    {
        return [
            'fueling' => [
                'waiting' => TruckPlannedTask::pending()
                    ->where('task_type', TruckPlannedTaskType::Fueling->value)
                    ->whereNull('started_at')
                    ->count(),
                'in_progress' => TruckPlannedTask::pending()
                    ->where('task_type', TruckPlannedTaskType::Fueling->value)
                    ->whereNotNull('started_at')
                    ->count(),
            ],
            'maintenance' => [
                'waiting' => TruckPlannedTask::pending()
                    ->where('task_type', TruckPlannedTaskType::Maintenance->value)
                    ->whereNull('started_at')
                    ->count(),
                'in_progress' => TruckPlannedTask::pending()
                    ->where('task_type', TruckPlannedTaskType::Maintenance->value)
                    ->whereNotNull('started_at')
                    ->count(),
            ],
            'tire_service' => [
                'waiting' => TruckPlannedTask::pending()
                    ->whereIn('task_type', [TruckPlannedTaskType::TireInflation->value, TruckPlannedTaskType::WheelTightening->value])
                    ->whereNull('started_at')
                    ->count(),
                'in_progress' => TruckPlannedTask::pending()
                    ->whereIn('task_type', [TruckPlannedTaskType::TireInflation->value, TruckPlannedTaskType::WheelTightening->value])
                    ->whereNotNull('started_at')
                    ->count(),
            ],
        ];
    }

    /**
     * Получить информацию о запланированных задачах для грузовика
     */
    public function getPlannedTasksForTruck(int $truckId): array
    {
        $truck = $this->trucks->firstWhere('id', $truckId);
        if (!$truck) {
            return [];
        }

        return $this->planningService->getPlannedTasksInfo($truck);
    }
}