<?php

namespace Tests\Unit;

use App\Services\Demo\DemoScenario;
use App\Support\VolumeConverter;
use PHPUnit\Framework\TestCase;

/**
 * Рандомное начальное заполнение зон демо-сценария.
 *
 * Требования (см. DemoScenario::zones):
 *   1. volume > 0 — смена стартует с живым остатком (не «пустая» база);
 *   2. volume кратно вертушке (отгрузка/приёмка шла составами);
 *   3. доля заполнения в ролевом интервале зоны;
 *   4. Зона 4 регулярно у пола (M1), Зона 6 у потолка (M2) — коридорные
 *      состояния реально посещаются прогоном;
 *   5. mt_rand-инъекция: интервалы соблюдаются при любых seed'ах.
 */
class DemoScenarioZonesVolumeTest extends TestCase
{
    /** Ролевые интервалы заполнения (доли capacity) — зеркало DemoScenario::zones(). */
    private const EXPECTED_RHO = [
        'Зона 1' => [0.25, 0.45],
        'Зона 2' => [0.15, 0.60],
        'Зона 3' => [0.10, 0.55],
        'Зона 4' => [0.05, 0.15],
        'Зона 5' => [0.25, 0.45],
        'Зона 6' => [0.75, 0.95],
        'Зона 7' => [0.25, 0.45],
    ];

    public function test_zones_have_random_positive_volume(): void
    {
        $seen = [];
        foreach (range(1, 40) as $iteration) {
            foreach (DemoScenario::zones() as $z) {
                $seen[$z['name']] = true;
                $this->assertGreaterThan(0, $z['volume'], "{$z['name']}: объём должен быть > 0");
                $this->assertLessThan($z['capacity'], $z['volume'], "{$z['name']}: объём < capacity");
            }
        }
        $this->assertCount(7, $seen, 'семь зон сценария');
    }

    public function test_volume_is_multiple_of_vertushka(): void
    {
        $v = VolumeConverter::vertushkaM3();
        foreach (range(1, 40) as $iteration) {
            foreach (DemoScenario::zones() as $z) {
                $this->assertEqualsWithDelta(
                    0, fmod($z['volume'], $v), 0.001,
                    "{$z['name']}: volume={$z['volume']} должен быть кратен вертушке {$v} м³",
                );
            }
        }
    }

    public function test_fill_ratio_stays_in_role_interval(): void
    {
        // Округление вертушкой может сдвинуть долю на полшага (380/22800 ≈
        // 0.0167) — допуск = шаг одной вертушки.
        $v = VolumeConverter::vertushkaM3();
        foreach (range(1, 40) as $iteration) {
            foreach (DemoScenario::zones() as $z) {
                [$min, $max] = self::EXPECTED_RHO[$z['name']];
                $step = $v / $z['capacity'];
                $rho = $z['volume'] / $z['capacity'];
                $this->assertGreaterThanOrEqual(
                    $min - $step, $rho,
                    "{$z['name']}: доля {$rho} ниже интервала [{$min}, {$max}] (допуск шаг вертушки)",
                );
                $this->assertLessThanOrEqual(
                    $max + $step, $rho,
                    "{$z['name']}: доля {$rho} выше интервала [{$min}, {$max}] (допуск шаг вертушки)",
                );
            }
        }
    }

    public function test_zone4_hits_floor_and_zone6_hits_ceiling(): void
    {
        // M1 (у пола) и M2 (у потолка) должны быть достижимы: за 30 прогонов
        // Зона 4 минимум 60% раз у ρ<0.16, Зона 6 — 90% раз у ρ≥0.74
        // (интервалы 5–15% и 75–95% + допуск шага вертушки).
        $zone4Low = 0;
        $zone6High = 0;
        foreach (range(1, 30) as $iteration) {
            $zones = collect(DemoScenario::zones())->keyBy('name');
            $rho4 = $zones['Зона 4']['volume'] / $zones['Зона 4']['capacity'];
            $rho6 = $zones['Зона 6']['volume'] / $zones['Зона 6']['capacity'];
            $zone4Low += ($rho4 < 0.16) ? 1 : 0;
            $zone6High += ($rho6 >= 0.74) ? 1 : 0;
        }
        $this->assertGreaterThanOrEqual(18, $zone4Low, 'Зона 4 у пола (M1) в ≥60% прогонов');
        $this->assertGreaterThanOrEqual(27, $zone6High, 'Зона 6 у потолка (M2) в ≥90% прогонов');
    }

    public function test_volumes_vary_between_calls(): void
    {
        // Разные вызовы → разные раскладки (демо не «замагничено» одним севом)
        $signatureA = $this->signature();
        $signatures = [];
        foreach (range(1, 10) as $i) {
            $signatures[$this->signature()] = true;
        }
        $this->assertGreaterThan(1, count($signatures), 'минимум 2 разные раскладки из 11 вызовов');
    }

    private function signature(): string
    {
        return implode(',', array_column(DemoScenario::zones(), 'volume'));
    }

    public function test_capacity_matches_60_trains(): void
    {
        $v = VolumeConverter::vertushkaM3();
        foreach (DemoScenario::zones() as $z) {
            $this->assertEquals(60 * $v, $z['capacity'], "{$z['name']}: capacity = 60 вертушек");
        }
    }
}
