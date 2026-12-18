<?php

namespace App\Services;

use App\Models\Truck;
use App\Services\Demo\SimClock;
use App\Models\TruckTrip;
use App\Models\TripPause;
use App\Models\MiningOrder;
use App\Models\Zone;
use App\Enums\Trip\TripPauseType;
use App\Events\DispatcherNotification;
use App\Events\DriverRouteUpdated;
use App\Events\TruckStartedLoading;
use App\Events\ZoneChanged;
use App\Events\NoZoneAvailable;
use App\Domain\TruckStatus;
use App\Enums\Truck\TruckStatus as TruckStatusEnum;
use App\Support\VolumeConverter;
use DomainException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

class TruckStatusService
{
    // Объём вертушки (380 м³) больше не константа здесь — он настраивается
    // через system_settings (vertushka_volume_m3) и читается централизованно
    // из App\Support\VolumeConverter. См. миграцию
    // 2026_11_26_120000_add_transport_vessel_volumes_to_system_settings.

    protected RouteAssignmentService $assignmentService;

    public function __construct(RouteAssignmentService $assignmentService)
    {
        $this->assignmentService = $assignmentService;
    }

    /* =========================
       ОСНОВНОЙ МЕТОД: Смена статуса
       ========================= */
    public function changeStatus(Truck $truck, string|\App\Enums\Truck\TruckStatus $to, array $context = []): void
    {
        // Конвертация enum → string value (для backwards compat)
        $toValue   = $to instanceof \App\Enums\Truck\TruckStatus ? $to->value : $to;
        $from      = $truck->status;  // enum (после cast) или string
        $fromValue = $from instanceof \App\Enums\Truck\TruckStatus ? $from->value : $from;

        // Идемпотентность: повторная доставка Той же смены статуса (обрыв связи,
        // повторный клик, replay из кэша) — уже применена: выходим тихо, ничего
        // не перезаписываем (паузы/before_breakdown/pause_started_at не трогаем,
        // уведомления не дублируем). Раньше такой повтор бросал DomainException
        // «Переход X → X запрещён» и ломал панель водителя.
        if ($fromValue === $toValue) {
            Log::info("TruckStatusService: idempotent no-op (truck {$truck->id} уже в статусе {$toValue})");
            return;
        }

        // 'force' в context — принудительная смена (диспетчер): граф переходов не проверяем
        if (empty($context['force']) && !$this->canTransition($from, $to)) {
            throw new DomainException("Переход {$fromValue} → {$toValue} запрещён");
        }

        // Выход из поломки/задержки (не в другую поломку/задержку): закрываем активные
        // паузы, чтобы «время задержки» не шло бесконечно. Штатные выходы
        // (resolveBreakdown/resumeFromDelay) закрывают паузы сами, но прямой
        // переход через changeStatus (в т.ч. принудительный) оставлял их висеть.
        $leavingStop = in_array($fromValue, ['breakdown', 'delayed'], true)
            && !in_array($toValue, ['breakdown', 'delayed'], true);
        if ($leavingStop) {
            $trip = $this->getActiveTrip($truck);
            if ($trip) {
                $this->endActivePause($trip);
            }
            $this->endTruckPause($truck);
        }

        // 'completed': смена статуса + закрытие рейса (completed_at/паузы/топливо/
        // дамп/зона/качество/релиз order) — в одной DB::transaction (all-or-nothing).
        // Сбой любого шага данных → откат статуса тоже → самосвал остаётся в
        // 'unloading' (согласованное retryable состояние), а не 'completed' с
        // незакрытым рейсом и побитыми счётчиками. Внешние уведомления (broadcast/
        // AI/sync/berm/маршрутизация) — best-effort, вне транзакции (onCompletedNotify).
        if ($toValue === 'completed') {
            try {
                $applied = DB::transaction(function () use ($truck, $to) {
                    // Идемпотентность под конкурентным доступом: блокируем активный
                    // рейс и проверяем, что он ещё не завершён. Параллельный вызов
                    // (двойной клик водителя при плохой связи, обрыв и replay) мог
                    // закрыть рейс между монтированием панели и этой транзакцией —
                    // повторное завершение не должно ни менять статус, ни
                    // дублировать счётчики/уведомления.
                    $trip = TruckTrip::where('truck_id', $truck->id)
                        ->whereNull('completed_at')
                        ->latest()
                        ->lockForUpdate()
                        ->first();

                    if (!$trip) {
                        // Рейса нет. Если статус в БД уже 'completed' — это
                        // гонка: параллельный вызов завершил рейс целиком,
                        // тихо выходим (no-op). Если же статус ещё 'unloading'
                        // без активного рейса — данные рассинхронизированы:
                        // завершаем хотя бы статус, чтобы самосвал не залип
                        // в 'unloading' (как было до этого всегда).
                        $dbStatus = $truck->fresh()->status;
                        $dbStatusValue = $dbStatus instanceof \App\Enums\Truck\TruckStatus ? $dbStatus->value : $dbStatus;

                        if ($dbStatusValue === 'completed') {
                            Log::info("changeStatus→completed: idempotent no-op (truck {$truck->id}: активный рейс уже завершён параллельным вызовом)");
                            return false;
                        }

                        $truck->update(['status' => $to]);
                        return true;
                    }

                    $truck->update(['status' => $to]);
                    $this->onCompleted($truck); // только данные
                    return true;
                });
            } catch (\Throwable $e) {
                // Транзакция откатана: статус и completed_at остались прежними.
                $truck->refresh();
                Log::error("changeStatus→completed: data transaction failed (truck {$truck->id}), статус откатён к {$fromValue}: " . $e->getMessage());
                throw $e;
            }
            if (!$applied) {
                return;
            }
            // Хронометраж: смена статуса фиксируется ПОСЛЕ успешной транзакции —
            // событие отражает только реально применённые изменения.
            $this->logStatusChange($truck, $fromValue, $toValue, $context);
            // Внешние уведомления — best-effort, не откатывают завершение
            try {
                $this->notifyDispatcher($truck, $fromValue, $toValue, $context['miner_id'] ?? null);
            } catch (\Throwable $e) {
                Log::error("changeStatus: notifyDispatcher failed (truck {$truck->id}, {$fromValue}→{$toValue}): " . $e->getMessage());
            }
            $this->onCompletedNotify($truck);
            return;
        }

        // Время действия из офлайн-очереди (null = «сейчас»): клик диспетчера
        // мог случиться до восстановления связи — пауза начинается с момента
        // клика, а не с момента replay.
        $actionAt = $this->contextActionAt($context);

        // Сохраняем предыдущий статус при поломке/задержке
        if ($toValue === 'breakdown' || $toValue === 'delayed') {
            $truck->update([
                'status' => $to,
                'before_breakdown' => $fromValue,
                // $actionAt ?? SimClock::now(): в демо — simNow (таймер паузы на
                // панели идёт по сим-часам), вне демо — обычный now().
                'pause_started_at' => $actionAt ?? SimClock::now(),
            ]);
        } elseif ($leavingStop) {
            // Вышли из поломки/задержки: снимаем маркеры приостановки
            $truck->update([
                'status' => $to,
                'before_breakdown' => null,
                'pause_started_at' => null,
            ]);
        } else {
            $truck->update(['status' => $to]);
        }

        // Хронометраж: статус применён — фиксируем «кто? когда?» до побочных
        // обработчиков (их сбой не должен искажать момент события).
        $this->logStatusChange($truck, $fromValue, $toValue, $context, $actionAt);

        // notifyDispatcher — broadcast (event→Reverb). В замкнутом контуре без
        // Reverb event() падает, и исключение пробрасывалось ДО switch(onCompleted/
        // onLoading/...) → completed_at не ставился → 0 завершённых рейсов.
        // Сбой уведомления НЕ должен ломать смену статуса и побочные обработчики.
        try {
            $this->notifyDispatcher($truck, $fromValue, $toValue, $context['miner_id'] ?? null);
        } catch (\Throwable $e) {
            Log::error("changeStatus: notifyDispatcher failed (truck {$truck->id}, {$fromValue}→{$toValue}): " . $e->getMessage());
        }

        switch ($toValue) {
            case 'breakdown':
                $this->onBreakdown($truck, $actionAt);
                break;

            case 'free':
                $this->onFree($truck);
                break;

            case 'maintenance':
            case 'fueling':
                $this->onPlannedStop($truck, $toValue, $actionAt);
                break;

            case 'waiting_loading':
                $this->onWaitingLoading($truck, $context);
                break;

            case 'waiting_unloading':
                $this->onWaitingUnloading($truck, $context);
                break;

            case 'delayed':
                $this->onDelayed($truck, $context);
                break;

            case 'loading':
                $this->onLoading($truck, $context);
                break;

            case 'transporting':
                $this->onTransporting($truck, $context);
                break;

            case 'to_miner':
                $this->onToMiner($truck, $context);
                break;

            case 'unloading':
                $this->onUnloading($truck, $context);
                break;
        }
    }

    protected function canTransition(string|\App\Enums\Truck\TruckStatus $from, string|\App\Enums\Truck\TruckStatus $to): bool
    {
        // Конвертация enum → string value
        $fromValue = $from instanceof \App\Enums\Truck\TruckStatus ? $from->value : $from;
        $toValue   = $to instanceof \App\Enums\Truck\TruckStatus ? $to->value : $to;

        $map = [
            'free'              => ['to_miner', 'maintenance', 'fueling', 'service'],
            'completed'         => ['to_miner', 'free'], // Получить маршрут или в отстой
            'to_miner'          => ['loading', 'waiting_loading', 'delayed', 'breakdown'],
            'loading'           => ['transporting', 'waiting_loading', 'waiting_unloading', 'delayed', 'breakdown'],
            'transporting'      => ['unloading', 'delayed', 'breakdown'],
            'unloading'         => ['completed', 'waiting_unloading', 'breakdown'],
            'waiting_loading'   => ['loading', 'breakdown'],
            'waiting_unloading' => ['unloading', 'breakdown'],
            'delayed'           => ['transporting', 'to_miner', 'breakdown'],
            'breakdown'         => ['free'],
            'maintenance'       => ['free'],
            'fueling'           => ['free'],
            'service'           => ['free'],
        ];

        if ($toValue === 'breakdown') {
            return true;
        }

        return in_array($toValue, $map[$fromValue] ?? [], true);
    }

    /* =========================
       НОВЫЕ МЕТОДЫ: Управление паузами
       ========================= */

    /**
     * Время действия из контекста (офлайн-очередь): клик мог случиться до
     * восстановления связи — пауза должна начаться с момента клика, а не с
     * момента replay. Отметки в будущем и старше суток — мусор, игнорируем.
     */
    protected function contextActionAt(array $context): ?\Carbon\Carbon
    {
        if (empty($context['client_action_at'])) {
            return null;
        }

        try {
            $ts = \Carbon\Carbon::parse($context['client_action_at']);
        } catch (\Throwable $e) {
            return null;
        }

        $now = SimClock::now();
        if ($ts->gt($now) || $ts->lt($now->copy()->subDay())) {
            Log::warning('client_action_at вне допустимого окна — игнорируем', [
                'client_action_at' => $context['client_action_at'],
            ]);
            return null;
        }

        return $ts;
    }

    /**
     * Начать паузу рейса
     */
    protected function startPause(TruckTrip $trip, TripPauseType $type, ?string $reason = null, ?\Carbon\Carbon $startedAt = null): TripPause
    {
        // Проверяем, нет ли уже активной паузы
        $existingPause = $trip->pauses()->whereNull('ended_at')->first();
        if ($existingPause) {
            Log::warning("Trip {$trip->id} already has active pause", ['pause_id' => $existingPause->id]);
            return $existingPause;
        }

        $pause = TripPause::create([
            'truck_trip_id' => $trip->id,
            // ВАЖНО: $trip->truck_id (не $truck_id — этой переменной в методе
            // нет; регрессия ecc741a ломала create на NOT NULL truck_id →
            // ВСЕ паузы молча не создавались → «Нет простоев за смену»).
            'truck_id'      => $trip->truck_id,
            'type'          => $type,
            'reason'        => $reason,
            // $startedAt — время клика из офлайн-очереди (replay), по умолчанию
            // SimClock::now(): в демо паузы ставятся в сим-времени — иначе выборка
            // «простои за смену» (сим-окно 07:30-19:30) их не видит («не было
            // простоев»); вне демо — обычный now().
            'started_at'    => $startedAt ?? SimClock::now(),
        ]);

        Log::info("Pause started for trip {$trip->id}", [
            'pause_id' => $pause->id,
            'type'     => $type,
            'reason'   => $reason,
        ]);

        // Хронометраж: кто и почему открыл задержку рейса ($startedAt — время
        // клика при офлайн-replay, совпадает с started_at паузы).
        EventLogger::log(
            entityType: 'trip',
            entityId: $trip->id,
            action: 'pause_opened',
            newValue: $type instanceof \BackedEnum ? $type->value : (string) $type,
            context: [
                'truck_id' => $trip->truck_id,
                'reason'   => $reason,
            ],
            entityLabel: 'Рейс #' . $trip->id,
            occurredAt: $startedAt,
        );

        return $pause;
    }

    /**
     * Завершить активную паузу
     */
    protected function endActivePause(TruckTrip $trip): ?TripPause
    {
        $activePause = $trip->pauses()->whereNull('ended_at')->first();

        if (!$activePause) {
            return null;
        }

        $activePause->end();

        Log::info("Pause ended for trip {$trip->id}", [
            'pause_id' => $activePause->id,
            'type' => $activePause->type,
            'duration' => $activePause->duration_seconds,
        ]);

        // Хронометраж: кто закрыл задержку рейса и сколько она длилась.
        $endedType = $activePause->type instanceof \BackedEnum ? $activePause->type->value : (string) $activePause->type;
        EventLogger::log(
            entityType: 'trip',
            entityId: $trip->id,
            action: 'pause_closed',
            oldValue: $endedType,
            context: [
                'truck_id'         => $trip->truck_id,
                'duration_seconds' => $activePause->duration_seconds,
            ],
            entityLabel: 'Рейс #' . $trip->id,
        );

        return $activePause;
    }

    /**
     * Начать паузу самосвала ВНЕ рейса (заправка/ТО из статуса free —
     * активного truck_trip в этот момент нет, truck_trip_id = null).
     */
    protected function startTruckPause(Truck $truck, TripPauseType $type, ?string $reason = null, ?\Carbon\Carbon $startedAt = null): ?TripPause
    {
        // Уже есть активная пауза (в т.ч. рейсовая) — не дублируем
        $existing = TripPause::where('truck_id', $truck->id)->whereNull('ended_at')->first();
        if ($existing) {
            Log::warning("Truck {$truck->id} already has active pause", ['pause_id' => $existing->id]);
            return $existing;
        }

        $pause = TripPause::create([
            'truck_trip_id' => null,
            'truck_id'      => $truck->id,
            'type'          => $type,
            'reason'        => $reason,
            // $startedAt (офлайн-очередь) ?? SimClock::now(): как у рейсовых
            // пауз — в демо сим-время.
            'started_at'    => $startedAt ?? SimClock::now(),
        ]);

        Log::info("Truck pause started for truck {$truck->id}", [
            'pause_id' => $pause->id,
            'type'     => $type,
        ]);

        // Хронометраж: кто отправил самосвал на вне рейсовую задержку
        // (заправка/ТО/поломка из отстоя).
        EventLogger::log(
            entityType: 'truck',
            entityId: $truck->id,
            action: 'pause_opened',
            newValue: $type instanceof \BackedEnum ? $type->value : (string) $type,
            context: ['reason' => $reason],
            entityLabel: 'Самосвал ' . ($truck->number ?: '#' . $truck->id),
            occurredAt: $startedAt,
        );

        return $pause;
    }

    /**
     * Завершить активную ВНЕРЕЙСОВУЮ паузу самосвала (заправка/ТО окончены,
     * машина вернулась в работу). Рейсовые паузы закрываются своими путями
     * (onLoading/onUnloading/resolveBreakdown/resumeFromDelay).
     */
    protected function endTruckPause(Truck $truck): ?TripPause
    {
        $activePause = TripPause::where('truck_id', $truck->id)->whereNull('ended_at')->first();

        if (!$activePause || $activePause->truck_trip_id !== null) {
            return null;
        }

        $activePause->end();

        Log::info("Truck pause ended for truck {$truck->id}", [
            'pause_id' => $activePause->id,
            'type'     => $activePause->type,
            'duration' => $activePause->duration_seconds,
        ]);

        // Хронометраж: вне рейсовая задержка (заправка/ТО) окончена.
        $endedType = $activePause->type instanceof \BackedEnum ? $activePause->type->value : (string) $activePause->type;
        EventLogger::log(
            entityType: 'truck',
            entityId: $truck->id,
            action: 'pause_closed',
            oldValue: $endedType,
            context: ['duration_seconds' => $activePause->duration_seconds],
            entityLabel: 'Самосвал ' . ($truck->number ?: '#' . $truck->id),
        );

        return $activePause;
    }

    /**
     * Хронометраж: зафиксировать смену статуса самосвала. EventLogger сам
     * подставляет актёра (auth — водитель/экскаваторщик/диспетчер force)
     * и никогда не бросает исключений. $actionAt — время клика из
     * офлайн-очереди (replay), null = «сейчас».
     */
    protected function logStatusChange(Truck $truck, string $from, string $to, array $context, ?\Carbon\Carbon $actionAt = null): void
    {
        EventLogger::log(
            entityType: 'truck',
            entityId: $truck->id,
            action: 'status_changed',
            oldValue: $from,
            newValue: $to,
            context: [
                'force'     => !empty($context['force']),
                'driver_id' => $truck->driver_id,
            ],
            entityLabel: 'Самосвал ' . ($truck->number ?: '#' . $truck->id),
            occurredAt: $actionAt,
        );
    }

    /**
     * Восстановление после поломки
     * @param bool $continueTrip true = продолжить рейс, false = отменить
     */
    public function resolveBreakdown(Truck $truck, bool $continueTrip = true): void
    {
        if ($truck->status !== TruckStatusEnum::Breakdown) {
            throw new DomainException("Восстановление возможно только из статуса breakdown");
        }

        $trip = $this->getActiveTrip($truck);
        $beforeBreakdown = $truck->before_breakdown;

        Log::info('resolveBreakdown CALLED', [
            'truck_id' => $truck->id,
            'continue_trip' => $continueTrip,
            'before_breakdown' => $beforeBreakdown,
            'trip_id' => $trip?->id,
        ]);

        // Завершаем паузу
        if ($trip) {
            $this->endActivePause($trip);
        }

        if ($continueTrip && $trip && $beforeBreakdown) {
            // Продолжаем рейс - восстанавливаем статус
            $truck->update([
                'status' => $beforeBreakdown,
                'before_breakdown' => null,
                'pause_started_at' => null,
            ]);

            Log::info("Truck {$truck->id} resumed from breakdown - continuing trip as {$beforeBreakdown}");
            $this->notifyDispatcher($truck, 'breakdown', $beforeBreakdown);

        } else {
            // Сброс маршрута (отмена рейса): закрываем паузы, завершаем рейс
            // с нулевым объёмом, освобождаем заявку.
            if ($trip) {
                // Завершаем все активные паузы
                foreach ($trip->pauses()->whereNull('ended_at')->get() as $pause) {
                    $pause->end();
                }

                // Просто завершаем рейс с нулевым объёмом
                $trip->update([
                    'completed_at' => SimClock::now(),
                    'load_volume' => 0,
                ]);
            }

            // Освобождаем mining_order (если заявка была закреплена — QB, как в
            // WithTrucks: truck_id у MiningOrder не fillable, модельное update
            // молча игнорирует сброс truck_id)
            MiningOrder::where('truck_id', $truck->id)->update([
                'truck_id' => null,
                'zone_id'  => null,
            ]);

            if ($continueTrip) {
                // «Поломка устранена», но рейса уже нет (маршрут был сброшен во
                // время поломки): возвращаем самосвал в отстой. Маршрут НЕ
                // назначаем автоматически — водитель/диспетчер берёт его штатно
                // (как и после обычного free: onFree маршрут не раздаёт).
                $truck->update([
                    'status' => 'free',
                    'before_breakdown' => null,
                    'pause_started_at' => null,
                ]);

                Log::info("Truck {$truck->id} resolved from breakdown - no trip to continue, going to free");
                $this->notifyDispatcher($truck, 'breakdown', 'free');
            } else {
                // Водитель сбросил маршрут, оставаясь сломанным: самосвал
                // ОСТАЁТСЯ в поломке до устранения неисправности («Поломка
                // устранена» / решение диспетчера) — новому маршруту браться
                // неоткуда, сломанной машине ехать нельзя. Просто сбрасываем
                // маршрут: таймер поломки (pause_started_at) продолжает идти.
                // before_breakdown обнуляем — рейса больше нет, «вернуться к
                // прежнему статусу» неактуален.
                $truck->update(['before_breakdown' => null]);

                Log::info("Truck {$truck->id} cancelled trip during breakdown - stays broken until fixed, route reset");
                // Статус не менялся, но заявка освободилась — дёргаем панели
                // диспетчера/мастера на обновление списков.
                $this->notifyDispatcher($truck, 'breakdown', 'breakdown');
            }
        }
    }

    /**
     * Возобновление после задержки
     */
    public function resumeFromDelay(Truck $truck): void
    {
        if ($truck->status !== TruckStatusEnum::Delayed) {
            throw new DomainException("Возобновление возможно только из статуса delayed");
        }

        $trip = $this->getActiveTrip($truck);
        $previousStatus = $truck->before_breakdown ?? 'transporting';

        Log::info('resumeFromDelay CALLED', [
            'truck_id' => $truck->id,
            'previous_status' => $previousStatus,
            'trip_id' => $trip?->id,
        ]);

        // Завершаем паузу
        if ($trip) {
            $this->endActivePause($trip);
        }

        $truck->update([
            'status' => $previousStatus,
            'before_breakdown' => null,
            'pause_started_at' => null,
        ]);

        Log::info("Truck {$truck->id} resumed from delay - restored to {$previousStatus}");
        $this->notifyDispatcher($truck, 'delayed', $previousStatus);
    }

    /* =========================
       ОБРАБОТЧИКИ СТАТУСОВ
       ========================= */

    protected function onBreakdown(Truck $truck, ?\Carbon\Carbon $actionAt = null): void
    {
        $trip = $this->getActiveTrip($truck);

        Log::info("Truck {$truck->id} breakdown", [
            'trip_id' => $trip?->id,
            'before_breakdown' => $truck->before_breakdown,
        ]);

        // Начинаем паузу (с момента клика при replay из офлайн-очереди)
        if ($trip) {
            $this->startPause($trip, TripPauseType::Breakdown, null, $actionAt);
        }

        // Уведомляем водителя
        if ($truck->driver_id) {
            $this->notifyDriver($truck, [
                'action'   => 'breakdown',
                'message'  => 'Поломка зарегистрирована. Маршрут сохранён.',
                'truck_id' => $truck->id,
            ]);
        }
    }

    protected function onLoading(Truck $truck, array $context = []): void
    {
        $trip = $this->getActiveTrip($truck);

        if (!$trip) {
            Log::warning("Truck {$truck->id} has no active trip on loading start");
            return;
        }

        // Начали грузиться — простой «ожидание погрузки» окончен
        // (пауза открыта в onWaitingLoading).
        $this->endActivePause($trip);

        $miner = $trip->miner;
        $currentZone = $trip->zone;
        $minerRock = $miner?->currentRock; // Используем ТЕКУЩУЮ породу забоя

        // Обновляем породу в trip на текущую породу забоя
        if ($minerRock) {
            $trip->update(['rock_id' => $minerRock->id]);
            Log::info("Trip {$trip->id} rock updated", [
                'rock_id' => $minerRock->id,
                'rock_name' => $minerRock->name_rock,
            ]);
        }

        // Назначаем/проверяем зону для породы
        if ($minerRock) {
            if ($currentZone) {
                // Зона уже есть - проверяем соответствие породе
                $zoneAcceptsRock = $currentZone->rocks->contains($minerRock->id);

                if (!$zoneAcceptsRock) {
                    Log::info("Zone mismatch for truck {$truck->id}", [
                        'rock' => $minerRock->name_rock,
                        'zone' => $currentZone->name_zone,
                    ]);

                    // Ищем новую зону
                    $newZone = $this->findAvailableZone($trip->dump_id, $minerRock->id);

                    if (!$newZone) {
                        $newZone = $this->findAvailableZoneOnAnyDump($minerRock->id);

                        if ($newZone) {
                            $trip->update(['dump_id' => $newZone->dump_id, 'zone_id' => $newZone->id]);
                            $trip->miningOrder?->update(['zone_id' => $newZone->id]);
                        }
                    } else {
                        $trip->update(['zone_id' => $newZone->id]);
                        $trip->miningOrder?->update(['zone_id' => $newZone->id]);
                    }

                    if ($newZone) {
                        Log::info("Zone reassigned for truck {$truck->id}", [
                            'old_zone' => $currentZone->name_zone,
                            'new_zone' => $newZone->name_zone,
                            'new_dump' => $newZone->dump->name_dump,
                        ]);

                        event(new ZoneChanged($truck, $currentZone, $newZone));
                    } else {
                        Log::warning("No available zone for truck {$truck->id}", [
                            'rock' => $minerRock->name_rock,
                        ]);

                        event(new NoZoneAvailable($truck, $minerRock->name_rock));
                    }
                }
            } else {
                // Зоны нет - назначаем по породе
                $newZone = $this->findAvailableZone($trip->dump_id, $minerRock->id);

                if (!$newZone) {
                    $newZone = $this->findAvailableZoneOnAnyDump($minerRock->id);

                    if ($newZone) {
                        $trip->update(['dump_id' => $newZone->dump_id, 'zone_id' => $newZone->id]);
                        $trip->miningOrder?->update(['zone_id' => $newZone->id]);
                    }
                } else {
                    $trip->update(['zone_id' => $newZone->id]);
                    $trip->miningOrder?->update(['zone_id' => $newZone->id]);
                }

                if ($newZone) {
                    Log::info("Zone assigned for truck {$truck->id} on loading", [
                        'zone' => $newZone->name_zone,
                        'dump' => $newZone->dump->name_dump,
                        'rock' => $minerRock->name_rock,
                    ]);
                } else {
                    Log::warning("No available zone for truck {$truck->id}", [
                        'rock' => $minerRock->name_rock,
                    ]);

                    event(new NoZoneAvailable($truck, $minerRock->name_rock));
                }
            }
        }

        $trip->update([
            // SimClock::now(): в демо load_start ставится в сим-времени — иначе
            // getWaitSeconds (simNow − load_start) считает часы; вне демо — now().
            'load_time' => SimClock::now(),
            'load_start' => SimClock::now(),  // ← нужно для getAvgLoadTime ( Miner::getAvgLoadTime проверяет load_start && loaded_at)
        ]);

        // Хронометраж: экскаватор НАЧАЛ погрузку. Центральная точка — и
        // машинист (confirmArrival в ExcavatorPanel), и симулятор демо
        // проходят через changeStatus('loading'). Актёр из auth: в реале —
        // экскаваторщик; в демо сессии нет → источник demo.
        EventLogger::log(
            entityType: 'miner',
            entityId: $miner?->id,
            action: 'loading_started',
            newValue: 'Самосвал ' . ($truck->number ?: '#' . $truck->id)
                . ($minerRock?->name_rock ? ' · ' . $minerRock->name_rock : ''),
            context: [
                'truck_id'     => $truck->id,
                'truck_number' => $truck->number,
                'trip_id'      => $trip->id,
                'rock'         => $minerRock?->name_rock,
            ],
            entityLabel: 'Экскаватор ' . ($miner?->name_miner ?: ('#' . $trip->miner_id)),
            occurredAt: $trip->load_start,
        );

        // Уведомляем диспетчера об изменениях при загрузке
        $this->notifyDispatcher($truck, 'loading', 'loading');

        if ($miner) {
            event(new TruckStartedLoading($truck, $miner->id));
        }
    }

    /**
     * Хронометраж: погрузка ЗАВЕРШЕНА — гружёный самосвал уходит с забоя.
     * Центральная точка события: и машинист (completeLoading в
     * ExcavatorPanel), и симулятор демо (stampTripTimes уже проставил
     * loaded_at/load_volume) проходят через changeStatus('transporting').
     * Ветку «зоны под породу нет» (уход в waiting_unloading) событие здесь
     * не ловит — она пишет своё loading_completed в ExcavatorPanel.
     */
    protected function onTransporting(Truck $truck, array $context = []): void
    {
        $trip = $this->getActiveTrip($truck);

        if (!$trip) {
            return;
        }

        $parts = [];
        if ($trip->load_volume) {
            $parts[] = $trip->load_volume . ' м³';
        }
        if ($trip->rock?->name_rock) {
            $parts[] = $trip->rock->name_rock;
        }

        EventLogger::log(
            entityType: 'miner',
            entityId: $trip->miner_id,
            action: 'loading_completed',
            newValue: 'Самосвал ' . ($truck->number ?: '#' . $truck->id)
                . ($parts ? ': ' . implode(' · ', $parts) : ''),
            context: [
                'truck_id'     => $truck->id,
                'truck_number' => $truck->number,
                'trip_id'      => $trip->id,
                'rock'         => $trip->rock?->name_rock,
            ],
            entityLabel: 'Экскаватор ' . ($trip->miner?->name_miner ?: ('#' . $trip->miner_id)),
            occurredAt: $trip->loaded_at,
        );
    }

    /**
     * Найти доступную зону на любой перегрузке
     */
    public function findAvailableZoneOnAnyDump(int $rockId): ?Zone
    {
        return Zone::where('delivery', true)
            ->whereHas('rocks', fn($q) => $q->where('rocks.id', $rockId))
            ->whereRaw('volume < capacity')
            ->orderBy('volume', 'asc')
            ->first();
    }

    public function findAvailableZone(int $dumpId, int $rockId): ?Zone
    {
        return Zone::where('dump_id', $dumpId)
            ->where('delivery', true)
            ->whereHas('rocks', fn($q) => $q->where('rocks.id', $rockId))
            ->whereRaw('volume < capacity')
            ->orderBy('volume', 'asc')
            ->first();
    }

    protected function getActiveTrip(Truck $truck): ?TruckTrip
    {
        return $truck->trips()
            ->whereNull('completed_at')
            ->latest()
            ->first();
    }

    /* =========================
       УВЕДОМЛЕНИЯ
       ========================= */
    public function notifyDispatcher(Truck $truck, string $old, string $new, ?int $minerId = null): void
    {
        // Экскаваторщик: если miner_id не передан явно (напр. для →free, где
        // рейс уже отменён к моменту вызова), берём из активного рейса.
        $minerId ??= $this->getActiveTrip($truck)?->miner_id;

        event(new DispatcherNotification(
            $truck->id,
            $new,
            [
                'from' => $old,
                'to'   => $new,
                'label'=> TruckStatus::label($new),
            ],
            $minerId
        ));
    }

    protected function notifyDriver(Truck $truck, array $payload): void
    {
        $payload['truck_id'] = $truck->id;
        $payload['driver_id'] = $truck->driver_id;

        event(new DriverRouteUpdated($truck->driver_id, $payload));
    }

    /* =========================
       ДРУГИЕ ОБРАБОТЧИКИ
       ========================= */

    protected function onCompleted(Truck $truck): void
    {
        $trip = TruckTrip::where('truck_id', $truck->id)
            ->whereNull('completed_at')
            ->latest()
            ->first();

        if (!$trip) {
            return;
        }

        // Безопасное получение planned_volume (масса рейса, ТОННЫ — m_рейс
        // для QualityCalculator и accumulated_mass_t).
        $loadVolume = $trip->load_volume
            ?? $trip->miningOrder?->planned_volume
            ?? $truck->load_capacity
            ?? 0;

        // Конверсия массы→объём для хранения: zones.volume / delivered_volume
        // хранятся в м³, а load_volume — в тоннах. Плотность берём из породы
        // рейса (rock_id ставится на погрузке во всех путях: ExcavatorPanel,
        // ExcavatorController, onLoading); fallback — default_rock_density
        // (настраивается в админке, VolumeConverter::defaultDensity()).
        $rockDensity = $trip->rock?->density; // decimal:3 → string|null
        $density = $rockDensity !== null ? (float) $rockDensity : VolumeConverter::defaultDensity();
        $volumeM3 = VolumeConverter::tonsToM3((float) $loadVolume, $density);

        // === Данные рейса — атомарны со сменой статуса. changeStatus обёртывает
        // этот метод в DB::transaction для перехода →completed: сбой любого шага
        // → откат статуса + всех записей → самосвал остаётся в 'unloading'
        // (согласованное retryable состояние), а не 'completed' с побитыми
        // счётчиками. Внешние уведомления — в onCompletedNotify (вне транзакции).

        // 1. Завершение рейса
        $trip->update([
            'completed_at' => SimClock::now(),
            'load_volume'  => $loadVolume,
        ]);

        // 2. Закрытие активных пауз
        foreach ($trip->pauses()->whereNull('ended_at')->get() as $pause) {
            $pause->end();
        }

        // 3. Списание топлива за рейс (перенесено из DriverPanel::completeTrip —
        // единая точка для ручного и симулируемого рейса).
        $this->deductFuelForTrip($truck, $trip);

        // 4. Пересчёт empty_run_km, если не сохранён при создании trip
        if ($trip->empty_run_km === null) {
            $this->recalculateEmptyRunForTrip($trip);
        }

        // 5. Пробег и мото-часы
        $this->recordTripMetrics($truck, $trip);

        // 6. Счётчики дампа (delivered_volume — в м³, как zones.volume)
        $dump = $trip->dump;
        if ($dump) {
            $dump->increment('trips_count');
            $dump->increment('delivered_volume', $volumeM3);
        }

        // 7. Объём + качество зоны + закрытие при переполнении
        $zone = $trip->zone;
        if ($zone) {
            // zones.volume инкрементируется в М³ ($volumeM3 = load_volume /
            // rock.density), консистентно с zones.capacity (м³). Масса рейса
            // (load_volume, тонны) идёт ОТДЕЛЬНО в accumulated_mass_t и
            // QualityCalculator (mass-weighted) ниже — там единицы корректны.
            // «Вертушка» — единица ОТОБРАЖЕНИЯ, читается из VolumeConverter
            // (настраивается в админке). Раньше здесь писали тонны в м³-колонку
            // → fill_pct и пороги AnomalyDetection были на смешанных единицах
            // (FIXME закрыт Phase 2; backfill-миграция пересчитала существующие).
            $zone->increment('volume', $volumeM3);
            $zone = $zone->fresh();

            // Усреднение качества руды в зоне (A_c):
            // A_c_new = (M_нак × A_c + m_рейс × F_c) / (M_нак + m_рейс)
            $calc = app(\App\Services\QualityCalculator::class);
            $newAccumulated = $calc->updateAccumulated(
                $zone->current_accumulated ? (array) $zone->current_accumulated : null,
                $trip->quality_snapshot ? (array) $trip->quality_snapshot : null,
                (float) $loadVolume
            );
            $zone->update([
                'current_accumulated' => $newAccumulated,
                'accumulated_mass_t'  => ($zone->accumulated_mass_t ?? 0) + (float) $loadVolume,
            ]);

            // Переполнение → закрыть зону (данные: влияет на будущие назначения).
            // Внешние реакции (broadcast/sync/переназначение) — в onCompletedNotify.
            if ($zone->fresh()->volume >= $zone->capacity) {
                $zone->update(['delivery' => false]);
            }
        }

        // 8. Освобождение mining_order (данные: самосвал больше не привязан к заказу)
        $order = MiningOrder::where('truck_id', $truck->id)->first();
        if ($order) {
            $order->update([
                'truck_id' => null,
                'zone_id'  => null,
            ]);
        }
    }

    /**
     * Внешние уведомления после завершения рейса — best-effort.
     * Вызывается changeStatus ПОСЛЕ DB::transaction (данные уже зафиксированы).
     * Сбой любого шага логируется, но НЕ откатывает завершение рейса.
     */
    protected function onCompletedNotify(Truck $truck): void
    {
        $trip = TruckTrip::where('truck_id', $truck->id)
            ->whereNotNull('completed_at')
            ->latest()
            ->first();
        if (!$trip) {
            return;
        }
        $loadVolume = (float) ($trip->load_volume ?? 0);

        // Лог статистики пауз
        $pauseStats = DB::table('trip_pauses')
            ->where('truck_trip_id', $trip->id)
            ->selectRaw('type, SUM(duration_seconds) as total_seconds')
            ->groupBy('type')
            ->pluck('total_seconds', 'type')
            ->toArray();
        Log::info("Trip {$trip->id} completed", [
            'load_volume'         => $loadVolume,
            'pause_stats'         => $pauseStats,
            'total_pause_seconds' => $trip->getTotalPauseSeconds(),
        ]);

        $dump = $trip->dump;
        if ($dump) {
            Log::info("Dump {$dump->id} updated", [
                'trips_count'      => $dump->trips_count,
                'delivered_volume' => $dump->delivered_volume,
            ]);
        }

        $zone = $trip->zone?->fresh();
        if (!$zone) {
            Log::warning("Trip {$trip->id} completed without zone - volume not added to any zone");
            Log::info("Truck {$truck->id} completed trip, waiting for dispatcher decision");
            return;
        }

        Log::info("Zone {$zone->id} volume updated", [
            'volume_trains'  => $zone->volume,
            'capacity_trains'=> $zone->capacity,
            'added_m3'       => $loadVolume,
            'fill_percent'   => $zone->capacity > 0
                ? round(($zone->volume / $zone->capacity) * 100, 1)
                : 100.0,
        ]);
        Log::info("Zone {$zone->id} quality accumulated", [
            'added_tons'   => $loadVolume,
            'total_mass_t' => round((float) ($zone->accumulated_mass_t ?? 0), 2),
        ]);

        // Переполнение зоны → внешние реакции
        if ($zone->volume >= $zone->capacity) {
            Log::warning("Zone {$zone->id} is FULL — needs berm!", [
                'zone_name' => $zone->name_zone,
                'dump_name' => $zone->dump?->name_dump,
                'volume'    => $zone->volume,
                'capacity'  => $zone->capacity,
            ]);

            try { event(new \App\Events\ZoneNeedsBerm($zone)); }
            catch (\Throwable $e) { Log::error('Failed to broadcast ZoneNeedsBerm: ' . $e->getMessage()); }

            try { app(\App\Services\MiningOrderSyncService::class)->syncAllOrders(); }
            catch (\Throwable $e) { Log::error('syncAllOrders after zone full failed: ' . $e->getMessage()); }

            try { app(\App\Services\RouteAssignmentService::class)->assignRoutesToAllFree(); }
            catch (\Throwable $e) { Log::error('assignRoutesToAllFree after zone full failed: ' . $e->getMessage()); }

            try { event(new \App\Events\RoutesUpdated()); }
            catch (\Throwable $e) { Log::error('RoutesUpdated after zone full failed: ' . $e->getMessage()); }
        }

        // Обваловка: инкремент прогресса активного запроса зоны
        Log::info('onCompleted: проверка обваловки', [
            'truck_id' => $truck->id,
            'zone_id'  => $zone->id,
            'trip_id'  => $trip->id,
        ]);
        try { app(\App\Services\BermService::class)->onTruckUnloaded($truck->id, $zone->id); }
        catch (\Throwable $e) {
            Log::error('BermService::onTruckUnloaded failed: ' . $e->getMessage(), [
                'truck_id' => $truck->id,
                'zone_id'  => $zone->id,
                'trace'    => $e->getTraceAsString(),
            ]);
        }

        // AI: анализ аномалий после завершения рейса
        try {
            app(\App\Services\AnomalyDetectionService::class)->analyzeCompletedTrip($trip->fresh());
            app(\App\Services\AnomalyDetectionService::class)->analyzeZoneFill($zone->fresh());
        } catch (\Throwable $e) {
            Log::error('AnomalyDetection failed: ' . $e->getMessage());
        }

        // notifyDriver — broadcast через Reverb; может быть недоступен.
        if ($truck->driver_id) {
            try { $this->notifyDriver($truck, ['action' => 'route_completed']); }
            catch (\Throwable $e) { Log::error("onCompleted: notifyDriver failed (truck {$truck->id}): " . $e->getMessage()); }
        }

        // НЕ назначаем маршрут автоматически — ждём решения диспетчера.
        Log::info("Truck {$truck->id} completed trip, waiting for dispatcher decision");
    }

    /**
     * Списать топливо за завершённый рейс.
     *
     * Формула (как в прежнем DriverPanel::completeTrip):
     *   totalDistance = distance_km × 1.5  (коэф 0.5 — холостой пробег)
     *   fuelUsed      = (totalDistance / 100) × fuel_consumption
     * Уровень не опускается ниже 0. Пробег/мото-часы учитывает recordTripMetrics()
     * отдельно (через ServiceSchedulingService), поэтому тут только топливо.
     */
    protected function deductFuelForTrip(Truck $truck, TruckTrip $trip): void
    {
        $model = $truck->truckModel;
        if (!$model) {
            return;
        }
        $distance = (float) ($trip->miningOrder?->distance_km ?? 0);
        $totalDistance = $distance * 1.5;
        $fuelConsumption = (float) ($model->fuel_consumption ?? 0);
        if ($totalDistance > 0 && $fuelConsumption > 0) {
            $fuelUsed = ($totalDistance / 100) * $fuelConsumption;
            $truck->fuel_level = max(0, (float) $truck->fuel_level - $fuelUsed);
            $truck->save();
        }
    }

    /**
     * Пересчитать empty_run_km для завершённого trip.
     *
     * Используется когда при создании trip не было данных (empty_run_km = null),
     * но к моменту завершения — данные появились (например, только что назначили
     * сервисную точку, или добавили запись в miner_dump_distances).
     *
     * Берём dump_id ПРЕДЫДУЩЕГО завершённого trip (того, что был ДО текущего)
     * — это и есть стартовая точка для текущего trip. Ищем расстояние от неё
     * до miner_id текущего trip.
     */
    protected function recalculateEmptyRunForTrip(TruckTrip $trip): void
    {
        try {
            // Ищем предыдущий завершённый trip ЭТОГО самосвала
            // (завершённый ДО текущего trip)
            $previousTrip = TruckTrip::where('truck_id', $trip->truck_id)
                ->where('id', '!=', $trip->id)
                ->whereNotNull('completed_at')
                ->where('completed_at', '<', $trip->completed_at ?? now())
                ->orderBy('completed_at', 'desc')
                ->first();

            $startDumpId = null;

            if ($previousTrip && $previousTrip->dump_id) {
                // Самосвал перед этим trip был на previousTrip.dump_id
                $startDumpId = $previousTrip->dump_id;
            } else {
                // Нет предыдущего trip — берём сервисную точку (если есть)
                $startDumpId = \App\Models\Dump::getServicePointId();
            }

            if (!$startDumpId) {
                // Всё ещё нет стартовой точки — не можем рассчитать
                Log::info("recalculateEmptyRunForTrip: нет стартовой точки для trip {$trip->id}", [
                    'truck_id' => $trip->truck_id,
                    'has_previous' => $previousTrip ? 'yes' : 'no',
                ]);
                return;
            }

            // Ищем расстояние от startDumpId до miner_id текущего trip
            $distance = \App\Models\MinerDumpDistance::where('miner_id', $trip->miner_id)
                ->where('dump_id', $startDumpId)
                ->value('distance_km');

            if ($distance === null) {
                Log::warning("recalculateEmptyRunForTrip: нет записи в miner_dump_distances", [
                    'trip_id'     => $trip->id,
                    'miner_id'    => $trip->miner_id,
                    'start_dump_id' => $startDumpId,
                ]);
                return; // Оставляем null
            }

            // Сохраняем пересчитанное значение
            $trip->update(['empty_run_km' => (float) $distance]);

            Log::info("recalculateEmptyRunForTrip: обновлён empty_run_km", [
                'trip_id'        => $trip->id,
                'truck_id'       => $trip->truck_id,
                'miner_id'       => $trip->miner_id,
                'start_dump_id'  => $startDumpId,
                'previous_trip_id' => $previousTrip?->id,
                'empty_run_km'   => (float) $distance,
            ]);
        } catch (\Exception $e) {
            Log::error('recalculateEmptyRunForTrip failed: ' . $e->getMessage(), [
                'trip_id' => $trip->id,
            ]);
        }
    }

    /**
     * Записать метрики рейса (пробег и мото-часы)
     */
    protected function recordTripMetrics(Truck $truck, TruckTrip $trip): void
    {
        $service = app(ServiceSchedulingService::class);

        // Рассчитываем пробег: расстояние туда и обратно
        $distance = $trip->miningOrder?->distance_km ?? 0;

        // Гружёный пробег
        if ($distance > 0) {
            $service->addMileage($truck, $distance, false); // Гружёный
            $service->addMileage($truck, $distance, true);  // Порожний (с коэффициентом)
        }

        // Рассчитываем мото-часы: время от начала до конца рейса минус паузы
        if ($trip->started_at) {
            // SimClock::now(): started_at в демо — сим-время, real-now давал бы
            // отрицательные/огромные мото-минуты.
            $tripDurationMinutes = SimClock::now()->diffInMinutes($trip->started_at);
            $pauseMinutes = (int) ($trip->getTotalPauseSeconds() / 60);
            $workMinutes = max(0, $tripDurationMinutes - $pauseMinutes);

            if ($workMinutes > 0) {
                $service->addMotoMinutes($truck, $workMinutes);
            }

            Log::info("Trip metrics recorded", [
                'truck_id' => $truck->id,
                'distance_km' => $distance * 2, // Туда и обратно
                'work_minutes' => $workMinutes,
                'new_mileage' => $truck->fresh()->mileage,
                'new_moto_hours' => $truck->fresh()->moto_hours,
                'moto_hours_since_to' => round($truck->fresh()->moto_minutes_since_to / 60, 1),
            ]);
        }
    }

    protected function onFree(Truck $truck): void
    {
        // Возврат в работу после плановой остановки: внерейсовая пауза
        // (заправка/ТО) закрывается здесь (в демо fueling → free). Сам «free» —
        // переходное состояние между рейсами, отдельной паузой не считается.
        $this->endTruckPause($truck);

        // Грузовик в отстое - не назначаем маршрут автоматически
        Log::info("Truck {$truck->id} is now in standby (free)");
    }

    /**
     * Обработчик перехода в статус to_miner - назначение маршрута
     */
    protected function onToMiner(Truck $truck, array $context = []): void
    {
        Log::info("Truck {$truck->id} getting route assignment", $context);

        // Назначен маршрут = возврат в работу: закрываем внерейсовую паузу
        // (заправка/ТО могли перейти сразу в to_miner, минуя free).
        $this->endTruckPause($truck);

        // Назначаем маршрут
        $this->assignmentService->assignForTruck($truck);

        if ($truck->driver_id) {
            $this->notifyDriver($truck, [
                'action' => 'route_assigned',
            ]);
        }
    }

    protected function onPlannedStop(Truck $truck, string $type, ?\Carbon\Carbon $actionAt = null): void
    {
        $this->assignmentService->cancelCurrentTrip($truck);

        // Плановая остановка самосвала (заправка/ТО) = простой ВНЕ рейса:
        // активного truck_trip в этот момент нет → пауза с truck_trip_id = null.
        // Закроется при возврате в работу (onFree / onToMiner).
        $this->startTruckPause(
            $truck,
            match ($type) {
                'fueling'     => TripPauseType::Fueling,
                'maintenance' => TripPauseType::Maintenance,
                default       => TripPauseType::Other,
            },
            $type,
            $actionAt,
        );

        $order = MiningOrder::where('truck_id', $truck->id)->first();

        if ($order) {
            $order->update([
                'truck_id' => null,
                'zone_id' => null,
            ]);
        }

        if ($truck->driver_id) {
            $this->notifyDriver($truck, [
                'action' => 'planned_stop',
                'type'   => $type,
            ]);
        }
    }

    protected function onWaitingLoading(Truck $truck, array $context = []): void
    {
        Log::info("Truck {$truck->id} waiting for loading", $context);

        // Очередь на погрузке — это простой рейса: фиксируем паузу
        // (TripPauseType::WaitingLoading), чтобы она попала в аналитику
        // «Простои по типам». Закроется в onLoading (endActivePause).
        // Если уже есть активная пауза (поломка/задержка) — startPause
        // вернёт её как есть (двойных пауз не будет).
        $trip = $this->getActiveTrip($truck);
        if ($trip) {
            $this->startPause($trip, TripPauseType::WaitingLoading);
        }
    }

    protected function onWaitingUnloading(Truck $truck, array $context = []): void
    {
        Log::info("Truck {$truck->id} waiting for unloading", $context);

        // Очередь на выгрузке — аналогично: пауза WaitingUnloading,
        // закроется в onUnloading (endActivePause).
        $trip = $this->getActiveTrip($truck);
        if ($trip) {
            $this->startPause($trip, TripPauseType::WaitingUnloading);
        }
    }

    protected function onUnloading(Truck $truck, array $context = []): void
    {
        $trip = $this->getActiveTrip($truck);

        if ($trip) {
            // Начали выгружаться — простой «ожидание выгрузки» окончен
            // (пауза открыта в onWaitingUnloading).
            $this->endActivePause($trip);

            // НЕ затираем существующий unloading_started_at: в демо
            // stampTripTimes('unloading') уже поставил ИДЕАЛЬНОЕ сим-время
            // прибытия (loaded_at + расстояние/20) ДО смены статуса — по этой
            // паре стампов считается скорость перевозки. Фактический
            // SimClock::now() содержит очереди/квантование тактов, и при
            // затирании перевозка раздувалась → скорость по маршрутам
            // 0.1–13 км/ч вместо ~20. Ставим только если пусто (ручной режим:
            // unloading_started_at всегда null → SimClock::now() = now()).
            if (!$trip->unloading_started_at) {
                $trip->update(['unloading_started_at' => SimClock::now()]);
            }

            Log::info("Truck {$truck->id} started unloading", [
                'trip_id' => $trip->id,
                'transporting_seconds' => $trip->getTransportingSeconds(),
            ]);
        }
    }

    protected function onDelayed(Truck $truck, array $context = []): void
    {
        $trip = $this->getActiveTrip($truck);

        // Маппинг причины из UI на тип паузы
        $reasonMap = [
            'traffic'           => TripPauseType::Traffic,
            'road_works'        => TripPauseType::RoadWorks,
            'weather'           => TripPauseType::Weather,
            'waiting_loading'   => TripPauseType::WaitingLoading,
            'waiting_unloading' => TripPauseType::WaitingUnloading,
            'technical'         => TripPauseType::Other,
            'other'             => TripPauseType::Other,
        ];

        $pauseType = $reasonMap[$context['reason'] ?? 'other'] ?? TripPauseType::Other;

        Log::info("Truck {$truck->id} delayed in transit", [
            'context' => $context,
            'pause_type' => $pauseType,
        ]);

        // Начинаем паузу (с момента клика при replay из офлайн-очереди)
        if ($trip) {
            $this->startPause($trip, $pauseType, $context['reason'] ?? null, $this->contextActionAt($context));
        }
    }
}