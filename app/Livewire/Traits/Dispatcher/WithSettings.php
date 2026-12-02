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
use Illuminate\Support\Facades\Log;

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

        match($type) {
            'fueling' => SystemSetting::setFuelingPostsCount($value),
            'maintenance' => SystemSetting::setMaintenancePostsCount($value),
            'tire_service' => SystemSetting::setTireServicePostsCount($value),
        };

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
     * Сброс АНАЛИТИКИ прошлой смены (НЕ демо): удаляет завершённые рейсы,
     * закрытые паузы и отчёты. Живой процесс НЕ трогает.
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
     * Что удаляем (закрытая аналитика прошлой смены):
     *   - truck_trips с completed_at ≠ null (+ их trip_pauses — FK cascade,
     *     но чистим явно, старым порядком: паузы → рейсы);
     *   - miner_pauses с ended_at ≠ null (закрытые простои забоев);
     *   - shift_reports (закрытые документы смен).
     * Что сохраняем (операционное состояние):
     *   - незавершённые рейсы и их паузы — продолжаются в новой смене;
     *   - открытые простои забоев — забой реально стоит;
     *   - статусы грузовиков/забоев, planned_tasks, ai_alerts, berm_requests.
     *
     * broadcast ShiftReset → master + другие dispatcher инстансы сбросят
     * графики без F5; своя панель обновится через loadData() в
     * runShiftPlanning + analytics-refreshed event.
     */
    public function resetShiftAnalytics(): void
    {
        // Завершённые рейсы = закрытая аналитика прошлой смены.
        $completedTripIds = TruckTrip::whereNotNull('completed_at')->pluck('id');

        // Порядок: паузы завершённых рейсов → сами рейсы → отчёты.
        // Незавершённые рейсы и их паузы (ended_at IS NULL) НЕ трогаем.
        TripPause::whereIn('truck_trip_id', $completedTripIds)->delete();
        TruckTrip::whereNotNull('completed_at')->delete();

        // Закрытые простои забоев — аналитика; открытые — живой простой.
        MinerPause::whereNotNull('ended_at')->delete();

        ShiftReport::query()->delete();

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