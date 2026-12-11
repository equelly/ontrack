<?php

namespace App\Livewire\Traits\Dispatcher;

use App\Services\Simulation\ShiftDataset;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Log;
use Symfony\Component\Process\Process;

/**
 * Управление «режимом сравнения» из UI диспетчера: кнопка «Сравнить с фактом»
 * в демо-блоке (панель диспетчера).
 *
 * Что делает: фоновый запуск `simulation:compare {dataset}` — прогон нашей
 * системы (SimulationEngine) по датасету исторической/синтетической смены и
 * таблица «факт vs система» в модалке. Факт хранится в датасете как «чёрный
 * ящик» (actual_results) и вскрывается командой ПОСЛЕ прогона.
 *
 * Запуск фоновый (как runDemoShift): симуляция ~5-10 секунд на 144 тика, но
 *Artisan-вызов синхронно в Livewire-запросе — плохой тон (timeout nginx,
 * зависший AJAX). Поэтому: nohup-цепочка, PID-файл, статус «идёт / не идёт»,
 * результат — в storage/app/simulation/result_{dataset}.json (пишет команда).
 *
 * Результат остаётся после завершения (файл не удаляется) — модалка
 * открывается с последним прогоном по выбранному датасету.
 */
trait WithComparisonControl
{
    /** Датасет, выбранный в UI (имя файла из ShiftDataset::list()). */
    public string $comparisonDataset = '';

    /** Показ модалки «Сравнение с фактом». */
    public bool $showComparisonModal = false;

    /**
     * Запуск сравнения: simulation:compare {dataset} в фоне.
     */
    public function runComparison(): void
    {
        // Defence in depth: кнопка скрыта @if(config('app.demo_mode')),
        // но прямой AJAX-вызов это не останавливает — дублируем здесь.
        if (!config('app.demo_mode')) {
            $this->dispatch('notify', [
                'type' => 'error',
                'message' => 'Режим сравнения — инструмент демо-стенда (см. simulation:compare).',
            ]);
            return;
        }

        // Роут /dispatcher защищён roles:dispatcher,admin — проверка на случай
        // прямого AJAX-вызова не из панели (как runDemoShift).
        $position = Auth::user()?->position;
        $role = Auth::user()?->role;
        if (!in_array($position, ['dispatcher', 'admin'], true) && $role !== 'admin') {
            $this->dispatch('notify', [
                'type' => 'error',
                'message' => 'Сравнение доступно только диспетчеру и администратору.',
            ]);
            return;
        }

        // Пустой выбор → возьмём первый датасет списка (кнопка без select).
        if ($this->comparisonDataset === '') {
            $first = array_key_first($this->getComparisonDatasetsProperty());
            $this->comparisonDataset = $first ?? '';
        }

        if ($this->comparisonDataset === '') {
            $this->dispatch('notify', [
                'type' => 'warning',
                'message' => 'Датасеты смен не найдены: положите JSON в database/seeders/data/shifts/.',
            ]);
            return;
        }

        // Не запускать повторно, если прогон уже идёт.
        if ($this->comparisonRunning()) {
            $this->dispatch('notify', [
                'type' => 'warning',
                'message' => 'Сравнение уже идёт — дождитесь завершения (~10 секунд).',
            ]);
            return;
        }

        $php     = PHP_BINARY;
        $artisan = base_path('artisan');
        $log     = storage_path('logs/simulation-compare.log');
        $pidFile = $this->comparisonPidFile();

        $inner = sprintf(
            '%s %s simulation:compare %s',
            escapeshellarg($php), escapeshellarg($artisan),
            escapeshellarg($this->comparisonDataset)
        );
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
            Log::error('simulation:compare launch failed: ' . $e->getMessage());
            $this->dispatch('notify', [
                'type' => 'error',
                'message' => 'Не удалось запустить сравнение: ' . $e->getMessage(),
            ]);
            return;
        }

        $this->dispatch('notify', [
            'type' => 'success',
            'message' => 'Сравнение запущено в фоне (~10 секунд). Результат — в кнопке «Результат сравнения».',
        ]);
    }

    /**
     * Открыть модалку с последним результатом (или предупредить).
     * Кнопка ВСЕГДА кликабельна (как openShiftReportModal): fresh-проверка
     * результата при клике, а не render-time gate — панель не ре-рендерится
     * по завершении фонового artisan.
     */
    public function openComparisonModal(): void
    {
        if ($this->comparisonRunning()) {
            $this->dispatch('notify', [
                'type' => 'warning',
                'message' => 'Сравнение ещё идёт — дождитесь завершения.',
            ]);
            return;
        }
        if (!$this->getComparisonResultProperty()) {
            $this->dispatch('notify', [
                'type' => 'warning',
                'message' => 'Результата ещё нет: запустите сравнение кнопкой «Сравнить с фактом».',
            ]);
            return;
        }
        $this->showComparisonModal = true;
    }

    public function closeComparisonModal(): void
    {
        $this->showComparisonModal = false;
    }

    /**
     * Идёт ли прогон сравнения прямо сейчас (PID-файл + signal 0).
     */
    public function comparisonRunning(): bool
    {
        $pidFile = $this->comparisonPidFile();
        if (!is_file($pidFile)) {
            return false;
        }
        $pid = (int) @file_get_contents($pidFile);
        if ($pid <= 0) {
            return false;
        }
        $alive = function_exists('posix_kill')
            ? @posix_kill($pid, 0)
            : (bool) @shell_exec("ps -p {$pid} >/dev/null 2>&1 && echo ok");
        if (!$alive) {
            // Процесс умер — чистим stale PID-файл (как demoShiftRunning).
            @unlink($pidFile);
            return false;
        }
        return true;
    }

    /**
     * Список датасетов для select в UI: [имя => label].
     */
    public function getComparisonDatasetsProperty(): array
    {
        try {
            return ShiftDataset::list();
        } catch (\Throwable $e) {
            return [];
        }
    }

    /**
     * Последний результат сравнения (для модалки): JSON, который пишет
     * команда simulation:compare в storage/app/simulation/result_*.json.
     * Берём файл выбранного датасета; если выбор пуст — любой последний.
     */
    public function getComparisonResultProperty(): ?array
    {
        $dir = storage_path('app/simulation');
        if (!is_dir($dir)) {
            return null;
        }

        $candidates = [];
        if ($this->comparisonDataset !== '') {
            $exact = $dir . '/result_' . str_replace('.json', '', $this->comparisonDataset) . '.json';
            if (is_file($exact)) {
                $candidates[] = $exact;
            }
        }
        // Fallback: любой result_*.json — свежайший по mtime.
        foreach (glob($dir . '/result_*.json') ?: [] as $f) {
            $candidates[] = $f;
        }
        if (!$candidates) {
            return null;
        }
        usort($candidates, fn ($a, $b) => filemtime($b) <=> filemtime($a));
        $file = $candidates[0];

        $json = json_decode((string) @file_get_contents($file), true);
        if (!is_array($json) || empty($json['simulated']) || empty($json['actual'])) {
            return null;
        }

        $json['_file'] = basename($file, '.json');
        $json['_at'] = date('d.m H:i', (int) filemtime($file));
        return $json;
    }

    private function comparisonPidFile(): string
    {
        return storage_path('app/simulation-compare.pid');
    }
}
