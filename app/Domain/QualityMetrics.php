<?php

namespace App\Domain;

use App\Models\QualityMetric as QualityMetricModel;
use App\Models\Rock;
use Illuminate\Support\Collection;

/**
 * Фасад чтения показателей качества (per-rock, с кешем на время запроса).
 *
 * Каждая порода имеет свой набор показателей. Весь рантайм (QualityCalculator,
 * RouteAssignmentService) читает конфиг метрик через этот фасад, а не напрямую
 * из БД — чтобы кешировать карту на один запрос и сбрасывать её после правок
 * в админке (forgetCache()).
 *
 * Два кеша (оба на один запрос):
 *   $cache            — Collection<int rockId, Collection<string key, MetricModel>>
 *   $controlledCache  — Collection<int> идентификаторов пород с quality_controlled=true
 *
 * Мастер-переключатель rocks.quality_controlled: если false → порода не участвует
 * в усреднении (K_q = 1), даже если у неё есть строки метрик. isControlled()
 * проверяет этот флаг без загрузки модели породы в горячем пути WRR.
 *
 * Паттерн повторяет App\Domain\RockFallbackChain.
 */
class QualityMetrics
{
    /** @var \Illuminate\Support\Collection<int, \Illuminate\Support\Collection<string, QualityMetricModel>>|null */
    private static ?Collection $cache = null;

    /** @var \Illuminate\Support\Collection<int, int>|null */
    private static ?Collection $controlledCache = null;

    /**
     * Карта активных метрик, сгруппированная по rock_id → key.
     * Если таблица отсутствует — пустая карта (→ K_q = 1 для всех).
     *
     * @return \Illuminate\Support\Collection<int, \Illuminate\Support\Collection<string, QualityMetricModel>>
     */
    protected static function map(): Collection
    {
        if (self::$cache === null) {
            try {
                $rows = QualityMetricModel::where('is_active', true)
                    ->orderBy('sort_order')
                    ->orderBy('id')
                    ->get();
            } catch (\Throwable $e) {
                // Таблица quality_metrics не существует — нет метрик.
                $rows = collect();
            }

            // Группируем по rock_id, внутри — keyBy('key')
            self::$cache = $rows->groupBy('rock_id')->map->keyBy('key');
        }

        return self::$cache;
    }

    /**
     * Идентификаторы пород с включённым контролем качества.
     *
     * @return \Illuminate\Support\Collection<int, int>
     */
    protected static function controlledRockIds(): Collection
    {
        if (self::$controlledCache === null) {
            try {
                self::$controlledCache = Rock::where('quality_controlled', true)->pluck('id');
            } catch (\Throwable $e) {
                // Таблица rocks без колонки quality_controlled (миграция не выполнена)
                self::$controlledCache = collect();
            }
        }

        return self::$controlledCache;
    }

    /**
     * Мастер-переключатель: участвует ли порода в системе усреднения?
     * Если false → K_q = 1 (effectiveWeight сразу возвращает базовый вес).
     */
    public static function isControlled(int $rockId): bool
    {
        return self::controlledRockIds()->contains($rockId);
    }

    /**
     * Модель метрики по паре (rockId, key) или null, если порода не задаёт этот показатель.
     */
    public static function metric(int $rockId, string $key): ?QualityMetricModel
    {
        return self::map()->get($rockId)?->get($key);
    }

    /**
     * Направление метрики ('maximize' | 'minimize') для породы.
     * Если метрика не настроена — maximize по умолчанию.
     */
    public static function direction(int $rockId, string $key): string
    {
        return self::metric($rockId, $key)?->direction ?? QualityMetricModel::DIRECTION_MAXIMIZE;
    }

    /**
     * Задаёт ли порода показатель с таким ключом?
     */
    public static function has(int $rockId, string $key): bool
    {
        return self::metric($rockId, $key) !== null;
    }

    /**
     * Все активные метрики породы (key => model).
     *
     * @return \Illuminate\Support\Collection<string, QualityMetricModel>
     */
    public static function metricsForRock(int $rockId): Collection
    {
        return self::map()->get($rockId) ?? collect();
    }

    /**
     * Сбросить оба кеша (вызывать после add/edit/delete/toggle из админки
     * и после переключения rocks.quality_controlled).
     */
    public static function forgetCache(): void
    {
        self::$cache = null;
        self::$controlledCache = null;
    }
}