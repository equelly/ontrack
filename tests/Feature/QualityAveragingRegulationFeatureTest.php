<?php

namespace Tests\Feature;

use App\Domain\QualityMetrics;
use App\Models\Rock;
use App\Models\SystemSetting;
use App\Services\QualityCalculator;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Tests\TestCase;

/**
 * Регуляторы усреднения грузопотоков по качеству у диспетчера.
 *
 * Шаг 1 (вшит в рабочий алгоритм):
 *   - тумблер quality_averaging_enabled=false → effectiveWeight() сразу
 *     возвращает базовый вес (K_q не считается);
 *   - буфер kq_deadzone_fraction → глобальная мёртвая зона: пока
 *     накопленное качество зоны в буфере от цели, K_q = 1 (вес не дёргается);
 *   - SystemSetting-контракт: кламп буфера в [0,1], «пусто» = по метрикам.
 *
 * Шаг 2 (разделение сред): demo-команды и simulation:compare — только
 * демо-среда; phpunit запускается с APP_DEMO_MODE=true (phpunit.xml),
 * поэтому demo:prepare здесь работает (см. GuardsDemoMode).
 */
class QualityAveragingRegulationFeatureTest extends TestCase
{
    use RefreshDatabase;

    private QualityCalculator $calc;
    private int $rockId;

    protected function setUp(): void
    {
        parent::setUp();
        Artisan::call('demo:prepare');

        $this->calc = app(QualityCalculator::class);

        // Руда — порода с метриками fe/s (ReferenceDataSeeder: fe maximize
        // target 34.5 tol 1.0, s minimize target 0.4 tol 0.1).
        $this->rockId = Rock::where('name_rock', 'руда')->firstOrFail()->id;
        QualityMetrics::forgetCache();
    }

    protected function tearDown(): void
    {
        QualityMetrics::forgetCache();
        parent::tearDown();
    }

    /** Метрики демо-руды: fe (maximize, target 34.5, tol 1.0) + s (minimize). */
    public function test_metrics_seeded_for_ore(): void
    {
        $this->assertTrue(QualityMetrics::isControlled($this->rockId));
        $this->assertNotNull(QualityMetrics::metric($this->rockId, 'fe'));
        $this->assertNotNull(QualityMetrics::metric($this->rockId, 's'));
    }

    /**
     * Буфер гасит корректировку: одно и то же отклонение качества зоны
     * с малым буфером даёт K_q ≠ 1, с большим — K_q = 1.
     *
     * Числа: fe target=34.5, коридор=tolerance=1.0. Зона A_fe=33.9
     * (дефицит err=0.6), забой F_fe=36.0 (богач, offset=+1.5).
     * Только fe в minerParams — метрика s пропускается (нет данных забоя),
     * K_q определяется одной метрикой: kM = 1 + 0.5·(0.6/1)·1.5 = 1.45.
     * Буфер — ДОЛЯ коридора: дефолт per-metric 0.3 (мёртвая зона 0.3)
     * не покрывает err=0.6; глобальный буфер 1.0 покрывает → K_q = 1.
     */
    public function test_large_deadzone_freezes_kq_to_one(): void
    {
        $miner = ['fe' => 36.0];                       // только fe: s пропускается
        $target = ['fe' => 34.5];                      // число → коридор из метрики (1.0)
        $current = ['fe' => ['value' => 33.9, 'tons' => 1000.0]]; // err = 0.6

        // Без глобального буфера: мёртвая зона метрики 0.3 < err 0.6 → вклад.
        $kqNoBuffer = $this->calc->computeKq($miner, $target, $current, $this->rockId, null);
        $this->assertEqualsWithDelta(1.45, $kqNoBuffer, 0.001, 'дефицит 0.6 за мёртвой зоной 0.3 → K_q ≈ 1.45');

        // Глобальный буфер 1.0 (весь коридор): err 0.6 внутри → K_q = 1.
        $kqFrozen = $this->calc->computeKq($miner, $target, $current, $this->rockId, 1.0);
        $this->assertSame(1.0, $kqFrozen, 'буфер на весь коридор гасит корректировку');

        // Буфер 0.5 (полкоридора): err 0.6 > 0.5 → вклад остаётся.
        $kqHalf = $this->calc->computeKq($miner, $target, $current, $this->rockId, 0.5);
        $this->assertEqualsWithDelta(1.45, $kqHalf, 0.001, 'буфер меньше отклонения не гасит');
    }

    /**
     * Буфер 0 — реагирует на любое отклонение (мёртвая зона вырождена).
     *
     * Отклонение всего 0.1% — внутри per-metric мёртвой зоны (0.3%):
     * дефолт даёт K_q = 1; буфер 0 уже ловит дефицит, но забой-богач
     * поднимает вес: kM = 1 + 0.5·(0.1/1)·1.5 = 1.075.
     */
    public function test_zero_deadzone_maximises_sensitivity(): void
    {
        $miner = ['fe' => 36.0];
        $target = ['fe' => 34.5];
        $current = ['fe' => ['value' => 34.4, 'tons' => 1000.0]]; // -0.1 от цели

        $kqDefault = $this->calc->computeKq($miner, $target, $current, $this->rockId, null);
        $this->assertSame(1.0, $kqDefault, '0.1% внутри мёртвой зоны метрики → K_q = 1');

        $kqZeroBuffer = $this->calc->computeKq($miner, $target, $current, $this->rockId, 0.0);
        $this->assertEqualsWithDelta(1.075, $kqZeroBuffer, 0.001,
            'буфер 0: малое отклонение уже даёт вклад K_q ≈ 1.075');
    }

    /**
     * Контракт SystemSetting: тумблер по умолчанию включён, буфер — по метрикам.
     */
    public function test_system_setting_defaults(): void
    {
        $this->assertTrue(SystemSetting::isQualityAveragingEnabled());
        $this->assertNull(SystemSetting::getKqDeadzoneFraction());
    }

    /**
     * Контракт SystemSetting: буфер клампится в [0,1] и «пусто» сбрасывает
     * в per-metric режим.
     */
    public function test_system_setting_deadzone_clamp_and_reset(): void
    {
        SystemSetting::setKqDeadzoneFraction(5.0);
        $this->assertSame(1.0, SystemSetting::getKqDeadzoneFraction(), 'кламп сверху: 5.0 → 1.0');

        SystemSetting::setKqDeadzoneFraction(-0.5);
        $this->assertSame(0.0, SystemSetting::getKqDeadzoneFraction(), 'кламп снизу: -0.5 → 0.0');

        SystemSetting::setKqDeadzoneFraction(0.25);
        $this->assertSame(0.25, SystemSetting::getKqDeadzoneFraction());

        SystemSetting::setKqDeadzoneFraction(null);
        $this->assertNull(SystemSetting::getKqDeadzoneFraction(), 'сброс — по метрикам');

        SystemSetting::setQualityAveragingEnabled(false);
        $this->assertFalse(SystemSetting::isQualityAveragingEnabled());

        SystemSetting::setQualityAveragingEnabled(true);
        $this->assertTrue(SystemSetting::isQualityAveragingEnabled());
    }

    /**
     * Шаг 2: demo-команды работают в тестовой/демо-среде (APP_DEMO_MODE=true
     * в phpunit.xml) — счётчик сева после prepare соответствует демо-миру.
     */
    public function test_demo_commands_allowed_in_demo_mode(): void
    {
        // setUp уже вызвал demo:prepare — просто проверяем, что reset проходит
        // и не отказал guard'ом (код возврата 0).
        $exit = Artisan::call('demo:reset');
        $this->assertSame(0, $exit);
    }

    /**
     * Шаг 2: simulation:compare в демо-режиме доступен (гвард пропускает),
     * но требует реальный файл конфига — отказ происходит ПОСЛЕ гварда
     * (по данным «файл не найден», не по режиму).
     */
    public function test_simulation_compare_guard_passes_in_demo_mode(): void
    {
        $jsonPath = storage_path('app/simulation/nonexistent_probe.json');

        $this->artisan('simulation:compare', ['json' => $jsonPath])
            // Отказ по файлу, не по гварду: exit 1, но НЕ «Демо-режим отключён».
            ->expectsOutputToContain('Загрузка данных...')
            ->assertExitCode(1);
    }
}
