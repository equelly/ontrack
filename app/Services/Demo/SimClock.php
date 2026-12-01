<?php

namespace App\Services\Demo;

use Carbon\Carbon;
use Illuminate\Support\Facades\Cache;

/**
 * sim-часы для demo-domain: «другое измерение» где время идёт в 60× быстрее реала.
 *
 * Симулятор (ShiftSimulator) идёт 5 сим-мин / 5 реал-сек (compression 60×),
 * shiftStart..shiftEnd (today 07:30..19:30). Рейсы/паузы ставят таймстампы в
 * сим-времени (ShiftSimulator::simTime/stampTripTimes). Поэтому «текущее время»
 * для открытых рейсов (getNetTripSeconds/getWaitSeconds/getLoadSeconds) должно
 * быть simNow, иначе real-now - sim-started_at даёт часы вместо минут (а для
 * sim-future started_at — отрицательное → skip → таймеры «стояли»).
 *
 * SimClock::now() считает simNow из файла storage/app/demo-run-started-at (момент
 * клика «Запустить смену», см. WithDemoControl::runDemoShift) + compression, clamp к
 * shiftEnd. Тот же источник, что и у JS-таймера (getDemoSimClockProperty →
 * updateTripTimers в _scripts.blade.php) — сервер и браузер дают одинаковый simNow.
 * Если файла нет (не demo-контекст) — fallback на реальный Carbon::now().
 *
 * ВНИМАНИЕ: НЕ глобальный Carbon::setTestNow() — он ломает cache-expiry
 * (now()->addMinutes(30) стало бы sim-окном → кэш истекал за 30 реал-сек) и
 * таймстампы моделей. SimClock::now() — явный helper только для demo-domain;
 * инфраструктура (cache, logs, sessions, week/month-фильтры) остаётся на real-now.
 *
 * Совпадает с JS-формулой в _scripts.blade.php::updateTripTimers (тот же run-start
 * + compression 60 + clamp) — сервер и браузер дают одинаковый simNow (±1 сек).
 */
class SimClock
{
    /** compression: 5 сим-мин / 5 реал-сек = 60×. */
    public const COMPRESSION = 60;

    /**
     * Текущее sim-время (demo) или реальное now (не-demo).
     *
     * simNow = shiftStart + (realNow - runStart) × 60, clamp к [shiftStart, shiftEnd].
     * После прогона (realNow - runStart > 12 мин) — замораживается на shiftEnd (19:30),
     * поэтому таймеры открытых рейсов показывают корректный sim-elapsed до конца смены.
     */
    public static function now(): Carbon
    {
        $runStartedTs = self::runStartedTs();
        if (!$runStartedTs) {
            return Carbon::now();
        }

        $shiftStart    = Carbon::today()->setTimeFromTimeString(DemoScenario::SHIFT_START);
        $shiftEnd      = Carbon::today()->setTimeFromTimeString(DemoScenario::SHIFT_END);
        $shiftStartSec = $shiftStart->getTimestamp();
        $shiftEndSec   = $shiftEnd->getTimestamp();

        $realNowSec = Carbon::now()->getTimestamp();
        $simSec     = $shiftStartSec + ($realNowSec - (int) $runStartedTs) * self::COMPRESSION;

        // clamp к [shiftStart, shiftEnd] (после прогона — замораживается на shiftEnd).
        if ($simSec > $shiftEndSec) {
            return $shiftEnd->copy();
        }
        if ($simSec < $shiftStartSec) {
            return $shiftStart->copy();
        }

        return Carbon::createFromTimestamp($simSec);
    }

    /**
     * Момент старта прогона (real-секунды) — из ФАЙЛА storage/app/demo-run-started-at.
     *
     * Файл, а не Cache: (1) cache-driver может быть array — не шарится между
     * PHP-процессами прогона и Livewire-AJAX (см. WithDemoControl::runDemoShift);
     * (2) ключ кэша demo-shift-started-at вообще НИКТО не пишет — SimClock вечно
     * падал в Carbon::now(), и серверные таймеры (getNetTripSeconds и др.) считали
     * real-now − sim-стампы = ЧАСЫ вместо сим-минут, тогда как JS-таймер в те же
     * секунды показывал верные минуты по файлу — таймер «прыгал» между морфами.
     * Кэш оставлен фолбэком для обратной совместимости.
     */
    private static function runStartedTs(): ?int
    {
        $file = storage_path('app/demo-run-started-at');
        if (is_file($file)) {
            $ts = (int) @file_get_contents($file);
            if ($ts > 0) {
                return $ts;
            }
        }

        $cached = (int) Cache::get('demo-shift-started-at', 0);
        return $cached > 0 ? $cached : null;
    }
}
