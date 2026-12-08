<?php
/**
 * realwrr_score — точная формула выбора маршрута живой системы
 * (RouteAssignmentService::selectByWeightedWRR + QualityCalculator::computeKq),
 * вынесенная в чистую функцию для replay-движка.
 *
 * total_score = wrr_cursor / effective_weight
 *             + recent_penalty        ((loading_time - seconds_since) * 10, если < loading_time)
 *             + empty_run_km * 0.7   (от места самосвала до забоя)
 *             + miner_priority       (-20 недогруз / +50 перегруз / 0 норма)
 * Меньше = лучше. effective_weight = max(1, base_weight * K_q),
 * K_q = weighted(K_c) в [0.5, 1.5] по target_quality зоны и качеству забоя.
 *
 * Чистая функция: тесты без БД (см. tests/sim/RealWrrScoreTest.php).
 * Живая система — app/Services/RouteAssignmentService.php:608.
 */

namespace App\Sim;

/**
 * Метрика качества породы (справочник QualityMetrics, per-rock).
 */
final class QualityMetricSpec
{
    public function __construct(
        public readonly float $sensitivity = 0.5,   // α
        public readonly float $weight = 1.0,        // вес метрики
        public readonly float $deadZonePct = 0.30,  // доля коридора
        public readonly int $direction = 0,         // 0 maximize (fe), 1 minimize (s)
    ) {}
}

/**
 * Параметры маршрута на вход скорера.
 */
final class RouteCandidate
{
    /**
     * @param array|null $minerParams качество забоя по породе {"fe":38.5,"s":0.12}
     * @param array|null $zoneTarget  цель зоны {"fe":{"min":33.5,"target":34.5,"max":35.5},"s":{"max":0.5}}
     * @param array|null $zoneCurrent накоплено в зоне {"fe":{"value":33.0,"tons":1250}}
 * @param float|null $zoneVolumeM3 заполненность зоны (volume), ядро защиты
 *                от голодания: score ∝ (dist×10)×max(Σvol/1000, 0.1)
 * @param float|null $zoneCapacityM3 capacity зоны (потолок коридора, M2)
 * @param float|null $zoneIncomingM3 объём, уже летящий в зону («в пути» —
 *                часть эффективного уровня L_eff = volume + incoming)
     * @param float|null $zoneBufferM3 пол буфера зоны B_i (M1). null → блок
     *                zone_buffer отсутствует → ремап выключен → точная
     *                реплика живой формулы (сравнимость «до/после»)
     * @param float|null $fleetRefVolumeM3 V_ref — эталон масштаба сцены:
     *                max L_eff по зонам (передаёт движок), масштаб «утяжеления»
     *                зоны у потолка (M2)
     * @param string $debugLabel метка для логов объяснимости
     * @param array<string,QualityMetricSpec>|null $metrics конфиг метрик
     */
    public function __construct(
        public readonly int $orderId,
        public readonly int $minerId,
        public readonly int|string $dumpId,        // id в БД-клее, имя в file-конфиге
        public readonly int|string|null $zoneId,
        public readonly float $distanceKm,        // забой → отвал
        public readonly float $emptyRunKm,        // место самосвала → забой (null → 0)
        public readonly float $baseWeight,       // base_weight маршрута (100)
        public readonly int $wrrCursor,            // счётчик назначений маршрута
        public readonly ?float $lastAssignedAtAgo, // сек с прошлого назначения (null → давно)
        public readonly float $loadingTimeMin,
        public readonly bool $minerOverloaded,
        public readonly bool $minerUnderloaded,
        public readonly ?array $minerParams = null,
        public readonly ?array $zoneTarget = null,
        public readonly ?array $zoneCurrent = null,
        public readonly ?float $zoneVolumeM3 = null,
        public readonly string $debugLabel = '',
        public readonly ?array $metrics = null,
        public readonly ?float $zoneCapacityM3 = null,
        public readonly ?float $zoneIncomingM3 = null,
        public readonly ?float $zoneBufferM3 = null,
        public readonly ?float $fleetRefVolumeM3 = null,
    ) {}

    public function qualityControlled(): bool
    {
        return $this->zoneTarget !== null && $this->minerParams !== null;
    }
}

final class RealWrrScore
{
    public const KQ_MIN = 0.5;
    public const KQ_MAX = 1.5;
    public const DEADZONE_FRACTION = 0.30;
    public const DEFAULT_GAIN = 0.5;
    public const DEFAULT_WEIGHT = 1.0;
    public const EMPTY_RUN_COEFFICIENT = 0.7;
    public const RECENT_PENALTY_RATE = 10; // сек → штраф, как в живой системе
    public const DIR_MAXIMIZE = 0;
    public const DIR_MINIMIZE = 1;

    /**
     * K_q пары (забой → зона): QualityCalculator::computeKq, чистая функция.
     */
    public static function computeKq(?array $minerParams, ?array $zoneTarget, ?array $zoneCurrent): float
    {
        if ($zoneTarget === null || $minerParams === null || $minerParams === []) {
            return 1.0;
        }

        $weightedSum = 0.0;
        $weightTotal = 0.0;
        $usedAnyMetric = false;

        foreach ($zoneTarget as $key => $spec) {
            $target = self::extractTarget($spec);
            if ($target === null) {
                continue;
            }
            if (!\array_key_exists($key, $minerParams) || $minerParams[$key] === null) {
                continue;
            }
            $minerValue = (float) $minerParams[$key];
            $metric = $spec['metric'] ?? null; // вложенная конфигурация опциональна

            $sensitivity = self::DEFAULT_GAIN;
            $metricWeight = self::DEFAULT_WEIGHT;
            $deadZoneFraction = self::DEADZONE_FRACTION;
            $direction = self::DIR_MAXIMIZE;
            if ($metric instanceof QualityMetricSpec) {
                $sensitivity = $metric->sensitivity;
                $metricWeight = $metric->weight;
                $deadZoneFraction = $metric->deadZonePct;
                $direction = $metric->direction;
            }

            $usedAnyMetric = true;
            $currentValue = $zoneCurrent[$key]['value'] ?? $target;
            $corridor = self::extractCorridor($spec, $key);

            $err = $target - (float) $currentValue;
            if (\abs($err) < $deadZoneFraction * $corridor) {
                $weightedSum += $metricWeight * 1.0;
                $weightTotal += $metricWeight;
                continue;
            }

            $minerOffset = $minerValue - $target;
            if ($direction === self::DIR_MINIMIZE) {
                $minerOffset = -$minerOffset;
                $err = (float) $currentValue - $target;
            }

            $corridor = \max($corridor, 0.0001);
            $norm = \max(-2.0, \min(2.0, $minerOffset / $corridor));
            $kM = 1.0 + $sensitivity * ($err / $corridor) * $norm;
            $kM = \max(self::KQ_MIN, \min(self::KQ_MAX, $kM));

            $weightedSum += $metricWeight * $kM;
            $weightTotal += $metricWeight;
        }

        if (!$usedAnyMetric || $weightTotal <= 0) {
            return 1.0;
        }

        $kq = $weightedSum / $weightTotal;
        return (float) \round(\max(self::KQ_MIN, \min(self::KQ_MAX, $kq)), 4);
    }

    /**
     * Полный score маршрута: base + recent + empty_run + miner_priority.
     * Меньше = лучше.
     *
     * Защита от голодания зон заложена НЕ отдельным слагаемым, а структурой
     * формулы (см. SimulationEngine: score = distance × max(Σfree_volume/1000, 0.1)):
     * зона, давно не получавшая породу, имеет большой свободный объём →
     * множитель free_volume/1000 растёт... в живом ядре — наоборот, см.
     * zoneFreeVolumeFactor(): чем БОЛЬШЕ занятость зоны (меньше свободного
     * места), тем ВЫШЕ score → доставка уходит менее заполненным зонам.
     * Пустая (голодная) зона = минимальный score = приоритет завозки.
     */
    public static function score(RouteCandidate $r): float
    {
        $effectiveWeight = \max(1.0, $r->baseWeight * self::computeKq(
            $r->minerParams, $r->zoneTarget, $r->zoneCurrent));

        $baseScore = $r->wrrCursor / $effectiveWeight;

        $loadingSec = $r->loadingTimeMin * 60;
        $secondsSince = $r->lastAssignedAtAgo ?? $loadingSec;
        $recentPenalty = ($secondsSince < $loadingSec)
            ? ($loadingSec - $secondsSince) * self::RECENT_PENALTY_RATE
            : 0.0;

        $emptyRunPenalty = ($r->emptyRunKm ?? 0.0) * self::EMPTY_RUN_COEFFICIENT;

        $minerPriority = $r->minerOverloaded ? 50.0 : ($r->minerUnderloaded ? -20.0 : 0.0);

        // Свободный объём зоны: заполненная зона непривлекательна (большой
        // штраф), голодная (пустая) — приоритетна. Структурная защита от
        // голодания дальних зон: пустая дальняя зона обыгрывает сытую ближнюю
        // ровно тогда, когда запас в сытой не критичен. Формула ядра:
        // (distance × 10) × max(Σfree_volume/1000, 0.1).
        // ВХОД — ремап уровня по коридору [B_i, C_i] (M1/M2): под полом
        // зона = «пустая» (приоритет), у потолка «тяжелеет» на V_ref (отвод).
        $kernelVolume = self::kernelZoneVolume(
            $r->zoneVolumeM3, $r->zoneCapacityM3, $r->zoneIncomingM3,
            $r->zoneBufferM3, $r->fleetRefVolumeM3 ?? 0.0);
        $freeVolumePenalty = self::zoneFreeVolumeFactor($kernelVolume, $r->distanceKm);

        return $baseScore + $recentPenalty + $emptyRunPenalty + $minerPriority + $freeVolumePenalty;
    }

    /**
     * Слагаемое заполненности зоны — ядро защиты от голодания живой системы
     * (RouteOptimizerService::getAllRoutesWithScore / optimize):
     *
     *     score_ядра = (distance_km × 10) × max(Σ volume_зон / 1000, 0.1)
     *
     * Меньше = лучше. Σ volume — ЗАПОЛНЕННОСТЬ зон маршрута (не свободный
     * объём!): почти пустая зона → кламп 0.1 → крошечный score → дальняя
     * пустая зона выигрывает у ближней сытой. Это и есть «усилить завозку
     * невзирая на расстояние». Здесь ядро-формула добавлена аддитивно к
     * WRR-скору: заполненная зона = большой штраф, голодная = почти ноль.
     */
    public const VOLUME_DIVISOR = 1000.0; // м³ → безразмерный множитель
    public const VOLUME_CLAMP = 0.1;      // нижняя граница фактора (голодная зона)
    public const DISTANCE_SCALE = 10.0;   // км → условные единицы штрафа

    public static function zoneFreeVolumeFactor(?float $zoneVolumeM3, float $distanceKm): float
    {
        $vol = $zoneVolumeM3 ?? 0.0;
        $factor = \max($vol / self::VOLUME_DIVISOR, self::VOLUME_CLAMP);
        return $distanceKm * self::DISTANCE_SCALE * $factor;
    }

    /** Ниже пола (M1) и у потолка (M2) — границы коридора (доли). */
    public const CEILING_ENTER = 0.85;   // ρ = L_eff/C_i ≥ 0.85 → плавный отвод

    /**
     * Ремап объёма зоны для ядра анти-голодания (M1/M2, коридор [B_i, C_i]).
     *
     * Не аддитивная прибавка (константы +120/+150 тонут в ядровых спредах
     * dist×10×Δvol/1000 ~ dist×300), а пересчёт входа ядра — в его родных
     * единицах, поэтому гарантированно срабатывает:
     *
     *   - нет zone_buffer (B_i=null) → volume: ТОЧНАЯ реплика живой формулы;
     *   - L_eff = volume + incoming («в пути» — часть уровня);
     *   - M1: L_eff < B_i → 0.0 — зона под полом ведёт себя как ПУСТАЯ для
     *     ядра (кламп 0.1 → приоритет «невзирая на расстояние», философия
     *     ядра, направление: голодную зону НЕ штрафуем, а поднимаем);
     *   - M2: ρ ≥ 0.85 → L_eff + V_ref×ramp(ρ): зона у потолка «тяжелеет»
     *     на эталон масштаба сцены (V_ref = max L_eff по зонам, передаёт
     *     движок), ramp = (ρ−0.85)/0.15 — плавный отвод 0→1 к capacity;
     *     у потолка зона конкурирует «как полная на линейке самой тяжёлой
     *     зоны сцены» → поток уходит в зоны со свободным местом;
     *   - середина коридора → L_eff (честный уровень, «в пути» учтён).
     *
     * Плавность без дребезга: ramp непрерывен, вход/выход размыты; жёсткий
     * фильтр volume ≥ capacity в движке остаётся аварийным стопом.
     */
    public static function kernelZoneVolume(
        ?float $zoneVolumeM3,
        ?float $zoneCapacityM3,
        ?float $zoneIncomingM3,
        ?float $zoneBufferM3,
        float $fleetRefVolumeM3 = 0.0,
    ): float {
        if ($zoneBufferM3 === null || $zoneBufferM3 <= 0.0 || ($zoneCapacityM3 ?? 0.0) <= 0.0) {
            return $zoneVolumeM3 ?? 0.0; // коридор не настроен → реплика
        }
        $l = ($zoneVolumeM3 ?? 0.0) + ($zoneIncomingM3 ?? 0.0);
        $b = (float) $zoneBufferM3;
        if ($l < $b) {
            return 0.0; // M1: под полом = «пустая» для ядра → приоритет
        }
        $rho = $l / (float) $zoneCapacityM3;
        if ($rho >= self::CEILING_ENTER) {
            $ramp = \min(1.0, ($rho - self::CEILING_ENTER) / (1.0 - self::CEILING_ENTER));
            return $l + $fleetRefVolumeM3 * $ramp; // M2: отвод через «утяжеление»
        }
        return $l; // середина коридора: честный уровень
    }

    /**
     * Выбрать лучший маршрут (минимальный score). Возвращает [index, score, breakdown].
     * @param RouteCandidate[] $routes
     */
    public static function choose(array $routes): ?array
    {
        if ($routes === []) {
            return null;
        }
        $bestIdx = null;
        $bestScore = \PHP_FLOAT_MAX;
        $bestBreakdown = null;
        foreach ($routes as $i => $r) {
            $s = self::score($r);
            if ($s < $bestScore) {
                $bestScore = $s;
                $bestIdx = $i;
                $bestBreakdown = self::breakdown($r);
            }
        }
        return ['index' => $bestIdx, 'score' => $bestScore, 'breakdown' => $bestBreakdown];
    }

    /**
     * Разбор score по компонентам — для логов и объяснимости.
     */
    public static function breakdown(RouteCandidate $r): array
    {
        $kq = self::computeKq($r->minerParams, $r->zoneTarget, $r->zoneCurrent);
        $effectiveWeight = \max(1.0, $r->baseWeight * $kq);
        $loadingSec = $r->loadingTimeMin * 60;
        $secondsSince = $r->lastAssignedAtAgo ?? $loadingSec;
        return [
            'k_q'                 => $kq,
            'effective_weight'    => \round($effectiveWeight, 2),
            'base_score'          => \round($r->wrrCursor / $effectiveWeight, 2),
            'recent_penalty'      => \round(($secondsSince < $loadingSec)
                ? ($loadingSec - $secondsSince) * self::RECENT_PENALTY_RATE : 0.0, 2),
            'empty_run_penalty'   => \round(($r->emptyRunKm ?? 0.0) * self::EMPTY_RUN_COEFFICIENT, 2),
            'miner_priority'      => $r->minerOverloaded ? 50 : ($r->minerUnderloaded ? -20 : 0),
            'zone_volume_penalty' => \round(self::zoneFreeVolumeFactor(
                self::kernelZoneVolume($r->zoneVolumeM3, $r->zoneCapacityM3,
                    $r->zoneIncomingM3, $r->zoneBufferM3, $r->fleetRefVolumeM3 ?? 0.0),
                $r->distanceKm), 2),
            'total'               => \round(self::score($r), 2),
        ];
    }

    /** extractTarget из QualityCalculator (число или {min,target,max}). */
    private static function extractTarget($spec): ?float
    {
        if (\is_numeric($spec)) {
            return (float) $spec;
        }
        if (\is_array($spec)) {
            if (isset($spec['target']) && \is_numeric($spec['target'])) {
                return (float) $spec['target'];
            }
            $min = isset($spec['min']) ? (float) $spec['min'] : null;
            $max = isset($spec['max']) ? \is_numeric($spec['max']) ? (float) $spec['max'] : null : null;
            if ($min !== null && $max !== null) {
                return ($min + $max) / 2;
            }
            if ($max !== null) {
                return $max;
            }
            if ($min !== null) {
                return $min;
            }
        }
        return null;
    }

    /** Полуширина коридора: (max-min)/2, запасно target-min, default 1% для maximize / заданный для minimize. */
    private static function extractCorridor(array $spec, string $key): float
    {
        $min = isset($spec['min']) && \is_numeric($spec['min']) ? (float) $spec['min'] : null;
        $max = isset($spec['max']) && \is_numeric($spec['max']) ? (float) $spec['max'] : null;
        $target = self::extractTarget($spec);

        if ($min !== null && $max !== null) {
            return \abs($max - $min) / 2;
        }
        if ($target !== null && $max !== null) {
            return \abs($max - $target);
        }
        if ($target !== null && $min !== null) {
            return \abs($target - $min);
        }
        // default_tolerance ≈ 1% для maximize (fe)
        return 1.0;
    }
}
