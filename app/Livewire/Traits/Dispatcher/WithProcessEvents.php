<?php

namespace App\Livewire\Traits\Dispatcher;

use App\Domain\MinerStatus;
use App\Enums\Truck\TruckPlannedTaskType;
use App\Enums\Truck\TruckStatus;
use App\Enums\Trip\TripPauseType;
use App\Models\ProcessEvent;
use App\Services\Demo\DemoScenario;
use Carbon\Carbon;
use Illuminate\Database\Eloquent\Builder;

/**
 * Вкладка «Хронометраж» — читающая сторона журнала process_events
 * (пишущая — App\Services\EventLogger). Лента «кто? где? когда? что
 * сделал» с фильтрами и выгрузкой CSV.
 *
 * Данные подключены ЛЕНИВО (по образцу requestsTab): геттеры считаются
 * только когда activeTab === 'journalTab' — на остальных вкладках SQL
 * по журналу не выполняется.
 *
 * Ретеншн: онлайн 30 дней (EventLogger::ONLINE_DAYS), старше —
 * process_events_archive (process-events:archive, ежедневно 03:00).
 * Период «месяц» = весь онлайн-горизонт.
 */
trait WithProcessEvents
{
    // ===== Фильтры вкладки =====

    public string $journalPeriod = 'shift'; // shift / today / week / month
    public string $journalSource = 'all';  // all / web / system / demo
    public string $journalAction = 'all';  // all / код действия из журнала
    public string $journalSearch = '';     // текст по объекту/значениям/действию
    public int $journalLimit = 100;        // сколько строк ленты показывать

    /** Потолок строк CSV-выгрузки (защита от мульти-миллионных выгрузок). */
    protected int $journalExportMax = 50000;

    // ===== Геттеры (лениво — только на активной вкладке) =====

    public function getJournalEventsProperty()
    {
        return $this->journalQuery()->limit($this->journalLimit)->get();
    }

    /**
     * Счётчики за период: всего + ручные действия пользователей (source=web:
     * auth-сессия — кто кликнул; симулятор демо и планировщик сюда не
     * попадают — их отделяет EventLogger по отсутствию auth).
     */
    public function getJournalStatsProperty(): array
    {
        $base = ProcessEvent::query()->where('occurred_at', '>=', $this->journalWindowStart());

        return [
            'total'  => (clone $base)->count(),
            'web'    => (clone $base)->where('source', 'web')->count(),
            'label'  => $this->journalPeriodLabel(),
            'start'  => $this->journalWindowStart()->format('d.m H:i'),
        ];
    }

    /**
     * Действия за период (для фильтра): динамически из журнала, с
     * количеством — сразу видно, чего в окне сколько происходило.
     */
    public function getJournalActionsProperty(): array
    {
        return ProcessEvent::query()
            ->where('occurred_at', '>=', $this->journalWindowStart())
            ->when($this->journalSource !== 'all', fn (Builder $q) => $q->where('source', $this->journalSource))
            ->selectRaw('action, count(*) as cnt')
            ->groupBy('action')
            ->orderByDesc('cnt')
            ->get()
            ->all();
    }

    // ===== Действия =====

    public function journalLoadMore(): void
    {
        $this->journalLimit += 100;
    }

    public function journalReset(): void
    {
        $this->journalPeriod = 'shift';
        $this->journalSource = 'all';
        $this->journalAction = 'all';
        $this->journalSearch = '';
        $this->journalLimit = 100;
    }

    /**
     * Выгрузка ленты в CSV с теми же фильтрами, что на экране. BOM UTF-8 +
     * разделитель «;» — русский Excel открывает без настройки импорта.
     * Поток чанками по 1000: в потоке не держится вся выборка разом.
     */
    public function exportJournalCsv()
    {
        $filename = 'hronometrazh_' . now()->format('Y-m-d_His') . '.csv';
        $query = $this->journalQuery();

        return response()->streamDownload(function () use ($query) {
            $out = fopen('php://output', 'w');
            fwrite($out, "\xEF\xBB\xBF"); // BOM: Excel распознаёт UTF-8

            fputcsv($out, [
                'Дата-время', 'Кто', 'Роль', 'Объект', 'Действие',
                'Было', 'Стало', 'Детали', 'Источник',
            ], ';');

            $rows = 0;
            // chunkById сам ставит порядок по id — событие №1 сверху файла
            // (хронология вставок; occurred_at в CSV в своей колонке).
            $query->reorder('id', 'asc')->chunkById(1000, function ($events) use ($out, &$rows) {
                foreach ($events as $e) {
                    fputcsv($out, [
                        $e->occurred_at?->format('Y-m-d H:i:s'),
                        $e->actor?->name ?? 'система',
                        $e->actor_role ?? 'system',
                        $e->entity_label ?? ($e->entity_type . '#' . ($e->entity_id ?? '—')),
                        $this->journalActionLabel($e->action),
                        $this->journalValueLabel($e->old_value) ?? '',
                        $this->journalValueLabel($e->new_value) ?? '',
                        $e->context !== null ? json_encode($e->context, JSON_UNESCAPED_UNICODE) : '',
                        $e->source,
                    ], ';');
                    $rows++;
                }

                // false — чанкинг останавливается: потолок выгрузки достигнут
                return $rows < $this->journalExportMax;
            });

            fclose($out);
        }, $filename, ['Content-Type' => 'text/csv; charset=UTF-8']);
    }

    // ===== Хелперы =====

    /**
     * Базовый запрос ленты: окно периода + источник + действие + поиск,
     * свежие сверху. Общий для геттера ленты (journal_events) и CSV-выгрузки
     * (exportJournalCsv) — фильтры на экране и в файле всегда согласованы.
     */
    protected function journalQuery(): Builder
    {
        $q = ProcessEvent::query()
            ->with('actor')
            ->where('occurred_at', '>=', $this->journalWindowStart());

        if ($this->journalSource !== 'all') {
            $q->where('source', $this->journalSource);
        }
        if ($this->journalAction !== 'all') {
            $q->where('action', $this->journalAction);
        }

        $term = mb_strtolower(trim($this->journalSearch));
        if ($term !== '') {
            $like = "%{$term}%";
            // Поиск и по коду, и по русскому названию действия («погрузка»
            // находит loading_started/loading_completed), и по объекту/
            // значениям (имя самосвала, порода в old/new_value).
            $labelActions = array_keys(
                array_filter($this->journalActionLabels(), fn (string $l) => mb_strpos($l, $term) !== false)
            );
            $q->where(function ($w) use ($like, $labelActions) {
                $w->whereRaw('lower(entity_label) like ?', [$like])
                    ->orWhereRaw('lower(old_value) like ?', [$like])
                    ->orWhereRaw('lower(new_value) like ?', [$like])
                    ->orWhereRaw('lower(action) like ?', [$like])
                    ->when($labelActions !== [], fn ($w2) => $w2->orWhereIn('action', $labelActions));
            });
        }

        return $q->orderByDesc('occurred_at')->orderByDesc('id');
    }

    /**
     * Начало окна фильтра. «Смена» — как в аналитике: сегодня от
     * DemoScenario::SHIFT_START (граница суток не съедает события
     * ночного хвоста смены).
     */
    protected function journalWindowStart(): Carbon
    {
        return match ($this->journalPeriod) {
            'today' => Carbon::today(),
            'week'  => Carbon::today()->subDays(6)->startOfDay(),  // 7 дней включая сегодня
            'month' => Carbon::today()->subDays(29)->startOfDay(), // онлайн-горизонт ретеншна
            default => Carbon::today()->setTimeFromTimeString(DemoScenario::SHIFT_START),
        };
    }

    protected function journalPeriodLabel(): string
    {
        return match ($this->journalPeriod) {
            'today' => 'за сегодня',
            'week'  => 'за 7 дней',
            'month' => 'за 30 дней',
            default => 'за смену',
        };
    }

    /**
     * Словарь «код → человекочитаемое имя» для blade (доступен как
     * вычисляемое свойство $this->journal_labels — по образцу pause_stats).
     */
    public function getJournalLabelsProperty(): array
    {
        return $this->journalActionLabels();
    }

    /**
     * Коды — из вызовов EventLogger::log по кодовой базе; неизвестный код
     * (новая точка instrumentation) показывается как есть — лента не
     * ломается.
     */
    protected function journalActionLabels(): array
    {
        return [
            'route_assigned'        => 'назначение маршрута',
            'route_cancelled'       => 'отмена маршрута',
            'route_weight_system'   => 'вес маршрута: система',
            'route_weight_manual'   => 'вес маршрута: диспетчер',
            'status_changed'        => 'смена статуса',
            'loading_started'       => 'начало погрузки',
            'loading_completed'     => 'погрузка завершена',
            'rock_changed'          => 'смена породы',
            'pause_opened'          => 'начало паузы',
            'pause_closed'          => 'завершение паузы',
            'zone_reassigned'       => 'переназначение зоны',
            'zone_cleared'          => 'очистка зоны',
            'created'               => 'создание',
            'updated'               => 'изменение',
            'deleted'               => 'удаление',
            'started'               => 'начало',
            'completed'             => 'завершение',
            'cancelled'             => 'отмена',
            'loaded'                => 'погрузка',
            'planned'               => 'планирование',
            'acknowledged'          => 'подтверждение алерта',
            'acknowledged_all'      => 'подтверждение всех алертов',
            'analytics_archived'    => 'архивация аналитики',
            'quality_updated'       => 'изменение качества',
            'service_posts_updated' => 'изменение постов ТО',
        ];
    }

    protected function journalActionLabel(string $action): string
    {
        return $this->journalActionLabels()[$action] ?? $action;
    }

    /**
     * Человекочитаемое значение для колонки «Было → Стало» (и CSV): сырые
     * коды из журнала переводим готовыми словарями приложения, незнакомое
     * (имена пород/зон, «N м³») уже читаемо — отдаём как есть. Публичный,
     * т.к. вызывается из blade-партиала вкладки (по образцу
     * isAlertFilterActive в _header).
     */
    public function journalValueLabel(?string $value): ?string
    {
        if ($value === null || $value === '') {
            return $value;
        }

        // Статусы самосвала (to_miner → «Едет к забою»).
        $status = TruckStatus::tryFrom($value);
        if ($status !== null) {
            return $status->label();
        }

        // Типы пауз рейса/самосвала (waiting_loading → «Ожидание погрузки»).
        $pause = TripPauseType::tryFrom($value);
        if ($pause !== null) {
            return $pause->label();
        }

        // Типы плановых задач ТО (tire_inflation → «Подкачка шин»).
        $task = TruckPlannedTaskType::tryFrom($value);
        if ($task !== null) {
            return $task->label();
        }

        // Статусы и типы пауз забоя — словарь miner_statuses в БД
        // (MinerStatus::label возвращает исходную строку, если кода нет).
        $miner = MinerStatus::label($value);
        if ($miner !== $value) {
            return $miner;
        }

        return $value;
    }
}
