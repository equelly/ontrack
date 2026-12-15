<?php

namespace App\Livewire\Traits\Dispatcher;

use App\Enums\Truck\TruckStatus;
use App\Models\MiningOrder;
use App\Models\Truck;
use App\Services\Demo\SimClock;
use App\Services\TruckStatusService;
use Illuminate\Support\Facades\Log;
use Livewire\Attributes\On;

trait WithTrucks
{
    /**
     * Парк самосвалов с моделями, драйверами и активными рейсами.
     *
     * Ленивый getter — вычисляется при первом обращении $this->trucks.
     * Кешируется на время HTTP-запроса (Livewire getter cache).
     * Сброс cache — через unset($this->trucks) в loadData().
     */
    public function getTrucksProperty()
    {
        return Truck::with(['truckModel', 'driver', 'trips' => function ($q) {
            $q->whereNull('completed_at')
                ->with([
                    'rock',
                    'zone',
                    'zone.rocks',
                    'miner.rocks',
                    'miner.currentRock',
                    'dump',
                    'miningOrder.rock',
                    // ВСЕ паузы (включая завершённые): колонка «Время» вычитает
                    // длительность завершённых пауз из времени рейса. Раньше
                    // грузились только активные → data-pause-seconds всегда 0 →
                    // после закрытия паузы таймер «доскакивал» вверх.
                    'pauses',
                ])
                ->latest();
        }])->orderBy('number')->get();
    }

    /**
     * ID зон, которые сейчас под обваловкой — для отметки в таблице самосвалов.
     */
    public function getBermZoneIdsProperty(): array
    {
        return \App\Models\BermRequest::active()->pluck('zone_id')->toArray();
    }

    public function getFreeTrucksCountProperty(): int
    {
        // Доступны для назначения = все кроме breakdown
        return $this->trucks->where('status', '!=', TruckStatus::Breakdown)->count();
    }

    public function getWorkingTrucksCountProperty(): int
    {
        // В работе = все кроме free, completed, breakdown
        return $this->trucks->whereNotIn('status', [TruckStatus::Free, TruckStatus::Completed, TruckStatus::Breakdown])->count();
    }

    /**
     * Диагностика причин, по которым свободные самосвалы не получили маршрут.
     *
     * Возвращает массив вида:
     *   [truck_id => ['primary_reason' => 'miner_not_working', 'summary' => [...], 'orders' => [...]]]
     *
     * Используется в шаблоне trucksTab для показа причины под бейджем статуса.
     * Кешируется на один render — вычисляется только один раз.
     */
    public function getTruckDiagnosticsProperty(): array
    {
        // Берём только свободные самосвалы (у них нет активного trip)
        $freeTrucks = $this->trucks->whereIn('status', ['free', 'completed']);

        if ($freeTrucks->isEmpty()) {
            return [];
        }

        $routeService = app(\App\Services\RouteAssignmentService::class);
        $diagnostics = [];

        foreach ($freeTrucks as $truck) {
            try {
                $diag = $routeService->diagnoseForTruck($truck);
                if (!$diag['can_assign']) {
                    $diagnostics[$truck->id] = $diag;
                }
            } catch (\Exception $e) {
                // Тихо логируем, не роняем панель диспетчера
                \Illuminate\Support\Facades\Log::error('Truck diagnostics failed', [
                    'truck_id' => $truck->id,
                    'error' => $e->getMessage(),
                ]);
            }
        }

        return $diagnostics;
    }

    public function getFreeTrucksProperty()
    {
        // Грузовики, которым можно назначить маршрут: все кроме breakdown
        return $this->trucks->where('status', '!=', TruckStatus::Breakdown);
    }

    /**
     * Грузовики уже загруженные (нужна только зона разгрузки)
     */
    public function getLoadedTruckStatuses(): array
    {
        return ['waiting_unloading', 'transporting'];
    }

    /**
     * Проверить, что выбранный грузовик уже загружен
     */
    public function isSelectedTruckLoaded(): bool
    {
        if (!$this->selectedTruckId) {
            return false;
        }

        // Загружаем грузовик заново с актуальными данными
        $truck = Truck::with(['trips' => function ($q) {
            $q->whereNull('completed_at')
                ->with(['rock', 'miner.currentRock'])
                ->latest();
        }])->find($this->selectedTruckId);

        if (!$truck) {
            return false;
        }

        $isLoaded = in_array($this->truckStatusValue($truck->status), $this->getLoadedTruckStatuses());

        return $isLoaded;
    }

    /**
     * Получить данные загруженного грузовика для отображения
     */
    public function getLoadedTruckInfoProperty(): ?array
    {
        if (!$this->selectedTruckId) {
            return null;
        }

        $truck = Truck::with(['trips' => function ($q) {
            $q->whereNull('completed_at')
                ->with(['rock', 'miner.currentRock', 'dump'])
                ->latest();
        }])->find($this->selectedTruckId);

        if (!$truck || !in_array($this->truckStatusValue($truck->status), $this->getLoadedTruckStatuses())) {
            return null;
        }

        $trip = $truck->trips->first();
        if (!$trip) {
            return null;
        }

        // Определяем породу
        $rock = $trip->rock;
        if (!$rock && $trip->miner) {
            $rock = $trip->miner->currentRock;
        }

        return [
            'truck' => $truck,
            'trip' => $trip,
            'rock' => $rock,
            'rock_id' => $rock?->id,
            'miner_name' => $trip->miner?->name_miner,
            'rock_name' => $rock?->name_rock,
            'load_volume' => $trip->load_volume ?? $truck->current_load,
            'dump_id' => $trip->dump_id,
        ];
    }

    #[On('echo:dispatcher,.truck-updated')]
    public function onTruckUpdated(): void
    {
        $this->loadData();
    }

    /**
     * Статус самосвала строкой (enum → value): для строковых сравнений и подстановок
     */
    private function truckStatusValue($status): ?string
    {
        return $status instanceof TruckStatus ? $status->value : $status;
    }

    // =========================================
    // ПРИНУДИТЕЛЬНАЯ СМЕНА СТАТУСА
    // =========================================

    public function openForceStatusModal(int $truckId): void
    {
        $this->forceStatusTruckId = $truckId;

        // По умолчанию — «Вернуться к прежнему статусу» (before_breakdown), если
        // самосвал в поломке/задержке. Иначе кнопка «Изменить» заблокирована
        // (forceStatusNew=null), хотя селект первым показывает опцию «Вернуться к…» —
        // и диспетчеру приходится идти через другой статус, чтобы активировать кнопку.
        $truck = Truck::find($truckId);
        $current = $this->truckStatusValue($truck?->status);
        $prev = $truck?->before_breakdown;
        $this->forceStatusNew = (in_array($current, ['breakdown', 'delayed'], true) && $prev) ? $prev : null;
    }

    public function closeForceStatusModal(): void
    {
        $this->forceStatusTruckId = null;
        $this->forceStatusNew = null;
    }

    public function forceChangeStatus(?int $truckId = null, ?string $status = null, ?string $clientActionAt = null): void
    {
        // Явные аргументы (JS-сабмит онлайн / replay офлайн-очереди) важнее
        // свойств компонента (классический wire:click без аргументов)
        $truckId ??= $this->forceStatusTruckId;
        $status ??= $this->forceStatusNew;
        if (!$truckId || !$status) {
            // «Оставить текущий» = пустой выбор: тихо закрываем модалку
            $this->closeForceStatusModal();
            return;
        }

        $truck = Truck::find($truckId);
        if (!$truck) {
            $this->dispatch('notify', ['type' => 'error', 'message' => 'Самосвал не найден']);
            return;
        }

        $oldStatus = $this->truckStatusValue($truck->status);
        $target = $status;
        $previousStatus = $truck->before_breakdown;

        // Идемпотентность: целевой статус уже установлен (повторный клик /
        // replay из кэша после обрыва связи) — ничего не трогаем, friendly-тост
        if ($target === $oldStatus) {
            $label = $this->available_statuses[$target]
                ?? (TruckStatus::tryFrom($target)?->label() ?? $target);
            $this->closeForceStatusModal();
            $this->dispatch('notify', [
                'type'    => 'info',
                'message' => "Статус {$truck->number} уже: {$label}",
            ]);
            return;
        }

        try {
            if ($oldStatus === 'breakdown' && $target === 'free') {
                // Поломка → отстой: сервис отменит рейс (пауза, объём 0, заявка),
                // но оставит самосвал в поломке до устранения — диспетчер явным
                // решением выводит его в отстой (лог + broadcast через changeStatus).
                $service = app(TruckStatusService::class);
                $service->resolveBreakdown($truck, false);
                $truck->refresh();
                if ($this->truckStatusValue($truck->status) === 'breakdown') {
                    $service->changeStatus($truck, 'free', [
                        'force'  => true,
                        'reason' => 'dispatcher',
                        'client_action_at' => $clientActionAt,
                    ]);
                }
            } elseif ($oldStatus === 'breakdown' && $target === $previousStatus) {
                // «Вернуться к …» из поломки: пауза закрывается, рейс продолжается
                app(TruckStatusService::class)->resolveBreakdown($truck, true);
            } elseif ($oldStatus === 'delayed' && $target === $previousStatus) {
                // «Вернуться к …» из задержки
                app(TruckStatusService::class)->resumeFromDelay($truck);
            } else {
                // «В отстой» из работающего статуса: onFree рейс не закрывает —
                // закрываем сами, по образцу отмены в resolveBreakdown
                // (паузы закрыты, объём не начисляется, заявка освобождена)
                $capturedMinerId = null;
                if ($target === 'free') {
                    $activeTrip = $truck->trips()->whereNull('completed_at')->latest('id')->first();
                    // Захватываем miner_id ДО отмены рейса: ниже completed_at
                    // закроет рейс, и notifyDispatcher внутри changeStatus не найдёт
                    // активный trip → экскаваторщик не получит обновление. Передадим
                    // захваченный id явно через context (см. changeStatus).
                    $capturedMinerId = $activeTrip?->miner_id;
                    if ($activeTrip) {
                        foreach ($activeTrip->pauses()->whereNull('ended_at')->get() as $pause) {
                            $pause->end();
                        }
                        $activeTrip->update([
                            'completed_at' => SimClock::now(),
                            'load_volume'  => 0,
                        ]);
                        MiningOrder::where('truck_id', $truck->id)->update([
                            'truck_id' => null,
                            'zone_id'  => null,
                        ]);
                    }
                }

                // Основной путь через сервис: паузы, before_breakdown, broadcast
                app(TruckStatusService::class)->changeStatus($truck, $target, [
                    'force'  => true, // диспетчер принудительно — граф переходов не проверяем
                    'reason' => 'dispatcher',
                    // Время клика из офлайн-очереди (ISO): пауза начнётся с него,
                    // а не с момента replay после восстановления связи
                    'client_action_at' => $clientActionAt,
                    // При →free рейс отменён выше → getActiveTrip вернёт null.
                    // Явный miner_id нужен, чтобы экскаваторщик получил .truck-updated
                    // и убрал самосвал из очереди. Для прочих статусов null →
                    // notifyDispatcher возьмёт miner_id из активного рейса сам.
                    'miner_id' => $capturedMinerId ?? null,
                ]);
            }
        } catch (\Throwable $e) {
            Log::error('DISPATCHER FORCE STATUS CHANGE failed', [
                'truck_id'   => $truck->id,
                'old_status' => $oldStatus,
                'new_status' => $target,
                'error'      => $e->getMessage(),
            ]);
            $this->dispatch('notify', [
                'type'    => 'error',
                'message' => "Не удалось изменить статус: {$e->getMessage()}",
            ]);
            return;
        }

        Log::warning('DISPATCHER FORCE STATUS CHANGE', [
            'truck_id'     => $truck->id,
            'truck_number' => $truck->number,
            'old_status'   => $oldStatus,
            'new_status'   => $target,
        ]);

        $this->closeForceStatusModal();
        $this->loadData();

        // Уведомление с человеческими подписями, а не сырыми ключами статусов
        $oldLabel = $oldStatus ? (TruckStatus::tryFrom($oldStatus)?->label() ?? $oldStatus) : '';
        $newLabel = $this->available_statuses[$target]
            ?? (TruckStatus::tryFrom($target)?->label() ?? $target);

        $this->dispatch('notify', [
            'type'    => 'warning',
            'message' => "Статус {$truck->number} изменён: {$oldLabel} → {$newLabel}",
        ]);
    }

    public function getAvailableStatusesProperty(): array
    {
        return [
            'free' => 'В отстое',
            'completed' => 'Ожидает назначения',
            'to_miner' => 'К забою',
            'loading' => 'Погрузка',
            'transporting' => 'Перевозка',
            'unloading' => 'Разгрузка',
            'breakdown' => 'Поломка',
            'delayed' => 'Задержка',
        ];
    }
}