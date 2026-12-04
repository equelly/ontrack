<?php

namespace App\Livewire\Traits\Driver;

use App\Models\AiAlert;
use App\Models\Truck;

/**
 * AI-алерты водителя — «Аномалии рейса» (truck_anomaly) и «Риск поломки»
 * (maintenance_predict) для самосвалов, на которых ездит данный водитель.
 *
 * Диспетчер и мастер эти алерты НЕ видят (исключены AiAlert::DRIVER_ONLY_TYPES
 * в их трейтах App\Livewire\Traits\Dispatcher\WithAlerts и .../Master\WithAlerts)
 * — уведомление направляется напрямую водителю, к которому относится алерт.
 *
 * Привязка алерт→водитель: ai_alerts.entity_type='truck' + entity_id=truck_id,
 * а Truck.driver_id → User.id. Берём все самосвалы водителя (driver_id = auth id,
 * плюс текущий выбранный в панели и сохранённый в session) — чтобы увидеть
 * алерты и по технике, на которой водитель ездил ранее.
 *
 * Без миграций: колонки получателя в ai_alerts нет, маршрутизация выводится из
 * entity_id → Truck.driver_id. Надёжно для текущего водителя самосвала.
 */
trait WithAlerts
{
    /**
     * ID самосвалов водителя (driver_id = auth id + truck_id + session selected).
     * Мемо на один цикл рендера — counts/recent зовут оба.
     */
    protected function driverTruckIds(): array
    {
        // Мемо (Livewire переинициализирует компонент на запрос — кеш живёт до конца рендера).
        static $cache = null;
        if ($cache !== null) {
            return $cache;
        }

        $user = auth()->user();
        if (!$user) {
            return $cache = [];
        }

        $ids = Truck::where('driver_id', $user->id)->pluck('id')->all();

        if (!empty($user->truck_id) && !in_array((int) $user->truck_id, $ids, true)) {
            $ids[] = (int) $user->truck_id;
        }

        $saved = session('selected_truck_id');
        if ($saved && !in_array((int) $saved, $ids, true)) {
            $ids[] = (int) $saved;
        }

        return $cache = array_map('intval', $ids);
    }

    /**
     * Базовый запрос: активные алерты водителя (Аномалия рейса + Риск поломки)
     * по самосвалам водителя. Каждый вызов строит свежий Builder (AiAlert::active()).
     */
    protected function driverAnomalyAlertsQuery()
    {
        return AiAlert::active()
            ->whereIn('type', AiAlert::DRIVER_ONLY_TYPES)
            ->where('entity_type', 'truck')
            ->whereIn('entity_id', $this->driverTruckIds());
    }

    /**
     * Количество новых (непросмотренных) аномалий рейса водителя — для бейджа.
     */
    public function getNewAlertsCountProperty(): int
    {
        if (empty($this->driverTruckIds())) {
            return 0;
        }

        return $this->driverAnomalyAlertsQuery()
            ->where('status', AiAlert::STATUS_NEW)
            ->count();
    }

    /**
     * Активные аномалии рейса водителя (new + acknowledged) — для виджета.
     */
    public function getRecentAlertsProperty()
    {
        if (empty($this->driverTruckIds())) {
            return collect();
        }

        return $this->driverAnomalyAlertsQuery()
            ->orderBy('created_at', 'desc')
            ->limit(50)
            ->get();
    }

    /**
     * Подтвердить алерт (водитель увидел). Проверяем принадлежность —
     * водитель не может подтвердить чужую аномалию другого самосвала.
     */
    public function acknowledgeAlert(int $alertId): void
    {
        $alert = AiAlert::find($alertId);
        if (!$alert) {
            return;
        }
        if (!in_array($alert->type, AiAlert::DRIVER_ONLY_TYPES, true)) {
            return;
        }
        if (!in_array((int) $alert->entity_id, $this->driverTruckIds(), true)) {
            return;
        }

        $alert->acknowledge(auth()->id());
    }

    /**
     * Подтвердить все свои новые аномалии рейса.
     */
    public function acknowledgeAllAlerts(): void
    {
        if (empty($this->driverTruckIds())) {
            return;
        }

        $this->driverAnomalyAlertsQuery()
            ->where('status', AiAlert::STATUS_NEW)
            ->update([
                'status'           => AiAlert::STATUS_ACKNOWLEDGED,
                'acknowledged_at'  => now(),
                'acknowledged_by'  => auth()->id(),
            ]);

        $this->dispatch('notify', ['type' => 'info', 'message' => 'Все уведомления подтверждены']);
    }
}