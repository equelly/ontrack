<?php

namespace App\Livewire\Traits\Master;



trait WithAlerts
{
    public array $alertFilters = [
        'type'     => [],
        'severity' => [],
        'entity'   => [],
        'status'   => [],
    ];

    public function getNewAlertsCountProperty(): int
    {
        // Алерты водителя самосвала (Аномалия рейса, Риск поломки — AiAlert::DRIVER_ONLY_TYPES) направляются водителю, мастер их не видит.
        return \App\Models\AiAlert::new()
            ->whereNotIn('type', \App\Models\AiAlert::DRIVER_ONLY_TYPES)
            ->count();
    }

    public function getRecentAlertsProperty()
    {
        $query = \App\Models\AiAlert::active()
            ->whereNotIn('type', \App\Models\AiAlert::DRIVER_ONLY_TYPES);

        if (!empty($this->alertFilters['type'])) {
            $query->whereIn('type', $this->alertFilters['type']);
        }
        if (!empty($this->alertFilters['severity'])) {
            $query->whereIn('severity', $this->alertFilters['severity']);
        }
        if (!empty($this->alertFilters['entity'])) {
            $query->whereIn('entity_type', $this->alertFilters['entity']);
        }
        if (!empty($this->alertFilters['status'])) {
            $query->whereIn('status', $this->alertFilters['status']);
        }

        return $query->orderBy('created_at', 'desc')->limit(50)->get();
    }

    public function getAlertFilterOptionsProperty(): array
    {
        return [
            'type' => [
                // Отключено: «Аномалия рейса» — функционал отложен.
                // ['value' => 'truck_anomaly',        'label' => 'Аномалия рейса',  'icon' => 'fa-truck'],
                ['value' => 'productivity_drop',    'label' => 'Падение произв.', 'icon' => 'fa-chart-line'],
                ['value' => 'empty_run_high',       'label' => 'Холостой пробег','icon' => 'fa-route'],
                ['value' => 'zone_overflow',        'label' => 'Переполнение зоны','icon' => 'fa-layer-group'],
                // «Риск поломки» (maintenance_predict) — направляется водителю самосвала (DRIVER_ONLY_TYPES), мастер не видит.
            ],
            'severity' => [
                ['value' => 'critical', 'label' => 'Критично',  'icon' => 'fa-circle text-red-500'],
                ['value' => 'warning',  'label' => 'Внимание', 'icon' => 'fa-circle text-amber-500'],
                ['value' => 'info',      'label' => 'Инфо',     'icon' => 'fa-circle text-blue-500'],
            ],
            'entity' => [
                ['value' => 'truck', 'label' => 'Самосвалы', 'icon' => 'fa-truck'],
                ['value' => 'miner', 'label' => 'Забои',     'icon' => 'fa-hard-hat'],
                ['value' => 'zone',  'label' => 'Зоны',       'icon' => 'fa-map-marker-alt'],
                ['value' => 'fleet', 'label' => 'Парк',        'icon' => 'fa-truck-loading'],
            ],
            'status' => [
                ['value' => 'new',          'label' => 'Новые',          'icon' => 'fa-circle text-red-500'],
                ['value' => 'acknowledged', 'label' => 'Подтверждённые', 'icon' => 'fa-circle text-emerald-500'],
            ],
        ];
    }

    public function getAlertFiltersActiveProperty(): bool
    {
        return !empty($this->alertFilters['type'])
            || !empty($this->alertFilters['severity'])
            || !empty($this->alertFilters['entity'])
            || !empty($this->alertFilters['status']);
    }

    public function toggleAlertFilter(string $category, string $value): void
    {
        if (!isset($this->alertFilters[$category])) {
            $this->alertFilters[$category] = [];
        }

        $idx = array_search($value, $this->alertFilters[$category], true);
        if ($idx === false) {
            $this->alertFilters[$category][] = $value;
        } else {
            unset($this->alertFilters[$category][$idx]);
            $this->alertFilters[$category] = array_values($this->alertFilters[$category]);
        }
    }

    public function isAlertFilterActive(string $category, string $value): bool
    {
        return isset($this->alertFilters[$category])
            && in_array($value, $this->alertFilters[$category], true);
    }

    public function resetAlertFilters(): void
    {
        $this->alertFilters = [
            'type'     => [],
            'severity' => [],
            'entity'   => [],
            'status'   => [],
        ];
    }

    public function acknowledgeAlert(int $alertId): void
    {
        $alert = \App\Models\AiAlert::find($alertId);
        if ($alert) {
            $oldStatus = $alert->status;
            $alert->acknowledge(auth()->id());

            // Хронометраж: кто принял алерт к сведению (acknowledged_by уже
            // в ai_alerts — здесь в общую ленту).
            \App\Services\EventLogger::log(
                entityType: 'ai_alert',
                entityId: $alert->id,
                action: 'acknowledged',
                oldValue: $oldStatus,
                newValue: 'acknowledged',
                context: ['title' => $alert->title],
                entityLabel: 'Алерт: ' . mb_substr($alert->title, 0, 60),
            );
        }
    }

    public function acknowledgeAllAlerts(): void
    {
        // Алерты водителя самосвала (AiAlert::DRIVER_ONLY_TYPES) направляются водителю — мастер их не подтверждает массово.
        $count = \App\Models\AiAlert::new()
            ->whereNotIn('type', \App\Models\AiAlert::DRIVER_ONLY_TYPES)
            ->count();

        \App\Models\AiAlert::new()
            ->whereNotIn('type', \App\Models\AiAlert::DRIVER_ONLY_TYPES)
            ->update([
                'status' => \App\Models\AiAlert::STATUS_ACKNOWLEDGED,
                'acknowledged_at' => now(),
                'acknowledged_by' => auth()->id(),
            ]);

        // Хронометраж: массовое подтверждение — одной строкой (не N).
        if ($count > 0) {
            \App\Services\EventLogger::log(
                entityType: 'ai_alert',
                entityId: null,
                action: 'acknowledged_all',
                newValue: $count . ' шт.',
                entityLabel: 'Алерты (массово)',
            );
        }

        $this->dispatch('notify', ['type' => 'info', 'message' => 'Все алерты подтверждены']);
    }

}