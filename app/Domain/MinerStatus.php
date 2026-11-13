<?php

namespace App\Domain;

use App\Models\MinerStatus as MinerStatusModel;

/**
 * MinerStatus — статический фасад над reference-таблицей miner_statuses.
 *
 * Все читающие методы (label/color/all/...) кешируют содержимое таблицы на запрос,
 * чтобы десятки вызовов в цикле по забоям не били в БД. После CRUD-операций в
 * админке кеш сбрасывается через forgetCache().
 *
 * Поведение системы ключится по `category` (active/breakdown/planned_delay), а не
 * по конкретным кодам — поэтому новые статусы, добавленные администратором,
 * наследуют поведение своей категории без правки сервисов.
 *
 * Сохранён публичный API прежней константной версии (label/color/all/isActive/
 * isProblematic/unavailableStatuses/getAllowedTransitions + const ACTIVE),
 * чтобы существующие вызовы (Miner, MinerStatusService, blades) не менять.
 */
class MinerStatus
{
    /** Стабильный код активного статуса (используется в blades и сервисах). */
    public const ACTIVE = 'active';

    /** @var \Illuminate\Support\Collection<string,MinerStatusModel>|null */
    private static ?\Illuminate\Support\Collection $cache = null;

    /**
     * Загрузить все строки таблицы, keyed by code (с кешем на запрос).
     *
     * Устойчив к отсутствию таблицы: если miner_statuses ещё не создана
     * (миграция не выполнена) или пуста — работает на встроенных дефолтах,
     * чтобы приложение не падало на каждом MinerStatus::label().
     */
    protected static function map(): \Illuminate\Support\Collection
    {
        if (self::$cache === null) {
            try {
                $rows = MinerStatusModel::orderBy('sort_order')->orderBy('id')->get();
            } catch (\Throwable $e) {
                // Таблица miner_statuses не существует — fallback на дефолты.
                $rows = collect();
            }

            if ($rows->isEmpty()) {
                $rows = MinerStatusModel::defaultRows();
            }

            self::$cache = $rows->keyBy('code');
        }
        return self::$cache;
    }

    /**
     * Сбросить кеш (вызывать после add/edit/deactivate из админки).
     */
    public static function forgetCache(): void
    {
        self::$cache = null;
    }

    /**
     * Конкретная строка статуса по коду.
     */
    public static function find(string $code): ?MinerStatusModel
    {
        return self::map()->get($code);
    }

    /**
     * Все коды статусов (включая неактивные — для отображения истории).
     */
    public static function all(): array
    {
        return self::map()->keys()->all();
    }

    /**
     * Коды активных статусов — для выбора в dropdown'ах и переходах.
     */
    public static function selectable(): array
    {
        return self::map()->filter(fn ($m) => $m->is_active)->keys()->all();
    }

    /**
     * Метка на русском.
     */
    public static function label(string $status): string
    {
        return self::map()->get($status)?->label ?? $status;
    }

    /**
     * Bootstrap badge-цвет (success/danger/warning/info/primary/secondary).
     */
    public static function color(string $status): string
    {
        return self::map()->get($status)?->badge_color ?? 'secondary';
    }

    /**
     * Tailwind bg-класс (bg-emerald-500 и т.д.) — для blades на Tailwind.
     */
    public static function tailwindBg(string $status): string
    {
        return self::map()->get($status)?->tailwind_bg ?? 'bg-slate-500';
    }

    /**
     * Tailwind класс цвета текста для кнопки/бейджа на tailwindBg:
     * светлые фоны (amber/cyan) → тёмный текст, остальные → белый.
     */
    public static function tailwindText(string $status): string
    {
        $badge = self::color($status);
        return in_array($badge, ['warning', 'info'], true) ? 'text-gray-800' : 'text-white';
    }

    /**
     * CSS-класс строки таблицы (table-danger и т.д.).
     */
    public static function rowClass(string $status): string
    {
        return self::map()->get($status)?->row_class ?? '';
    }

    /**
     * Иконка Font Awesome.
     */
    public static function icon(string $status): string
    {
        return self::map()->get($status)?->icon ?? 'fa-question';
    }

    /**
     * Работает ли забой (категория active).
     */
    public static function isActive(string $status): bool
    {
        return self::map()->get($status)?->category === MinerStatusModel::CATEGORY_ACTIVE;
    }

    /**
     * Требует ли статус внимания (is_problem).
     */
    public static function isProblematic(string $status): bool
    {
        return (bool) self::map()->get($status)?->is_problem;
    }

    /**
     * Категория статуса (active/breakdown/planned_delay).
     */
    public static function category(string $status): ?string
    {
        return self::map()->get($status)?->category;
    }

    /**
     * Коды статусов плановой остановки (category=planned_delay, активные).
     * Заменяет прежнюю константу Miner::STATUSES_PLANNED_DELAY.
     */
    public static function plannedDelayStatuses(): array
    {
        return self::map()
            ->filter(fn ($m) => $m->is_active && $m->category === MinerStatusModel::CATEGORY_PLANNED_DELAY)
            ->keys()->all();
    }

    /**
     * Коды статусов поломки (category=breakdown, активные).
     */
    public static function breakdownStatuses(): array
    {
        return self::map()
            ->filter(fn ($m) => $m->is_active && $m->category === MinerStatusModel::CATEGORY_BREAKDOWN)
            ->keys()->all();
    }

    /**
     * Коды всех «задержанных» статусов (всё, что не active).
     * Заменяет прежнюю константу Miner::STATUSES_DELAYED.
     */
    public static function delayedStatuses(): array
    {
        return self::map()
            ->filter(fn ($m) => $m->category !== MinerStatusModel::CATEGORY_ACTIVE)
            ->keys()->all();
    }

    /**
     * Статусы, при которых забой недоступен для назначения новых самосвалов.
     * Эквивалент: все, у кого is_assignable=false.
     */
    public static function unavailableStatuses(): array
    {
        return self::map()
            ->filter(fn ($m) => !$m->is_assignable)
            ->keys()->all();
    }

    /**
     * Возможные переходы из статуса — выводятся по категории, поэтому новый
     * статус из админки автоматически получает корректный набор кнопок:
     *   active        → любой не-active активный статус
     *   breakdown     → active + плановые остановки
     *   planned_delay → active + breakdown + другие плановые остановки
     */
    public static function getAllowedTransitions(string $status): array
    {
        $row = self::map()->get($status);
        if (!$row) {
            return [];
        }

        $selectable = self::map()->filter(fn ($m) => $m->is_active);

        switch ($row->category) {
            case MinerStatusModel::CATEGORY_ACTIVE:
                $targets = $selectable->filter(fn ($m) => $m->category !== MinerStatusModel::CATEGORY_ACTIVE);
                break;
            case MinerStatusModel::CATEGORY_BREAKDOWN:
                $targets = $selectable->filter(
                    fn ($m) => $m->category === MinerStatusModel::CATEGORY_ACTIVE
                        || $m->category === MinerStatusModel::CATEGORY_PLANNED_DELAY
                );
                break;
            case MinerStatusModel::CATEGORY_PLANNED_DELAY:
            default:
                $targets = $selectable->filter(
                    fn ($m) => $m->category !== MinerStatusModel::CATEGORY_PLANNED_DELAY
                        || $m->code !== $status
                );
                break;
        }

        return $targets->map(fn ($m) => ['to' => $m->code, 'label' => $m->label])
            ->values()->all();
    }
}