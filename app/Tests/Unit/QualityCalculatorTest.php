<?php

namespace Tests\Unit;

use App\Domain\QualityMetrics;
use App\Models\QualityMetric;
use App\Services\QualityCalculator;
use PHPUnit\Framework\TestCase;

/**
 * Unit-тесты QualityCalculator (чистая математика, без БД).
 *
 * Конфиг метрик подменяется в памяти через reflection (seedInMemoryMetrics),
 * чтобы не зависеть от таблицы quality_metrics и миграций. Метрики привязаны
 * к rock_id = 1 (per-rock scoping).
 */
class QualityCalculatorTest extends TestCase
{
    /** rock_id, для которого в памяти засеяны метрики fe + s. */
    private const ROCK_ID = 1;

    private QualityCalculator $calc;

    protected function setUp(): void
    {
        parent::setUp();
        $this->calc = new QualityCalculator();
        $this->seedInMemoryMetrics();
    }

    protected function tearDown(): void
    {
        QualityMetrics::forgetCache();
        parent::tearDown();
    }

    /**
     * Замещаем private static $cache фасада картой rockId → key → модель
     * (через reflection — свойство private). Засеиваем rock_id=1: fe + s.
     */
    private function seedInMemoryMetrics(): void
    {
        $fe = new QualityMetric(['rock_id' => self::ROCK_ID, 'key' => 'fe', 'label' => 'Fe', 'direction' => 'maximize',
            'unit' => '%', 'default_target' => 34.5, 'default_tolerance' => 1.0,
            'weight' => 1.000, 'sensitivity' => 0.500, 'dead_zone_pct' => 0.3000,
            'is_active' => true, 'sort_order' => 1]);
        $s = new QualityMetric(['rock_id' => self::ROCK_ID, 'key' => 's', 'label' => 'S', 'direction' => 'minimize',
            'unit' => '%', 'default_target' => 0.4, 'default_tolerance' => 0.1,
            'weight' => 1.000, 'sensitivity' => 0.500, 'dead_zone_pct' => 0.3000,
            'is_active' => true, 'sort_order' => 2]);

        $cache = collect([self::ROCK_ID => collect([$fe, $s])->keyBy('key')]);
        $ref = new \ReflectionProperty(QualityMetrics::class, 'cache');
        $ref->setAccessible(true);
        $ref->setValue(null, $cache);
    }

    // ============================================================
    //  updateAccumulated — средневзвешенное (не зависит от rock_id)
    // ============================================================

    public function test_update_accumulated_starts_from_first_trip(): void
    {
        $result = $this->calc->updateAccumulated(null, ['fe' => 38.5, 's' => 0.12], 100.0);
        $this->assertSame(38.5, (float) $result['fe']['value']);
        $this->assertSame(100.0, (float) $result['fe']['tons']);
        $this->assertSame(0.12, (float) $result['s']['value']);
    }

    public function test_update_accumulated_weighted_average(): void
    {
        $current = $this->calc->updateAccumulated(null, ['fe' => 34.0], 100.0);
        $current = $this->calc->updateAccumulated($current, ['fe' => 36.0], 100.0);
        $this->assertEqualsWithDelta(35.0, (float) $current['fe']['value'], 0.001);
        $this->assertEqualsWithDelta(200.0, (float) $current['fe']['tons'], 0.001);
    }

    public function test_update_accumulated_asymmetric_weights(): void
    {
        $current = $this->calc->updateAccumulated(['fe' => ['value' => 30.0, 'tons' => 200.0]], ['fe' => 40.0], 50.0);
        $this->assertEqualsWithDelta(32.0, (float) $current['fe']['value'], 0.001);
        $this->assertEqualsWithDelta(250.0, (float) $current['fe']['tons'], 0.001);
    }

    public function test_update_accumulated_skips_non_numeric_and_zero_tons(): void
    {
        $current = $this->calc->updateAccumulated(null, ['fe' => 38.5, 'bad' => 'x'], 0.0);
        $this->assertSame([], $current);

        $current = $this->calc->updateAccumulated(['fe' => ['value' => 34.0, 'tons' => 100.0]], ['fe' => null], 50.0);
        $this->assertEqualsWithDelta(34.0, (float) $current['fe']['value'], 0.001);
    }

    public function test_update_accumulated_independent_per_component(): void
    {
        $current = $this->calc->updateAccumulated(
            ['fe' => ['value' => 33.0, 'tons' => 500.0], 's' => ['value' => 0.9, 'tons' => 500.0]],
            ['fe' => 38.5, 's' => 0.3],
            40.0
        );
        $this->assertEqualsWithDelta(33.4074, (float) $current['fe']['value'], 0.001);
        $this->assertEqualsWithDelta(0.8556, (float) $current['s']['value'], 0.001);
        $this->assertEqualsWithDelta(540.0, (float) $current['fe']['tons'], 0.001);
        $this->assertEqualsWithDelta(540.0, (float) $current['s']['tons'], 0.001);
    }

    // ============================================================
    //  computeKq — per-rock разрешение + базовая логика
    // ============================================================

    public function test_kq_returns_1_when_rock_id_null(): void
    {
        // Без rock_id невозможно разрешить метрики породы → нейтрально.
        $kq = $this->calc->computeKq(
            ['fe' => 38.5],
            ['fe' => ['target' => 34.5]],
            ['fe' => ['value' => 33.0, 'tons' => 1000]],
            null
        );
        $this->assertSame(1.0, $kq);
    }

    public function test_kq_returns_1_when_rock_has_no_metrics(): void
    {
        // rock_id=2 не засеян → metric(2,'fe')=null → показатель пропущен → K_q=1.
        // Так вскрыша (порода без показателей) остаётся нейтральной.
        $kq = $this->calc->computeKq(
            ['fe' => 38.5],
            ['fe' => ['target' => 34.5]],
            ['fe' => ['value' => 33.0, 'tons' => 1000]],
            2
        );
        $this->assertSame(1.0, $kq);
    }

    public function test_kq_returns_1_when_no_target(): void
    {
        $kq = $this->calc->computeKq(['fe' => 38.5], null, null, self::ROCK_ID);
        $this->assertSame(1.0, $kq);

        $kq = $this->calc->computeKq(['fe' => 38.5], [], ['fe' => ['value' => 33.0, 'tons' => 100]], self::ROCK_ID);
        $this->assertSame(1.0, $kq);
    }

    public function test_kq_returns_1_when_no_miner_params(): void
    {
        $kq = $this->calc->computeKq(null, ['fe' => ['target' => 34.5]], ['fe' => ['value' => 33.0, 'tons' => 100]], self::ROCK_ID);
        $this->assertSame(1.0, $kq);
    }

    public function test_kq_dead_zone_returns_1(): void
    {
        $kq = $this->calc->computeKq(
            ['fe' => 40.0],
            ['fe' => ['min' => 33.5, 'target' => 34.5, 'max' => 35.5]],
            ['fe' => ['value' => 34.4, 'tons' => 1000]],
            self::ROCK_ID
        );
        $this->assertSame(1.0, $kq);
    }

    public function test_kq_maximize_boosts_rich_face_on_deficit(): void
    {
        $kq = $this->calc->computeKq(
            ['fe' => 38.5],
            ['fe' => ['min' => 33.5, 'target' => 34.5, 'max' => 35.5]],
            ['fe' => ['value' => 33.0, 'tons' => 1000]],
            self::ROCK_ID
        );
        $this->assertGreaterThan(1.0, $kq);
        $this->assertLessThanOrEqual(1.5, $kq);
    }

    public function test_kq_maximize_penalizes_poor_face_on_deficit(): void
    {
        $kq = $this->calc->computeKq(
            ['fe' => 30.0],
            ['fe' => ['min' => 33.5, 'target' => 34.5, 'max' => 35.5]],
            ['fe' => ['value' => 33.0, 'tons' => 1000]],
            self::ROCK_ID
        );
        $this->assertLessThan(1.0, $kq);
        $this->assertGreaterThanOrEqual(0.5, $kq);
    }

    public function test_kq_clamped_to_max(): void
    {
        $kq = $this->calc->computeKq(
            ['fe' => 60.0],
            ['fe' => ['min' => 33.5, 'target' => 34.5, 'max' => 35.5]],
            ['fe' => ['value' => 30.0, 'tons' => 1000]],
            self::ROCK_ID
        );
        $this->assertSame(1.5, $kq);
    }

    public function test_kq_clamped_to_min(): void
    {
        $kq = $this->calc->computeKq(
            ['fe' => 10.0],
            ['fe' => ['min' => 33.5, 'target' => 34.5, 'max' => 35.5]],
            ['fe' => ['value' => 30.0, 'tons' => 1000]],
            self::ROCK_ID
        );
        $this->assertSame(0.5, $kq);
    }

    public function test_kq_minimize_inverts_sign(): void
    {
        $target = ['s' => ['target' => 0.4, 'max' => 0.5]];
        $current = ['s' => ['value' => 0.9, 'tons' => 1000]];

        $kqLowS = $this->calc->computeKq(['s' => 0.2], $target, $current, self::ROCK_ID);
        $kqHighS = $this->calc->computeKq(['s' => 1.5], $target, $current, self::ROCK_ID);

        $this->assertGreaterThan(1.0, $kqLowS, 'Низкий S при избытке в зоне → буст');
        $this->assertLessThan(1.0, $kqHighS, 'Высокий S при избытке в зоне → штраф');
    }

    public function test_kq_multiple_components_averaged(): void
    {
        $target = [
            'fe' => ['min' => 33.5, 'target' => 34.5, 'max' => 35.5],
            's'  => ['target' => 0.4, 'max' => 0.5],
        ];
        $current = ['fe' => ['value' => 33.0, 'tons' => 1000], 's' => ['value' => 0.41, 'tons' => 1000]];

        $kq = $this->calc->computeKq(['fe' => 38.5, 's' => 0.3], $target, $current, self::ROCK_ID);
        $this->assertGreaterThan(1.0, $kq);
        $this->assertLessThan(1.5, $kq, 'Усреднение с нейтральной S не должно доводить до клампа');
    }

    public function test_kq_handles_miner_missing_metric_in_target(): void
    {
        $kq = $this->calc->computeKq(
            ['fe' => 38.5],
            ['fe' => ['target' => 34.5], 's' => ['max' => 0.5]],
            ['fe' => ['value' => 33.0, 'tons' => 100], 's' => ['value' => 0.4, 'tons' => 100]],
            self::ROCK_ID
        );
        $this->assertGreaterThan(1.0, $kq);
    }

    // ============================================================
    //  Per-metric настройка: weight (свёртка), sensitivity (α), dead_zone
    // ============================================================

    /**
     * Пересоздать in-memory конфиг метрик (rock_id=1) с заданными overrides.
     */
    private function reseedMetric(string $key, array $overrides): void
    {
        QualityMetrics::forgetCache();
        $base = [
            'fe' => ['rock_id' => self::ROCK_ID, 'key' => 'fe', 'label' => 'Fe', 'direction' => 'maximize', 'unit' => '%',
                'default_target' => 34.5, 'default_tolerance' => 1.0, 'weight' => 1.0,
                'sensitivity' => 0.5, 'dead_zone_pct' => 0.3, 'is_active' => true, 'sort_order' => 1],
            's'  => ['rock_id' => self::ROCK_ID, 'key' => 's', 'label' => 'S', 'direction' => 'minimize', 'unit' => '%',
                'default_target' => 0.4, 'default_tolerance' => 0.1, 'weight' => 1.0,
                'sensitivity' => 0.5, 'dead_zone_pct' => 0.3, 'is_active' => true, 'sort_order' => 2],
        ];
        $base[$key] = array_merge($base[$key], $overrides);

        $cache = collect([self::ROCK_ID => collect($base)->map(fn ($a) => new QualityMetric($a))->keyBy('key')]);
        $ref = new \ReflectionProperty(QualityMetrics::class, 'cache');
        $ref->setAccessible(true);
        $ref->setValue(null, $cache);
    }

    public function test_kq_weighted_folding_fe_dominates_over_s(): void
    {
        $target = [
            'fe' => ['min' => 33.5, 'target' => 34.5, 'max' => 35.5],
            's'  => ['target' => 0.4, 'max' => 0.5],
        ];
        $current = ['fe' => ['value' => 33.0, 'tons' => 1000], 's' => ['value' => 0.41, 'tons' => 1000]];

        $this->reseedMetric('fe', ['weight' => 3.0]);
        $kqWeighted = $this->calc->computeKq(['fe' => 38.5, 's' => 0.3], $target, $current, self::ROCK_ID);

        $this->reseedMetric('fe', ['weight' => 1.0]);
        $kqEqual = $this->calc->computeKq(['fe' => 38.5, 's' => 0.3], $target, $current, self::ROCK_ID);

        $this->assertGreaterThan(1.0, $kqWeighted);
        $this->assertGreaterThan($kqEqual, $kqWeighted, 'Fe×3 должен подтянуть K_q выше, чем при равных весах');
    }

    public function test_kq_per_metric_sensitivity_changes_response(): void
    {
        // corridor=(35-34)/2=0.5; err=34.5-34.0=0.5; minerOffset=35-34.5=0.5 → norm=1.0.
        // α=0.5: kM=1.5 (кламп). α=0.2: kM=1.2 (без клампа).
        $target = ['fe' => ['min' => 34.0, 'target' => 34.5, 'max' => 35.0]];
        $current = ['fe' => ['value' => 34.0, 'tons' => 1000]];
        $miner = ['fe' => 35.0];

        $this->reseedMetric('fe', ['sensitivity' => 0.5]);
        $kqNormal = $this->calc->computeKq($miner, $target, $current, self::ROCK_ID);

        $this->reseedMetric('fe', ['sensitivity' => 0.2]);
        $kqSoft = $this->calc->computeKq($miner, $target, $current, self::ROCK_ID);

        $this->assertGreaterThan($kqSoft, $kqNormal, 'α=0.5 даёт больший буст, чем α=0.2');
        $this->assertGreaterThan(1.0, $kqSoft);
        $this->assertEqualsWithDelta(1.2, $kqSoft, 0.001, 'α=0.2 → kM = 1.2 (без клампа)');
    }

    public function test_kq_per_metric_dead_zone_widens_neutral_region(): void
    {
        $target = ['fe' => ['min' => 33.5, 'target' => 34.5, 'max' => 35.5]];
        $current = ['fe' => ['value' => 34.2, 'tons' => 1000]];
        $miner = ['fe' => 40.0];

        $this->reseedMetric('fe', ['dead_zone_pct' => 0.9]);
        $kqWide = $this->calc->computeKq($miner, $target, $current, self::ROCK_ID);

        $this->reseedMetric('fe', ['dead_zone_pct' => 0.1]);
        $kqNarrow = $this->calc->computeKq($miner, $target, $current, self::ROCK_ID);

        $this->assertSame(1.0, $kqWide);
        $this->assertGreaterThan(1.0, $kqNarrow);
    }
}