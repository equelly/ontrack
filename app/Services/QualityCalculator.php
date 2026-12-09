<?php

namespace App\Services;

use App\Domain\QualityMetrics;
use App\Models\QualityMetric;

/**
 * Чистая математика усреднения качества и расчёта коэффициента K_q.
 *
 * НЕ делает запросов к БД (кроме чтения конфига метрик через фасад
 * QualityMetrics, кешированный на запрос) и НЕ пишет ничего. Все методы —
 * чистые функции над массивами json. Поэтому покрываются unit-тестами
 * без моков и БД (tests/Unit/QualityCalculatorTest).
 *
 * Единая нотация (используется во всём коде и комментариях):
 *   A_c  — zones.current_accumulated[c]  накопленный средний % компонента c
 *   T_c  — zones.target_quality[c]       целевой % компонента c
 *   F_c  — truck_trips.quality_snapshot[c] % компонента c в забое (на погрузке)
 *   M_нак — zones.accumulated_mass_t      накопленная масса руды в зоне, т
 *   m_рейс — truck_trips.load_volume       масса рейса, т (load_volume уже в тоннах)
 *   Δ_c  — A_c − T_c                       отклонение от цели
 *   K_q  — коэффициент корректировки веса WRR
 *
 * Формат json-полей:
 *   miner.quality_params   : {"fe": 38.5, "s": 0.12}
 *   zone.target_quality    : {"fe": {"min":33.5,"target":34.5,"max":35.5},
 *                              "s":  {"max":0.5}}
 *   zone.current_accumulated: {"fe": {"value":33.0,"tons":1250.0},
 *                               "s":  {"value":0.18,"tons":1250.0}}
 *   trip.quality_snapshot  : {"fe": 38.5, "s": 0.12}
 */
class QualityCalculator
{
    /** Кламп K_q: коэффициент качества не выходит за [KQ_MIN, KQ_MAX]. */
    public const KQ_MIN = 0.5;
    public const KQ_MAX = 1.5;

    /** Fallback мёртвой зоны как ДОЛЯ коридора (если у метрики не задано dead_zone_pct).
     *  Относительная (а не абсолютная) — иначе для примесей с узким коридором
     *  (сера ±0.1%) мёртвая зона шире коридора и K_q никогда не реагирует.
     *  0.30 = 30% полуширины коридора. Для fe (коридор 1.0%) → 0.3% абс.,
     *  для s (коридор 0.1%) → 0.03% абс. */
    public const DEADZONE_FRACTION = 0.30;

    /** Fallback α (если у метрики не задано sensitivity). При gain=0.5 и выходе за
     *  коридор K_m доходит до клампа (1.5 для богатого забоя, 0.5 для бедного). */
    public const DEFAULT_GAIN = 0.5;

    /** Fallback веса метрики (если не задан в справочнике). */
    public const DEFAULT_WEIGHT = 1.0;

    /**
     * Пересчёт накопленного средневзвешенного при добавлении рейса.
     *
     * Формула: A_c_new = (M_нак × A_c + m_рейс × F_c) / (M_нак + m_рейс)
     *
     * Если current пустой — стартуем с рейса (первая разгрузка в смену).
     * Показатели, которых нет в quality_snapshot, пропускаем (оставляем как есть).
     *
     * @param array|null $current   zones.current_accumulated
     * @param array|null $tripParams trip.quality_snapshot (F_c — содержание в забое)
     * @param float      $tripTons   масса рейса m_рейс (т) — load_volume
     * @return array Новый current_accumulated (с value + tons по каждому показателю)
     */
    public function updateAccumulated(?array $current, ?array $tripParams, float $tripTons): array
    {
        if ($tripTons <= 0 || empty($tripParams)) {
            return $current ?? [];
        }

        $result = $current ?? [];

        foreach ($tripParams as $key => $value) {
            if ($value === null || !is_numeric($value)) {
                continue;
            }
            $value = (float) $value;

            $prevValue = $result[$key]['value'] ?? null;
            $prevTons  = $result[$key]['tons'] ?? 0.0;

            if ($prevValue === null || $prevTons <= 0) {
                // Первая разгрузка по этому показателю
                $result[$key] = [
                    'value' => round($value, 4),
                    'tons'  => round($tripTons, 2),
                ];
            } else {
                $newTons  = $prevTons + $tripTons;
                // Средневзвешенное
                $newValue = ($prevTons * $prevValue + $tripTons * $value) / $newTons;
                $result[$key] = [
                    'value' => round($newValue, 4),
                    'tons'  => round($newTons, 2),
                ];
            }
        }

        return $result;
    }

    /**
     * Рассчитать коэффициент качества K_q для пары (забой, зона).
     *
     * Логика:
     *   - Если у зоны нет target_quality (вскрыша) → 1.0 (фича выключена).
     *   - Если у забоя нет quality_params → 1.0 (нет данных — нейтрально).
     *   - Для каждого показателя в target_quality с заданным target:
     *       err = T_c - A_c            (дефицит: err>0 = в бункере мало)
     *       deadzone = metric.dead_zone_pct × corridor (мёртвая зона как доля коридора)
     *       При |err| < deadzone → K_c = 1.0 (не дёргаем WRR)
     *       Иначе:
     *         miner_offset = F_c - T_c   (богатый забой: >0)
     *         corridor = полуширина коридора (max-min)/2, запасно target-min или default_tolerance
     *         norm = clamp(miner_offset / corridor, [-2, 2])
     *         Для minimize (вредная примесь): инвертируем знак miner_offset
     *           (забой с НИЖНИМ значением = «богатый» в нужном направлении)
     *         α = metric.sensitivity (fallback DEFAULT_GAIN)
     *         K_c = 1 + α × (err/corridor) × norm, кламп [KQ_MIN, KQ_MAX]
     *   - K_q = ВЗВЕШЕННОЕ среднее K_c по показателям (вес = metric.weight),
     *     кламп [KQ_MIN, KQ_MAX]. Если все веса равны → простое среднее.
     *
     * @param array|null $minerParams miners.quality_params забоя (F_c)
     * @param array|null $zoneTarget  zones.target_quality (T_c)
     * @param array|null $zoneCurrent zones.current_accumulated (A_c)
     * @param int|null   $rockId      id породы рейса — определяет набор метрик (per-rock)
     * @param float|null $deadzoneFractionOverride  глобальный буфер диспетчера:
     *        доля коридора (0–1), внутри которой K_q не меняется. Не null →
     *        перекрывает per-metric dead_zone_pct; null → по метрикам
     *        (fallback DEADZONE_FRACTION).
     * @return float K_q в [KQ_MIN, KQ_MAX]
     */
    public function computeKq(
        ?array $minerParams,
        ?array $zoneTarget,
        ?array $zoneCurrent,
        ?int $rockId = null,
        ?float $deadzoneFractionOverride = null
    ): float {
        if ($rockId === null || empty($zoneTarget) || empty($minerParams)) {
            return 1.0;
        }

        $weightedSum = 0.0;
        $weightTotal = 0.0;
        $usedAnyMetric = false;

        foreach ($zoneTarget as $key => $spec) {
            // target может быть как числом (упрощённый формат), так и объектом
            $target = $this->extractTarget($spec);
            if ($target === null) {
                continue;
            }
            if (!array_key_exists($key, $minerParams) || $minerParams[$key] === null) {
                // У забоя нет этого показателя — пропускаем (не можем судить)
                continue;
            }
            $minerValue = (float) $minerParams[$key];

            $metric = QualityMetrics::metric($rockId, $key);
            if ($metric === null) {
                // Порода не задаёт этот показатель (per-rock) — пропускаем, не штрафуем.
                continue;
            }
            $usedAnyMetric = true;

            $currentValue = $zoneCurrent[$key]['value'] ?? $target;  // если данных ещё нет — нейтрально
            $corridor = $this->extractCorridor($spec, $key, $rockId);

            // Per-metric мёртвая зона как доля коридора (fallback DEADZONE_FRACTION).
            // Глобальный буфер диспетчера (не null) перекрывает per-metric значения.
            $deadzoneFraction = $deadzoneFractionOverride !== null
                ? $deadzoneFractionOverride
                : (float) ($metric?->dead_zone_pct ?? self::DEADZONE_FRACTION);

            $err = $target - (float) $currentValue;
            if (abs($err) < $deadzoneFraction * $corridor) {
                // В мёртвой зоне — нейтральный вклад, но со своим весом
                $w = $this->metricWeight($metric);
                $weightedSum += $w * 1.0;
                $weightTotal += $w;
                continue;
            }

            $minerOffset = $minerValue - $target;

            // Для вредной примеси (minimize): «хороший» забой — с меньшим значением.
            // Инвертируем знак miner_offset, чтобы дальнейшая формула работала единообразно.
            $direction = QualityMetrics::direction($rockId, $key);
            if ($direction === QualityMetric::DIRECTION_MINIMIZE) {
                $minerOffset = -$minerOffset;
                // err для minimize: превышение над target = bad → err = A_c - T_c.
                // По модулю равен maximize-err, поэтому мёртвая зона уже проверена выше.
                $err = (float) $currentValue - $target;
            }

            $corridor = max($corridor, 0.0001);
            $norm = max(-2.0, min(2.0, $minerOffset / $corridor));

            // Per-metric α (fallback DEFAULT_GAIN, если у строки почему-то null)
            $alpha = (float) ($metric?->sensitivity ?? self::DEFAULT_GAIN);

            $kM = 1.0 + $alpha * ($err / $corridor) * $norm;
            $kM = max(self::KQ_MIN, min(self::KQ_MAX, $kM));

            $w = $this->metricWeight($metric);
            $weightedSum += $w * $kM;
            $weightTotal += $w;
        }

        if (!$usedAnyMetric || $weightTotal <= 0) {
            return 1.0;
        }

        $kq = $weightedSum / $weightTotal;
        return (float) round(max(self::KQ_MIN, min(self::KQ_MAX, $kq)), 4);
    }

    /**
     * Извлечь target из спецификации показателя зоны.
     * Поддерживает форматы: число (34.5) или {"min":..,"target":..,"max":..}.
     */
    protected function extractTarget($spec): ?float
    {
        if (is_numeric($spec)) {
            return (float) $spec;
        }
        if (is_array($spec)) {
            if (isset($spec['target']) && is_numeric($spec['target'])) {
                return (float) $spec['target'];
            }
            // Если target не задан явно — середина коридора
            $min = isset($spec['min']) ? (float) $spec['min'] : null;
            $max = isset($spec['max']) ? (float) $spec['max'] : null;
            if ($min !== null && $max !== null) {
                return ($min + $max) / 2;
            }
            if ($max !== null) {
                return $max; // для minimize: target = max (граница сверху)
            }
            if ($min !== null) {
                return $min;
            }
        }
        return null;
    }

    /**
     * Извлечь полуширину коридора для нормировки.
     * Приоритет: (max-min)/2 → |target-min| → |max-target| → default_tolerance из справочника.
     */
    protected function extractCorridor($spec, string $key, int $rockId): float
    {
        if (is_array($spec)) {
            $min = isset($spec['min']) ? (float) $spec['min'] : null;
            $max = isset($spec['max']) ? (float) $spec['max'] : null;
            $target = isset($spec['target']) ? (float) $spec['target'] : null;

            if ($min !== null && $max !== null) {
                return abs($max - $min) / 2;
            }
            if ($target !== null && $min !== null) {
                return abs($target - $min);
            }
            if ($target !== null && $max !== null) {
                return abs($max - $target);
            }
        }

        $metric = QualityMetrics::metric($rockId, $key);
        return (float) ($metric?->default_tolerance ?? 1.0);
    }

    /**
     * Вес метрики для свёртки K_q (fallback DEFAULT_WEIGHT).
     */
    protected function metricWeight($metric): float
    {
        $w = $metric?->weight;
        if ($w === null || (float) $w <= 0) {
            return self::DEFAULT_WEIGHT;
        }
        return (float) $w;
    }
}