<?php

namespace Tests\Unit;

use App\Services\QualityCalculator;
use PHPUnit\Framework\TestCase;

/**
 * Контракт регуляторов усреднения грузопотоков по качеству (K_q).
 *
 * Буферная величина K_q (мёртвая зона) приходит 5-м параметром
 * computeKq(?float $deadzoneFraction = null): null — по метрикам,
 * число — глобальный буфер диспетчера. Содержательная математика
 * (расширение мёртвой зоны до K_q = 1) покрыта feature-тестом
 * QualityAveragingRegulationFeatureTest с демо-севом метрик.
 */
class QualityAveragingTogglesTest extends TestCase
{
    public function test_compute_kq_deadzone_override_parameter_contract(): void
    {
        $ref = new \ReflectionMethod(QualityCalculator::class, 'computeKq');
        $this->assertSame(5, $ref->getNumberOfParameters());

        $param = $ref->getParameters()[4];
        $this->assertSame('deadzoneFractionOverride', $param->getName());
        $this->assertNull($param->getDefaultValue());
        $this->assertTrue($param->getType()->allowsNull());
    }

    public function test_fallback_branches_neutral_with_any_override(): void
    {
        $calc = new QualityCalculator();

        // Нет породы / нет цели / нет параметров забоя → K_q = 1
        // при любом буфере: буфер не ломает fallback-ветки.
        $this->assertSame(1.0, $calc->computeKq(['cao' => 55.0], null, null, null, 0.5));
        $this->assertSame(1.0, $calc->computeKq(null, ['cao' => ['target' => 54.0]], null, null, 0.0));
        $this->assertSame(1.0, $calc->computeKq(null, null, null, null, null));
    }
}
