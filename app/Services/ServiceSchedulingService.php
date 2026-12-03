<?php

namespace App\Services;

use App\Events\DispatcherNotification;
use App\Enums\Truck\TruckPlannedTaskType;
use App\Enums\Truck\TruckStatus;
use App\Enums\Service\ServicePostType;
use App\Models\ServicePost;
use App\Models\Truck;
use App\Models\TruckPlannedTask;
use App\Models\SystemSetting;
use Illuminate\Support\Facades\Log;

class ServiceSchedulingService
{
    // ==========================================
    // ПЛАНИРОВАНИЕ НА СМЕНУ (НОВАЯ ЛОГИКА)
    // ==========================================

    /**
     * Рассчитать критичность для ТО
     * Отрицательное значение = просрочено (высший приоритет)
     * Чем меньше значение — тем критичнее
     */
    public function calculateTOScore(Truck $truck): float
    {
        $bufferHours = SystemSetting::getServiceToBufferHours();
        $intervalMinutes = $this->getTOInterval($truck);
        $bufferMinutes = $bufferHours * 60;
        
        // Порог с учётом буфера
        $thresholdMinutes = $intervalMinutes - $bufferMinutes;
        
        // Оставшиеся минуты до отправки на ТО
        $remainingMinutes = $thresholdMinutes - $truck->moto_minutes_since_to;
        
        return $remainingMinutes / 60; // возвращаем в часах
    }

    /**
     * Рассчитать критичность для заправки
     * Возвращает % остатка топлива (меньше = критичнее)
     */
    public function calculateFuelingScore(Truck $truck): float
    {
        $bufferPercent = SystemSetting::getServiceFuelingBufferPercent();
        $threshold = $this->calculateFuelingThreshold($truck);
        
        // Пробег до заправки (отрицательный = просрочено)
        $remainingKm = $threshold - $truck->mileage_since_fuel;
        
        // В процентах от порога
        return ($remainingKm / $threshold) * 100;
    }

    /**
     * Проверить, нужен ли ТО с учётом буфера
     */
    public function needsTOWithBuffer(Truck $truck): bool
    {
        return $this->calculateTOScore($truck) <= 0;
    }

    /**
     * Проверить, нужна ли заправка с учётом буфера
     */
    public function needsFuelingWithBuffer(Truck $truck): bool
    {
        return $this->calculateFuelingScore($truck) <= 0;
    }

    /**
     * Спланировать обслуживание на смену для всех грузовиков
     * Сортировка по критичности, формирование очередей
     */
    public function planShiftServiceForAll(): array
    {
        $results = [
            'total_trucks' => 0,
            'to_planned' => 0,
            'fueling_planned' => 0,
            'details' => [],
        ];

        // Получаем все активные грузовики (не в поломке)
        $trucks = Truck::where('status', '!=', 'breakdown')
            ->whereNotNull('driver_id')
            ->with('truckModel')
            ->get();

        $results['total_trucks'] = $trucks->count();

        // Собираем грузовики, которым нужен ТО
        $toNeeded = [];
        // Собираем грузовики, которым нужна заправка
        $fuelingNeeded = [];

        foreach ($trucks as $truck) {
            // Проверяем ТО
            $toScore = $this->calculateTOScore($truck);
            if ($toScore <= 0) {
                $toNeeded[] = [
                    'truck' => $truck,
                    'score' => $toScore,
                ];
            }

            // Проверяем заправку
            $fuelingScore = $this->calculateFuelingScore($truck);
            if ($fuelingScore <= 0) {
                $fuelingNeeded[] = [
                    'truck' => $truck,
                    'score' => $fuelingScore,
                ];
            }
        }

        // Сортируем по критичности (score по возрастанию)
        usort($toNeeded, fn($a, $b) => $a['score'] <=> $b['score']);
        usort($fuelingNeeded, fn($a, $b) => $a['score'] <=> $b['score']);

        // Очищаем старые незавершённые задачи ТО и заправки (не шины!)
        TruckPlannedTask::whereIn('task_type', [
            TruckPlannedTaskType::Fueling->value,
            TruckPlannedTaskType::Maintenance->value,
        ])
            ->where('completed', false)
            ->whereNull('started_at')
            ->delete();

        // Создаём задачи ТО с позициями в очереди
        $toPosition = 1;
        foreach ($toNeeded as $item) {
            $truck = $item['truck'];
            $task = $this->createTask($truck, TruckPlannedTaskType::Maintenance, $this->getNextTOType($truck));
            $task->update(['queue_position' => $toPosition++]);
            
            $results['to_planned']++;
            $results['details'][] = [
                'truck_number' => $truck->number,
                'type' => 'ТО',
                'score' => round($item['score'], 1),
                'queue_position' => $task->queue_position,
            ];
        }

        // Создаём задачи заправки с позициями в очереди
        $fuelingPosition = 1;
        foreach ($fuelingNeeded as $item) {
            $truck = $item['truck'];
            $task = $this->createTask($truck, TruckPlannedTaskType::Fueling);
            $task->update(['queue_position' => $fuelingPosition++]);
            
            $results['fueling_planned']++;
            $results['details'][] = [
                'truck_number' => $truck->number,
                'type' => 'Заправка',
                'score' => round($item['score'], 1) . '%',
                'queue_position' => $task->queue_position,
            ];
        }

        Log::info("Планирование обслуживания на смену", $results);

        return $results;
    }

    /**
     * Получить прогноз времени ожидания в очереди
     */
    public function estimateWaitTime(TruckPlannedTask $task): ?int
    {
        // Если задача уже началась — нет ожидания
        if ($task->started_at) {
            return 0;
        }

        $taskType = $task->task_type;
        $position = $task->queue_position;

        // Получаем активные посты этого типа
        $activePosts = ServicePost::ofType($this->getPostTypeByTaskType($taskType))
            ->active()
            ->get();

        if ($activePosts->isEmpty()) {
            return null; // Нет активных постов
        }

        // Получаем задачи впереди в очереди
        $tasksAhead = TruckPlannedTask::ofType($taskType->value)
            ->inQueue()
            ->where('queue_position', '<', $position)
            ->orderBy('queue_position')
            ->get();

        // Получаем задачи в процессе на постах
        $tasksInProgress = TruckPlannedTask::ofType($taskType->value)
            ->inProgress()
            ->with('servicePost')
            ->get();

        // Рассчитываем время
        $totalMinutes = 0;
        $postsCount = $activePosts->count();

        // Время до освобождения текущих постов
        $postFreeTimes = [];
        foreach ($activePosts as $post) {
            $postFreeTimes[$post->id] = $post->getMinutesUntilFree() ?? 0;
        }

        // Распределяем задачи впереди по постам
        $taskIndex = 0;
        foreach ($tasksAhead as $aheadTask) {
            // Находим пост с минимальным временем освобождения
            asort($postFreeTimes);
            $minPostId = array_key_first($postFreeTimes);
            
            // Добавляем длительность задачи к этому посту
            $postFreeTimes[$minPostId] += $aheadTask->getDuration();
            $taskIndex++;
        }

        // Теперь находим, когда освободится пост для нашей задачи
        asort($postFreeTimes);
        $estimatedMinutes = reset($postFreeTimes);

        return max(0, $estimatedMinutes);
    }

    /**
     * Форматировать время ожидания
     */
    public function formatWaitTime(?int $minutes): string
    {
        if ($minutes === null) {
            return '—';
        }
        if ($minutes <= 0) {
            return 'Сразу';
        }
        if ($minutes < 60) {
            return "{$minutes} мин";
        }
        $hours = intdiv($minutes, 60);
        $mins = $minutes % 60;
        return "{$hours}ч {$mins}мин";
    }

    /**
     * Переместить задачи грузовика в конец очереди (при поломке)
     */
    public function moveTasksToEndOfQueue(Truck $truck): void
    {
        $tasks = TruckPlannedTask::where('truck_id', $truck->id)
            ->where('completed', false)
            ->whereNull('started_at')
            ->get();

        foreach ($tasks as $task) {
            $taskType = $task->task_type;
            
            // Получаем максимальную позицию в очереди для этого типа
            $maxPosition = TruckPlannedTask::ofType($taskType)
                ->inQueue()
                ->max('queue_position') ?? 0;
            
            $task->update(['queue_position' => $maxPosition + 1]);
            
            Log::info("Задача перемещена в конец очереди при поломке", [
                'truck_id' => $truck->id,
                'task_type' => $taskType,
                'new_position' => $maxPosition + 1,
            ]);
        }
    }

    // ==========================================
    // СТАРЫЕ МЕТОДЫ (с обновлениями)
    // ==========================================

    /**
     * Проверить, нужно ли запланировать ТО на текущую смену
     */
    public function needsMaintenanceThisShift(Truck $truck, int $shiftHours = 12): bool
    {
        $score = $this->calculateTOScore($truck);
        return $score <= $shiftHours;
    }

    /**
     * Проверить, нужно ли запланировать заправку на текущую смену
     */
    public function needsFuelingThisShift(Truck $truck, int $shiftDistanceKm = 200): bool
    {
        $threshold = $this->calculateFuelingThreshold($truck);
        $remainingKm = $threshold - $truck->mileage_since_fuel;
        return $remainingKm <= $shiftDistanceKm;
    }

    /**
     * Спланировать обслуживание на смену для грузовика
     */
    public function planServiceForShift(Truck $truck, int $shiftHours = 12, int $shiftDistanceKm = 200): array
    {
        $plannedTasks = [];

        if ($this->needsFuelingThisShift($truck, $shiftDistanceKm)) {
            $task = $this->scheduleFueling($truck);
            $plannedTasks[] = [
                'task' => $task,
                'type' => 'fueling',
                'reason' => 'Заправка запланирована на смену',
                'priority' => 1,
            ];
        }

        if ($this->needsMaintenanceThisShift($truck, $shiftHours)) {
            $task = $this->scheduleMaintenance($truck);
            $plannedTasks[] = [
                'task' => $task,
                'type' => 'maintenance',
                'reason' => 'ТО запланировано на смену',
                'priority' => 2,
                'to_type' => $task->to_type,
            ];
        }

        return $plannedTasks;
    }

    /**
     * Получить приоритетную задачу для грузовика
     */
    public function getNextServiceTask(Truck $truck): ?TruckPlannedTask
    {
        return TruckPlannedTask::where('truck_id', $truck->id)
            ->where('completed', false)
            ->whereNull('started_at')
            ->orderBy('queue_position')
            ->first();
    }

    /**
     * Отправить грузовик на следующее запланированное обслуживание
     */
    public function sendToNextService(Truck $truck): ?array
    {
        $task = $this->getNextServiceTask($truck);

        if (!$task) {
            return null;
        }

        $freePost = $this->getFreePosts($task->task_type)->first();

        if ($freePost) {
            $freePost->occupy($truck, $task->getDuration());
            $task->start($freePost->id);

            $truck->update([
                'status' => $task->task_type === TruckPlannedTaskType::Fueling
                    ? TruckStatus::Fueling
                    : TruckStatus::Maintenance,
            ]);

            return [
                'success' => true,
                'task' => $task,
                'post' => $freePost,
                'message' => "Отправляйтесь на пост \"{$freePost->name}\"",
            ];
        } else {
            return [
                'success' => false,
                'task' => $task,
                'queue_position' => $task->queue_position,
                'message' => "Посты заняты. Вы в очереди, позиция: {$task->queue_position}",
            ];
        }
    }

    // ==========================================
    // РАСЧЁТ ПОРОГОВ ЗАПРАВКИ
    // ==========================================

    public function calculateFuelingThreshold(Truck $truck): int
    {
        $truckModel = $truck->truckModel;
        $tankCapacity = $truckModel?->fuel_capacity ?? 500;
        $consumption = $truckModel?->fuel_consumption ?? 35;

        if ($consumption <= 0) {
            return 500;
        }

        $maxRange = ($tankCapacity / $consumption) * 100;
        $safetyCoefficient = 0.8;

        return (int) ($maxRange * $safetyCoefficient);
    }

    public function needsFueling(Truck $truck): bool
    {
        $threshold = $this->calculateFuelingThreshold($truck);
        return $truck->mileage_since_fuel >= $threshold;
    }

    public function getMileageUntilFueling(Truck $truck): int
    {
        $threshold = $this->calculateFuelingThreshold($truck);
        return max(0, $threshold - $truck->mileage_since_fuel);
    }

    // ==========================================
    // РАСЧЁТ ПОРОГОВ ТО
    // ==========================================

    public function getNextTOType(Truck $truck): string
    {
        return $truck->last_to_type === TruckPlannedTask::TO_1
            ? TruckPlannedTask::TO_2
            : TruckPlannedTask::TO_1;
    }

    public function getTOInterval(Truck $truck): int
    {
        $nextType = $this->getNextTOType($truck);
        $intervalHours = $nextType === TruckPlannedTask::TO_2
            ? SystemSetting::getTO2Interval()
            : SystemSetting::getTO1Interval();

        return $intervalHours * 60;
    }

    public function needsMaintenance(Truck $truck): bool
    {
        $intervalMinutes = $this->getTOInterval($truck);
        return $truck->moto_minutes_since_to >= $intervalMinutes;
    }

    public function getMotoHoursUntilTO(Truck $truck): float
    {
        $intervalMinutes = $this->getTOInterval($truck);
        $remaining = $intervalMinutes - $truck->moto_minutes_since_to;
        return max(0, $remaining / 60);
    }

    // ==========================================
    // УЧЁТ ПРОБЕГА И МОТО-ЧАСОВ
    // ==========================================

    public function addMileage(Truck $truck, float $distance, bool $isEmptyRun = false): void
    {
        if ($isEmptyRun) {
            $coefficient = SystemSetting::getEmptyRunCoefficient();
            $distance = $distance * $coefficient;
        }

        $truck->mileage += (int) $distance;
        $truck->mileage_since_fuel += (int) $distance;
        $truck->save();
    }

    public function addMotoMinutes(Truck $truck, int $minutes): void
    {
        $truck->moto_minutes += $minutes;
        $truck->moto_minutes_since_to += $minutes;
        $truck->save();
    }

    public function recordWorkTime(Truck $truck, int $minutesWorked): void
    {
        $this->addMotoMinutes($truck, $minutesWorked);
    }

    // ==========================================
    // УПРАВЛЕНИЕ ПОСТАМИ ОБСЛУЖИВАНИЯ
    // ==========================================

    protected function getPostTypeByTaskType(TruckPlannedTaskType $taskType): ServicePostType
    {
        return match($taskType) {
            TruckPlannedTaskType::Fueling         => ServicePostType::Fueling,
            TruckPlannedTaskType::Maintenance     => ServicePostType::Maintenance,
            TruckPlannedTaskType::TireInflation,
            TruckPlannedTaskType::WheelTightening => ServicePostType::TireService,
            default                                => ServicePostType::TireService,
        };
    }

    /**
     * Получить свободные АКТИВНЫЕ посты для типа задачи
     */
    public function getFreePosts(TruckPlannedTaskType $taskType): \Illuminate\Database\Eloquent\Collection
    {
        $postType = $this->getPostTypeByTaskType($taskType);

        return ServicePost::ofType($postType)
            ->active()
            ->free()
            ->get();
    }

    public function getOccupiedPosts(TruckPlannedTaskType $taskType): \Illuminate\Database\Eloquent\Collection
    {
        $postType = $this->getPostTypeByTaskType($taskType);

        return ServicePost::ofType($postType)
            ->occupied()
            ->get();
    }

    public function hasFreePost(TruckPlannedTaskType $taskType): bool
    {
        return $this->getFreePosts($taskType)->count() > 0;
    }

    public function getQueueLength(TruckPlannedTaskType $taskType): int
    {
        return TruckPlannedTask::ofType($taskType->value)
            ->inQueue()
            ->count();
    }

    public function getQueuePosition(Truck $truck, TruckPlannedTaskType $taskType): ?int
    {
        $task = TruckPlannedTask::ofType($taskType->value)
            ->where('truck_id', $truck->id)
            ->inQueue()
            ->first();

        return $task?->queue_position;
    }

    // ==========================================
    // СОЗДАНИЕ ЗАДАЧ ОБСЛУЖИВАНИЯ
    // ==========================================

    public function createTask(Truck $truck, TruckPlannedTaskType $taskType, ?string $toType = null, ?int $durationMinutes = null): TruckPlannedTask
    {
        $existingTask = TruckPlannedTask::where('truck_id', $truck->id)
            ->where('task_type', $taskType)
            ->where('completed', false)
            ->first();

        if ($existingTask) {
            return $existingTask;
        }

        if (!$durationMinutes) {
            $durationMinutes = match($taskType) {
                TruckPlannedTaskType::Fueling         => TruckPlannedTask::DURATION_FUELING,
                TruckPlannedTaskType::Maintenance     => $toType === TruckPlannedTask::TO_2
                    ? TruckPlannedTask::DURATION_TO_2
                    : TruckPlannedTask::DURATION_TO_1,
                TruckPlannedTaskType::TireInflation   => TruckPlannedTask::DURATION_TIRE_INFLATION,
                TruckPlannedTaskType::WheelTightening => TruckPlannedTask::DURATION_WHEEL_TIGHTENING,
                default                               => 30,
            };
        }

        $queuePosition = $this->getQueueLength($taskType) + 1;

        $task = TruckPlannedTask::create([
            'truck_id' => $truck->id,
            'task_type' => $taskType,
            'to_type' => $toType,
            'duration_minutes' => $durationMinutes,
            'queue_position' => $queuePosition,
            'scheduled_at' => now(),
        ]);

        // Хронометраж: создана задача обслуживания. Актёра подставит
        // EventLogger: водитель (заявка из панели) или система (авто-план
        // по мото-часам/топливу). Тип задачи + planned duration — в контексте.
        EventLogger::log(
            entityType: 'service_task',
            entityId: $task->id,
            action: 'created',
            newValue: ($task->task_type instanceof \BackedEnum ? $task->task_type->value : (string) $task->task_type)
                . ($toType ? ' (' . $toType . ')' : ''),
            context: [
                'truck_id'         => $truck->id,
                'duration_minutes' => $durationMinutes,
                'queue_position'   => $queuePosition,
            ],
            entityLabel: 'Задача ТО · Самосвал ' . ($truck->number ?: '#' . $truck->id),
        );

        return $task;
    }

    public function scheduleFueling(Truck $truck): TruckPlannedTask
    {
        return $this->createTask($truck, TruckPlannedTaskType::Fueling);
    }

    public function scheduleMaintenance(Truck $truck): TruckPlannedTask
    {
        $toType = $this->getNextTOType($truck);
        return $this->createTask($truck, TruckPlannedTaskType::Maintenance, $toType);
    }

    public function scheduleTireInflation(Truck $truck): TruckPlannedTask
    {
        return $this->createTask($truck, TruckPlannedTaskType::TireInflation);
    }

    public function scheduleWheelTightening(Truck $truck): TruckPlannedTask
    {
        return $this->createTask($truck, TruckPlannedTaskType::WheelTightening);
    }

    // ==========================================
    // ЗАПУСК ОБСЛУЖИВАНИЯ
    // ==========================================

    public function startService(TruckPlannedTask $task): bool
    {
        $freePost = $this->getFreePosts($task->task_type)->first();

        if (!$freePost) {
            return false;
        }

        $freePost->occupy($task->truck, $task->getDuration());
        $task->start($freePost->id);

        $task->truck->update([
            'status' => match($task->task_type) {
                TruckPlannedTaskType::Fueling     => TruckStatus::Fueling,
                TruckPlannedTaskType::Maintenance => TruckStatus::Maintenance,
                default                           => 'service',
            },
        ]);

        // Хронометраж: обслуживание началось (пост занят, статус обновлён).
        EventLogger::log(
            entityType: 'service_task',
            entityId: $task->id,
            action: 'started',
            newValue: ($task->task_type instanceof \BackedEnum ? $task->task_type->value : (string) $task->task_type)
                . ', пост #' . $freePost->id,
            context: ['truck_id' => $task->truck_id],
            entityLabel: 'Задача ТО · Самосвал ' . ($task->truck?->number ?: '#' . $task->truck_id),
        );

        return true;
    }

    public function completeService(TruckPlannedTask $task): void
    {
        // Сохраняем ID грузовика до завершения (на случай если relation сбросится)
        $truckId = $task->truck?->id ?? 0;
        $truckNumber = $task->truck?->number ?? '—';

        // Завершаем задачу (обновляет completed_at, освобождает пост,
        // обнуляет moto_minutes_since_to / mileage_since_fuel)
        $task->complete();

        // Меняем статус грузовика на «свободен»
        $task->truck->update(['status' => TruckStatus::Free]);

        // Хронометраж: обслуживание завершено (кто закрыл — диспетчер в
        // панели; авто-закрытие по таймеру — system).
        EventLogger::log(
            entityType: 'service_task',
            entityId: $task->id,
            action: 'completed',
            newValue: ($task->task_type instanceof \BackedEnum ? $task->task_type->value : (string) $task->task_type)
                . ($task->to_type ? ' (' . $task->to_type . ')' : ''),
            context: [
                'truck_id'   => $truckId,
                'completed'  => $task->completed_at?->format('H:i:s'),
            ],
            entityLabel: 'Задача ТО · Самосвал ' . $truckNumber,
        );

        // Обрабатываем очередь — запускаем следующую задачу этого типа
        $this->processQueue($task->task_type);

        // ==========================================
        // УВЕДОМЛЕНИЕ ДИСПЕТЧЕРА — real-time обновление статуса
        // ==========================================
        // Бродкаст на канал 'dispatcher' ловится JS-слушателем в
        // main-dispatcher-panel.blade.php → вызывается refresh-dispatcher-data →
        // loadData() → статус самосвала обновляется во вкладке «Самосвалы»
        // у всех открытых панелей диспетчера одновременно.
        try {
            DispatcherNotification::dispatch(
                $truckId,
                'service_completed',
                [
                    'truck_id'     => $truckId,
                    'truck_number' => $truckNumber,
                    'task_type'    => $task->task_type,
                    'to_type'      => $task->to_type,
                ]
            );

            Log::info('Обслуживание завершено, диспетчер уведомлён (real-time)', [
                'truck_id'    => $truckId,
                'truck_number'=> $truckNumber,
                'task_type'   => $task->task_type,
                'to_type'     => $task->to_type,
            ]);
        } catch (\Throwable $e) {
            // Не роняем основной flow, если бродкаст упал
            Log::error('Не удалось отправить уведомление диспетчеру о завершении ТО', [
                'error'   => $e->getMessage(),
                'task_id' => $task->id,
            ]);
        }
    }

    public function processQueue(TruckPlannedTaskType $taskType): void
    {
        if (!$this->hasFreePost($taskType)) {
            return;
        }

        $nextTask = TruckPlannedTask::ofType($taskType->value)
            ->inQueue()
            ->orderBy('queue_position')
            ->first();

        if ($nextTask) {
            $this->startService($nextTask);
            $this->recalculateQueuePositions($taskType);
        }
    }

    protected function recalculateQueuePositions(TruckPlannedTaskType $taskType): void
    {
        $tasks = TruckPlannedTask::ofType($taskType->value)
            ->inQueue()
            ->orderBy('queue_position')
            ->get();

        foreach ($tasks as $index => $task) {
            $task->update(['queue_position' => $index + 1]);
        }
    }

    // ==========================================
    // ДРУГИЕ МЕТОДЫ
    // ==========================================

    public function checkAndScheduleAtShiftStart(Truck $truck): array
    {
        $plannedTasks = [];

        if ($this->needsFueling($truck)) {
            $plannedTasks[] = $this->scheduleFueling($truck);
        }

        if ($this->needsMaintenance($truck)) {
            $plannedTasks[] = $this->scheduleMaintenance($truck);
        }

        return $plannedTasks;
    }

    public function getPendingTasks(Truck $truck): \Illuminate\Database\Eloquent\Collection
    {
        return TruckPlannedTask::where('truck_id', $truck->id)
            ->where('completed', false)
            ->orderBy('queue_position')
            ->get();
    }

    public function getActiveTasks(): \Illuminate\Database\Eloquent\Collection
    {
        return TruckPlannedTask::inProgress()
            ->with(['truck', 'servicePost'])
            ->get();
    }

    public function getQueuedTasks(): \Illuminate\Database\Eloquent\Collection
    {
        return TruckPlannedTask::inQueue()
            ->with(['truck'])
            ->orderBy('queue_position')
            ->get();
    }

    public function handleDriverRequest(Truck $truck, TruckPlannedTaskType $taskType): array
    {
        $result = [
            'success' => false,
            'message' => '',
            'task' => null,
            'queue_position' => null,
            'post_name' => null,
        ];

        $hasActiveTrip = $truck->currentTrip()->exists();

        $task = $this->createTask($truck, $taskType);
        $result['task'] = $task;

        $freePost = $this->getFreePosts($taskType)->first();

        if ($freePost) {
            if ($hasActiveTrip) {
                $result['message'] = 'Заявка принята. Завершите текущий рейс, затем отправляйтесь на пост "' . $freePost->name . '".';
                $result['needs_complete_trip'] = true;
                $result['post_name'] = $freePost->name;
            } else {
                $freePost->occupy($truck, $task->getDuration());
                $task->start($freePost->id);

                $truck->update([
                    'status' => match($taskType) {
                        TruckPlannedTaskType::Fueling     => TruckStatus::Fueling,
                        TruckPlannedTaskType::Maintenance => TruckStatus::Maintenance,
                        default                           => 'service',
                    },
                ]);

                $result['success'] = true;
                $result['post_name'] = $freePost->name;
                $result['message'] = 'Свободный пост найден. Отправляйтесь на пост "' . $freePost->name . '".';
            }
        } else {
            $result['queue_position'] = $task->queue_position;
            $result['message'] = "Посты заняты. Вы в очереди, позиция: {$task->queue_position}";

            if ($hasActiveTrip) {
                $result['message'] .= ' Завершите текущий рейс.';
                $result['needs_complete_trip'] = true;
            }
        }

        return $result;
    }

    public function cancelTask(TruckPlannedTask $task): bool
    {
        if ($task->started_at) {
            return false;
        }

        $taskType = $task->task_type;

        // Хронометраж: задача отменена ДО старта (кто снял с очереди).
        // Пишем до delete — после него id задачи уже не восстановить.
        EventLogger::log(
            entityType: 'service_task',
            entityId: $task->id,
            action: 'cancelled',
            oldValue: $taskType instanceof \BackedEnum ? $taskType->value : (string) $taskType,
            context: ['truck_id' => $task->truck_id],
            entityLabel: 'Задача ТО · Самосвал ' . ($task->truck?->number ?: '#' . $task->truck_id),
        );

        $task->delete();

        $this->recalculateQueuePositions($taskType);

        return true;
    }
}
