<?php

namespace App\Livewire\Traits\Dispatcher;

use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Symfony\Component\Process\Process;

/**
 * Управление демо-сменой из UI диспетчера: кнопка «Запустить демо-смену»
 * в отчёте (analytics-tab) рядом со «Сводкой по смене».
 *
 * Замыкает функционал демонстрационного режима: сброс + прогон запускаются
 * одной кнопкой, панели обновляются в реальном времени через Reverb (wss).
 *
 * Важно: demo:run-shift — 144 тика × 5с sleep ≈ 12 минут realtime.
 * Синхронно вызывать нельзя — HTTP-запрос зависнет. Поэтому сброс и прогон
 * поднимаются одной фоновой цепочкой (nohup, detached), ответ возвращается
 * сразу. Статус «идёт / не идёт» определяется по PID-файлу + проверке процесса.
 */
trait WithDemoControl
{
    /**
     * Запуск демо-смены: demo:reset && demo:run-shift в фоне.
     * Клик кнопки → Artisan-цепочка в detached-процессе → return сразу.
     */
    public function runDemoShift(): void
    {
        // Defence in depth: кнопка в Blade скрыта @if(config('app.demo_mode')),
        // но прямой AJAX-вызов это не останавливает — поэтому дублируем здесь.
        // В production (APP_DEMO_MODE=false) action всегда отказывает.
        if (!config('app.demo_mode')) {
            $this->dispatch('notify', [
                'type' => 'error',
                'message' => 'Демо-режим отключён на этом окружении.',
            ]);
            return;
        }

        // Роут /dispatcher защищён roles:dispatcher,admin (routes/web.php:207),
        // но проверим ещё раз — на случай прямого AJAX-вызова не из панели.
        $position = Auth::user()?->position;
        $role = Auth::user()?->role;
        if (!in_array($position, ['dispatcher', 'admin'], true) && $role !== 'admin') {
            $this->dispatch('notify', [
                'type' => 'error',
                'message' => 'Запуск демо-смены доступен только диспетчеру и администратору.',
            ]);
            return;
        }

        // Не запускать повторно, если прогон уже идёт.
        if ($this->demoShiftRunning()) {
            $this->dispatch('notify', [
                'type' => 'warning',
                'message' => 'Демо-смена уже идёт — дождитесь завершения (~12 минут).',
            ]);
            return;
        }

        $php     = PHP_BINARY;
        $artisan = base_path('artisan');
        $log     = storage_path('logs/demo-run-shift.log');
        $pidFile = storage_path('app/demo-run-shift.pid');

        // Цепочка: сброс → прогон. Оба в одном фоновом процессе, вывод в лог.
        $inner = sprintf(
            '%s %s demo:reset && %s %s demo:run-shift',
            escapeshellarg($php), escapeshellarg($artisan),
            escapeshellarg($php), escapeshellarg($artisan)
        );
        // nohup — игнор SIGHUP; & — в фон; echo $! — PID процесса-цепочки в файл.
        $cmd = sprintf(
            'nohup bash -c %s > %s 2>&1 & echo $! > %s',
            escapeshellarg($inner),
            escapeshellarg($log),
            escapeshellarg($pidFile)
        );

        try {
            $process = Process::fromShellCommandline($cmd, base_path());
            $process->start();
        } catch (\Throwable $e) {
            Log::error('demo:run-shift launch failed: ' . $e->getMessage());
            $this->dispatch('notify', [
                'type' => 'error',
                'message' => 'Не удалось запустить прогон: ' . $e->getMessage(),
            ]);
            return;
        }

        // Момент старта — для индикатора «осталось ~X мин».
        Cache::put('demo-shift-started-at', now()->timestamp, now()->addMinutes(30));

        $this->dispatch('notify', [
            'type' => 'success',
            'message' => 'Демо-смена запущена: сброс + прогон идут в фоне (~12 минут). Панели обновляются в реальном времени.',
        ]);
    }

    /**
     * Идёт ли прогон демо-смены прямо сейчас.
     * По PID-файлу + проверке существования процесса (signal 0).
     */
    public function demoShiftRunning(): bool
    {
        $pidFile = storage_path('app/demo-run-shift.pid');
        if (!is_file($pidFile)) {
            return false;
        }
        $pid = (int) @file_get_contents($pidFile);
        if ($pid <= 0) {
            return false;
        }
        // posix_kill($pid, 0) — проверить существование без отправки сигнала.
        $alive = function_exists('posix_kill')
            ? @posix_kill($pid, 0)
            : (bool) @shell_exec("ps -p {$pid} >/dev/null 2>&1 && echo ok");
        if (!$alive) {
            // Процесс умер — чистим stale PID-файл и кэш.
            @unlink($pidFile);
            Cache::forget('demo-shift-started-at');
            return false;
        }
        return true;
    }

    /**
     * Сколько минут назад стартовал прогон (для индикатора). null — не идёт.
     */
    public function demoShiftStartedMinutesAgo(): ?int
    {
        if (!$this->demoShiftRunning()) {
            return null;
        }
        $ts = Cache::get('demo-shift-started-at');
        return $ts ? max(0, (int) round((now()->timestamp - $ts) / 60)) : null;
    }
}