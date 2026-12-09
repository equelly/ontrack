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

        $php     = $this->resolvePhpBinary();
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

        // Постзапуск: Process::start() поднимает shell, но НЕ проверяет, что
        // внутренняя команда ожила. Под php-fpm с неверным PHP_BINARY (PHP_BINARY
        // = php-fpm) bash-цепочка умирала мгновенно, ошибка уходила в лог, а start()
        // не бросал → UI рапортовал «запущено» без реального прогона. Даём процессу
        // 1.2с стартовать (или умереть) и проверяем PID; если мёртв — читаем лог.
        usleep(1200000);
        if (!$this->demoShiftRunning()) {
            $logTail = is_file($log)
                ? trim((string) substr((string) @file_get_contents($log), -500))
                : '';
            Log::error('demo:run-shift died right after launch', [
                'php'      => $php,
                'artisan'  => $artisan,
                'log_tail' => $logTail,
            ]);
            $this->dispatch('notify', [
                'type' => 'error',
                'message' => 'Прогон не запустился — фоновый процесс умер сразу.'
                    . ($logTail ? " Лог: {$logTail}" : ' См. storage/logs/demo-run-shift.log.'),
            ]);
            return;
        }

        // Момент старта (real-секунды) — для JS-таймера + индикатора «осталось ~X мин».
        // Файл, не Cache: cache-driver=array не шарится между PHP-процессами (runDemoShift
        // и Livewire-AJAX) → run_started_at=null → JS fallback на realNow → часы вместо
        // сим-минут. См. demoRunStartedTs().
        file_put_contents($this->demoRunStartedFile(), (string) now()->timestamp);

        $this->dispatch('notify', [
            'type' => 'success',
            'message' => 'Демо-смена запущена: сброс + прогон идут в фоне (~12 минут). Панели обновляются в реальном времени.',
        ]);
    }

    /**
     * Остановить демо-смену + сбросить данные (кнопка «Остановить / Сброс»).
     *
     * Экстренный стоп: убивает фоновый процесс demo:run-shift (и demo:reset если
     * ещё идёт), чистит PID-файл + файл demo-run-started-at (sim-clock для
     * JS-таймера и SimClock), запускает demo:reset
     * для очистки данных смены. Нужен когда прогон «завис» визуально или надо
     * перезапустить не дожидаясь ~12 мин.
     *
     * Убийство: bash-цепочка (pidFile) + дочерние artisan-процессы (pkill -f).
     * SIGTERM -> 0.3с -> SIGKILL выжившим (надёжно, т.к. bash PID не убивает child,
     * artisan репарентится к init и продолжил бы прогон).
     */
    public function stopDemoShift(): void
    {
        if (!config('app.demo_mode')) {
            $this->dispatch('notify', [
                'type' => 'error',
                'message' => 'Демо-режим отключён на этом окружении.',
            ]);
            return;
        }

        $position = Auth::user()?->position;
        $role = Auth::user()?->role;
        if (!in_array($position, ['dispatcher', 'admin'], true) && $role !== 'admin') {
            $this->dispatch('notify', [
                'type' => 'error',
                'message' => 'Остановка демо-смены доступна только диспетчеру и администратору.',
            ]);
            return;
        }

        $pidFile = storage_path('app/demo-run-shift.pid');

        // 1. Убить bash-цепочку (по PID-файлу).
        if (is_file($pidFile)) {
            $pid = (int) @file_get_contents($pidFile);
            if ($pid > 0) {
                if (function_exists('posix_kill')) {
                    @posix_kill($pid, 15); // SIGTERM
                } else {
                    @shell_exec("kill -15 {$pid} 2>/dev/null");
                }
            }
            @unlink($pidFile);
        }

        // 2. Убить дочерние artisan demo:run-shift / demo:reset (bash PID их не
        //    убивает — они репарентятся к init и продолжили бы прогон). pkill -f
        //    по командной строке; SIGTERM, пауза, затем SIGKILL выжившим.
        @shell_exec("pkill -f 'artisan demo:run-shift' 2>/dev/null; pkill -f 'artisan demo:reset' 2>/dev/null");
        usleep(300000); // 0.3с — пусть SIGTERM отработает
        @shell_exec("pkill -9 -f 'artisan demo:run-shift' 2>/dev/null; pkill -9 -f 'artisan demo:reset' 2>/dev/null");

        // 3. Сбросить sim-clock файл: JS-таймер (updateTripTimers) перестанет
        //    использовать simNow и уйдёт на realNow — для не-демо контекста это
        //    правильно (нет открытых sim-рейсов).
        @unlink($this->demoRunStartedFile());

        // 4. Сбросить данные смены в фоне (demo:reset чистит рейсы/паузы/отчёты).
        $php     = $this->resolvePhpBinary();
        $artisan = base_path('artisan');
        $cmd = sprintf('nohup %s %s demo:reset > /dev/null 2>&1 &', escapeshellarg($php), escapeshellarg($artisan));
        try {
            Process::fromShellCommandline($cmd, base_path())->start();
        } catch (\Throwable $e) {
            Log::error('demo:reset launch (after stop) failed: ' . $e->getMessage());
        }

        // 5. Обновить панель сразу (сбросит статус/таймер без ожидания demo:reset).
        $this->loadData();

        $this->dispatch('notify', [
            'type' => 'success',
            'message' => 'Демо-смена остановлена, данные сбрасываются.',
        ]);
    }

    /**
     * Бинарник PHP-CLI для запуска artisan в фоне.
     *
     * PHP_BINARY под php-fpm указывает на бинарник FPM (/usr/local/sbin/php-fpm),
     * который НЕ выполняет artisan (FPM — FastCGI-сервер, не CLI). Команда
     * «<php-fpm> artisan demo:reset» молча умирает, UI рапортует «запущено».
     * Под CLI (очередь / artisan serve) PHP_BINARY корректен.
     *
     * Порядок разрешения:
     *  1) config('app.artisan_php') — явный override (env ARTISAN_PHP); для Docker
     *     задаётся в docker-compose.yml (= /usr/local/bin/php);
     *  2) PHP_SAPI === 'cli' → PHP_BINARY (мы уже в CLI, бинарь корректен);
     *  3) деривация bin/php из sbin/php-fpm (официальный образ php:*-fpm-alpine);
     *  4) фолбэк 'php' через PATH — так же, как supervisor-конфиги (php artisan ...).
     */
    private function resolvePhpBinary(): string
    {
        if ($configured = config('app.artisan_php')) {
            return $configured;
        }
        if (PHP_SAPI === 'cli') {
            return PHP_BINARY;
        }
        // FPM: PHP_BINARY = .../sbin/php-fpm → CLI живёт в .../bin/php.
        $derived = preg_replace('#(.*)/sbin/php-fpm(\.exe)?$#i', '$1/bin/php$2', PHP_BINARY);
        if ($derived !== PHP_BINARY && is_executable($derived)) {
            return $derived;
        }
        return 'php';
    }

    /**
     * Файл с timestamp старта прогона (real-секунды). Файл, а не Cache: cache-driver
     * может быть array (не шарится между PHP-процессами runDemoShift и Livewire-AJAX)
     * → run_started_at=null → JS-таймер fallback на realNow → часы вместо сим-минут.
     * Файл всегда shared. Как PID-файл, не удаляется после нормального прогона
     * (нужен getDemoSimClockProperty для clamp simNow к shiftEnd после смены).
     */
    private function demoRunStartedFile(): string
    {
        return storage_path('app/demo-run-started-at');
    }

    private function demoRunStartedTs(): ?int
    {
        $f = $this->demoRunStartedFile();
        if (!is_file($f)) {
            return null;
        }
        $ts = (int) @file_get_contents($f);
        return $ts > 0 ? $ts : null;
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
            // Процесс умер — чистим stale PID-файл. Файл demo-run-started-at НЕ чистим:
            // он нужен getDemoSimClockProperty() для JS-таймера после прогона (simNow
            // clamp к shiftEnd, чтобы таймеры открытых рейсов показывали корректный
            // sim-elapsed до конца смены). demoShiftStartedMinutesAgo() файл после
            // завершения не читает (gated by demoShiftRunning() -> false).
            @unlink($pidFile);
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
        $ts = $this->demoRunStartedTs();
        return $ts ? max(0, (int) round((now()->timestamp - $ts) / 60)) : null;
    }

    /**
     * sim-часы для JS-таймера trucks-tab. Симулятор идёт 5 сим-мин / 5 реал-сек
     * (compression 60, DemoScenario::TICK_MINUTES=5 + usleep 5c), shiftStart..shiftEnd
     * (today 07:30..19:30). JS считает simNow = shiftStart + (realNow - runStart) * 60,
     * clamp к shiftEnd. Рейсы ставят started_at в сим-времени; без simNow таймер считал
     * real-now - sim-start: для sim-future started_at totalSeconds<0 (skip, «стояли»),
     * для sim-past — часы вместо минут. С simNow: simNow - started_at = корректный sim-elapsed.
     * Файл demo-run-started-at не чистится после прогона (см. demoRunStartedTs), поэтому
     * таймер корректен и после завершения смены (simNow clamp к shiftEnd).
     */
    public function getDemoSimClockProperty(): array
    {
        $runStartedTs = $this->demoRunStartedTs();
        $shiftStart = \Carbon\Carbon::today()->setTimeFromTimeString(\App\Services\Demo\DemoScenario::SHIFT_START);
        $shiftEnd   = \Carbon\Carbon::today()->setTimeFromTimeString(\App\Services\Demo\DemoScenario::SHIFT_END);

        return [
            'running'        => $this->demoShiftRunning(),
            'run_started_at' => $runStartedTs
                ? \Carbon\Carbon::createFromTimestamp($runStartedTs)->toIso8601String()
                : null,
            'shift_start'    => $shiftStart->toIso8601String(),
            'shift_end'      => $shiftEnd->toIso8601String(),
            'compression'    => 60,
        ];
    }
}