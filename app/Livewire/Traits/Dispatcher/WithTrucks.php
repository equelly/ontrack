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
        // В работе = весь парк, ГОТОВЫЙ к работе: не в ремонте (breakdown)
        // и не в обслуживании (maintenance). Свободные (В отстое) и ожидающие
        // назначения (completed) — это работоспособный парк, считаются;
        // в рейсе/задержки/заправка — тоже.
        return $this->trucks->whereNotIn('status', [TruckStatus::Breakdown, TruckStatus::Maintenance])->count();
    }

    /**
     * Единая карта человекочитаемых подписей статусов самосвала для
     * панели диспетчера (таблица + модалка смены статуса + офлайн-модалка).
     *
     * ДО: таблица и модалка держали СВОИ неполные копии — в модалке не было
     * completed/maintenance/fueling/service, и «Оставить "..."» показывало
     * сырой ключ из БД (например «Оставить "completed"» вместо
     * «Оставить "Ожидает назначения"»). Теперь карта одна — на все 13
     * статусов enum; тест проверяет полноту против TruckStatus::values().
     */
    public function getStatusLabelsProperty(): array
    {
        return [
            'free'              => ['label' => 'В отстое',             'color' => 'slate',   'icon' => 'fa-parking'],
            'completed'         => ['label' => 'Ожидает назначения',   'color' => 'emerald', 'icon' => 'fa-check-circle'],
            'to_miner'          => ['label' => 'К забою',               'color' => 'cyan',    'icon' => 'fa-arrow-right'],
            'loading'           => ['label' => 'Погрузка',             'color' => 'amber',   'icon' => 'fa-truck-loading'],
            'transporting'      => ['label' => 'Перевозка',            'color' => 'blue',    'icon' => 'fa-truck'],
            'unloading'         => ['label' => 'Разгрузка',            'color' => 'slate',   'icon' => 'fa-truck-unload'],
            'breakdown'         => ['label' => 'Поломка',               'color' => 'red',    'icon' => 'fa-wrench'],
            'delayed'           => ['label' => 'Задержка',             'color' => 'amber',   'icon' => 'fa-clock'],
            'waiting_loading'   => ['label' => 'Ожидает погрузки',     'color' => 'amber',   'icon' => 'fa-hourglass-half'],
            'waiting_unloading' => ['label' => 'Ожидает разгрузки',    'color' => 'red',     'icon' => 'fa-exclamation-triangle'],
            'maintenance'       => ['label' => 'Обслуживание',         'color' => 'purple',  'icon' => 'fa-tools'],
            'fueling'           => ['label' => 'Заправка',             'color' => 'cyan',    'icon' => 'fa-gas-pump'],
            'service'           => ['label' => 'Сервис',                'color' => 'purple',  'icon' => 'fa-cog'],
        ];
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
     * Карточка загруженного грузовика для отображения.
     * НЕ делает DB-запрос: геттер читается на КАЖДОМ рендере, и в
     * демо-смене живой расчёт менял содержимое amber-блока под морф —
     * вкладка «Назначить» перестраивалась и <select> «Самосвал»
     * «пропадал» (дети карточки без wire:key морфились по позициям,
     * lookahead в morph у Livewire выключен). Возвращает замороженную
     * карточку; свежий расчёт — только в точках фиксации:
     * updatedSelectedTruckId, refreshBackgroundData (после blur),
     * pruneAssignSelection (см. MainDispatcherPanel::frozenLoadedTruckInfo).
     */
    public function getLoadedTruckInfoProperty(): ?array
    {
        return $this->frozenLoadedTruckInfo;
    }

    /**
     * Свежий расчёт карточки (DB-запрос) — для точек фиксации заморозки.
     * Возвращает только скаляры: модели truck/trip/rock не сериализуем
     * в snapshot замороженного свойства (blade читает miner_name/load_volume).
     */
    public function computeLoadedTruckInfo(): ?array
    {
        if (!$this->selectedTruckId) {
            return null;
        }

        // Загружаем грузовик заново с актуальными данными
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
        // Главный broadcast-канал (Reverb): летит на КАЖДОЕ обновление
        // самосвала — в смене это несколько событий в минуту. Без guard
        // открытый <select> «Самосвал» на вкладке «Назначить» морфится
        // и закрывается, выбор сбрасывается (см. MainDispatcherPanel::
        // refreshBackgroundData / assignSelectActive).
        $this->refreshBackgroundData();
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