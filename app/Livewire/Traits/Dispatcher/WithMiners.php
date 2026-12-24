<?php

namespace App\Livewire\Traits\Dispatcher;


use App\Models\Miner;
use App\Models\MinerDumpDistance;
use App\Services\MinerStatusService;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Log;
use Livewire\Attributes\On;

trait WithMiners
{
    /**
     * Забои с породами и текущей породой.
     * Ленивый getter — вычисляется при первом обращении $this->miners.
     */
    public function getMinersProperty()
    {
        // orderBy('id') — детерминированный порядок: строки не «прыгают» при realtime-обновлениях
        return Miner::with(['rocks', 'currentRock'])->orderBy('id')->get();
    }

    /**
     * ID забоев с хотя бы одной записью расстояния до отвала
     * (miner_dump_distances). У остальных маршрут «забой→отвал»
     * рассчитать невозможно: система распределения блокирует такие
     * пары (RouteAssignmentService: NO_DISTANCE_DATA), а вкладка
     * «Забои» помечает их красным бейджем «нет расстояний».
     */
    public function getMinersWithDistancesProperty()
    {
        return MinerDumpDistance::distinct()->pluck('miner_id');
    }

    /**
     * Готовность зон к приёму ТЕКУЩЕЙ породы каждого забоя (вкладка «Забои»).
     *
     * Сопоставляем породу забоя (current_rock_id) с породами зон (rock_zone):
     *  • no_zones   — ни одна зона породу не принимает → в «В работе» бейдж
     *                 «нет зоны», в «Рекомендации» — «подготовить зону»;
     *  • unprepared — зоны с породой есть, но ВСЕ не подготовлены (delivery=false)
     *                 → в «Рекомендации» — «подготовить: <названия зон>»;
     *  • ready      — есть подготовленная (delivery=true) зона с этой породой;
     *  • no_rock    — у забоя не выбрана текущая порода — логика не применяется.
     *
     * Зоны берём из существующего геттера $this->zones (Zone::with('rocks')),
     * отдельного SQL нет. Объём зон не учитываем — только приём породы и delivery.
     */
    public function getMinerZoneReadinessProperty(): array
    {
        $zones = $this->zones;

        $readiness = [];
        foreach ($this->miners as $miner) {
            $rockId = $miner->current_rock_id;

            if (!$rockId) {
                $readiness[$miner->id] = ['status' => 'no_rock', 'rock' => null, 'names' => []];
                continue;
            }

            // Зоны, принимающие текущую породу забоя
            $matching = $zones->filter(fn ($zone) => $zone->rocks->contains('id', $rockId));

            if ($matching->isEmpty()) {
                $readiness[$miner->id] = [
                    'status' => 'no_zones',
                    'rock'   => $miner->currentRock?->name_rock,
                    'names'  => [],
                ];
            } elseif ($matching->every(fn ($zone) => !$zone->delivery)) {
                $readiness[$miner->id] = [
                    'status' => 'unprepared',
                    'rock'   => $miner->currentRock?->name_rock,
                    'names'  => $matching->pluck('name_zone')->values()->all(),
                ];
            } else {
                $readiness[$miner->id] = [
                    'status' => 'ready',
                    'rock'   => $miner->currentRock?->name_rock,
                    'names'  => [],
                ];
            }
        }

        return $readiness;
    }

    public function getActiveMinersCountProperty(): int
    {
        return $this->miners->where('status', 'active')->count();
    }

    public function getBreakdownCountProperty(): int
    {
        return $this->trucks->where('status', 'breakdown')->count();
    }

    /**
     * Количество забоев в поломке
     */
    public function getMinerBreakdownCountProperty(): int
    {
        return $this->miners->where('status', 'breakdown')->count();
    }

    /**
     * Количество забоев в задержке (вспомогательные работы, НЕ breakdown).
     */
    public function getMinerDelayedCountProperty(): int
    {
        return $this->miners
            ->whereIn('status', ['maintenance', 'face_dismantling', 'access_setup', 'relocation'])
            ->count();
    }

    /**
     * Активные экскаваторы с породой в забое
     */
    public function getActiveMinersWithRockProperty()
    {
        // Фильтруем по status=active (поле active убрано как наследие)
        return $this->miners
            ->filter(fn($m) => $m->status === Miner::STATUS_ACTIVE && ($m->currentRock || $m->rocks->isNotEmpty()))
            ->values();
    }

    #[On('miner-productivity-updated')]
    public function onMinerProductivityUpdated(array $data): void
    {
        // Обновляем данные о забоях — только вне выбора самосвала: re-render
        // со свежим списком морфит вкладку «Назначить» и сносит открытый
        // <select>. Данные догонят на ближайшем poll/событии после blur
        // (assignSelectActive — см. MainDispatcherPanel::refreshBackgroundData).
        if (!$this->assignSelectActive) {
            $this->miners = Miner::with(['rocks', 'currentRock'])->orderBy('id')->get();
        }

        // Отправляем уведомление
        $minerName = $data['miner_name'] ?? "Забой #{$data['miner_id']}";
        $this->dispatch('notify', [
            'type' => 'info',
            'message' => "Обновлено время погрузки забоя «{$minerName}»: {$data['target_load_time']} сек",
        ]);
    }

    // =========================================
    // УПРАВЛЕНИЕ ЗАБОЯМИ
    // =========================================
    // Раньше тут был метод toggleMinerStatus() — переключал булево поле `active`.
    // Поле убрано как наследие. Управление статусом забоя — через setStatus()
    // (status: active / maintenance / breakdown / ...).

    /**
     * Открыть модальное окно смены статуса забоя
     */
    public function openMinerStatusModal(int $minerId): void
    {
        $miner = Miner::find($minerId);
        if ($miner) {
            $this->editMinerStatusId = $minerId;
            $this->editMinerStatusNew = $miner->status;
            $this->showMinerWarning = false;
            $this->minerStatusWarning = null;
            $this->minerSafetyCheck = null;
        }
    }

    /**
     * Закрыть модальное окно смены статуса забоя
     */
    public function closeMinerStatusModal(): void
    {
        $this->editMinerStatusId = null;
        $this->editMinerStatusNew = null;
        $this->showMinerWarning = false;
        $this->minerStatusWarning = null;
        $this->minerSafetyCheck = null;
    }

    /**
     * Сохранить новый статус забоя
     */
    public function setMinerStatus(): void
    {
        if (!$this->editMinerStatusId || !$this->editMinerStatusNew) {
            return;
        }

        $miner = Miner::find($this->editMinerStatusId);
        if (!$miner) {
            $this->dispatch('notify', ['type' => 'error', 'message' => 'Забой не найден']);
            return;
        }

        // Остановка активного забоя: сначала проверяем, куда перенаправить самосвалы
        if (
            !$this->showMinerWarning
            && $miner->isWorking()
            && $this->editMinerStatusNew !== Miner::STATUS_ACTIVE
        ) {
            $safetyCheck = app(MinerStatusService::class)->canSafelyStop($miner);
            if (!($safetyCheck['safe'] ?? true)) {
                $this->showMinerWarning = true;
                $this->minerStatusWarning = $safetyCheck['warning'] ?? $safetyCheck['reason'] ?? null;
                $this->minerSafetyCheck = $safetyCheck;
                return; // ждём «Всё равно остановить» или «Отменить»
            }
        }

        $this->applyMinerStatus($miner);
    }

    /**
     * «Всё равно остановить»: применить выбранный статус без проверки последствий
     */
    public function forceMinerStatus(): void
    {
        $this->showMinerWarning = false;
        $this->minerStatusWarning = null;
        $this->minerSafetyCheck = null;

        if (!$this->editMinerStatusId || !$this->editMinerStatusNew) {
            $this->closeMinerStatusModal();
            return;
        }

        $miner = Miner::find($this->editMinerStatusId);
        if ($miner) {
            $this->applyMinerStatus($miner);
        } else {
            $this->closeMinerStatusModal();
        }
    }

    /**
     * «Отменить» в режиме предупреждения
     */
    public function cancelMinerStatusChange(): void
    {
        $this->closeMinerStatusModal();
    }

    /**
     * Применить смену статуса (переназначение маршрутов, уведомление)
     */
    private function applyMinerStatus(Miner $miner): void
    {
        $oldStatus = $miner->status;

        try {
            $statusService = app(MinerStatusService::class);
            $result = $statusService->changeStatus($miner, $this->editMinerStatusNew, Auth::id());

            if ($result['success']) {
                $this->closeMinerStatusModal();
                $this->loadData();

                $this->dispatch('notify', [
                    'type' => in_array($this->editMinerStatusNew, \App\Domain\MinerStatus::delayedStatuses()) ? 'warning' : 'success',
                    'message' => "Статус забоя {$miner->name_miner}: {$miner->getStatusLabel()}",
                ]);

                // === EVENT-DRIVEN: пересмотр маршрутов при остановке/запуске забоя ===
                $wasActive = in_array($oldStatus, [Miner::STATUS_ACTIVE]) || $oldStatus === 'active';
                $isActive = in_array($this->editMinerStatusNew, [Miner::STATUS_ACTIVE]) || $this->editMinerStatusNew === 'active';

                if ($wasActive && !$isActive) {
                    // Забой ОСТАНОВЛЕН → деактивировать маршруты + переназначить самосвалы
                    $this->onMinerStopped($miner->id);
                } elseif (!$wasActive && $isActive) {
                    // Забой ЗАПУЩЕН → создать пары + оптимизация (если auto)
                    $this->onMinerStarted($miner->id);
                }
            } else {
                $this->dispatch('notify', ['type' => 'error', 'message' => $result['message']]);
            }
        } catch (\Exception $e) {
            Log::error('setMinerStatus failed', ['error' => $e->getMessage()]);
            $this->dispatch('notify', ['type' => 'error', 'message' => 'Ошибка: ' . $e->getMessage()]);
        }
    }

    /**
     * Список всех статусов забоя
     */
    public function getMinerStatusesProperty(): array
    {
        return Miner::getAllStatuses();
    }

    /**
     * Список типов пауз забоя для фильтра
     */
    public function getMinerDelayStatusesProperty(): array
    {
        return \App\Models\MinerPause::types();
    }

    /**
     * Статистика по простоям забоев
     */
    public function getMinerDelaysProperty(): array
    {
        $query = \App\Models\MinerPause::with(['miner'])
            ->orderBy('started_at', 'desc');

        // Период
        $periodLabel = 'За смену';
        switch ($this->pausePeriod) {
            case 'today':
                $query->whereDate('started_at', today());
                $periodLabel = 'За сегодня';
                break;
            case 'week':
                $query->where('started_at', '>=', now()->subWeek());
                $periodLabel = 'За неделю';
                break;
            case 'month':
                $query->where('started_at', '>=', now()->subMonth());
                $periodLabel = 'За месяц';
                break;
            default: // shift
                // Для смены берём последние 12 часов (покрывает ночную смену)
                // или от начала дня если сейчас день
                $shiftStart = now()->subHours(12);
                if ($shiftStart->isYesterday()) {
                    // Если смена началась вчера, берём с этого времени
                    $query->where('started_at', '>=', $shiftStart);
                } else {
                    // Иначе берём с начала дня
                    $query->where('started_at', '>=', now()->startOfDay());
                }
                $periodLabel = 'За смену';
        }

        // Фильтр по типу статуса
        if (!empty($this->minerPauseTypes)) {
            $query->whereIn('type', $this->minerPauseTypes);
        }

        $pauses = $query->get();

        // Группируем по типу
        $byStatus = $pauses->groupBy('type')->map(function ($group, $type) {
            $totalSeconds = $group->sum(function ($p) {
                return $p->getCurrentDuration();
            });
            return [
                'status' => $type,
                'label' => \App\Models\MinerPause::typeLabel($type),
                'count' => $group->count(),
                'total_minutes' => round($totalSeconds / 60),
                'total_formatted' => $this->formatMinutes(round($totalSeconds / 60)),
            ];
        })->values();

        $totalSeconds = $pauses->sum(fn($p) => $p->getCurrentDuration());
        $totalMinutes = round($totalSeconds / 60);

        return [
            'pauses' => $pauses,
            'total_count' => $pauses->count(),
            'total_minutes' => $totalMinutes,
            'total_formatted' => $this->formatMinutes($totalMinutes),
            'active_count' => $pauses->whereNull('ended_at')->count(),
            'by_status' => $byStatus,
            'period_label' => $periodLabel,
        ];
    }
}