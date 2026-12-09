<?php

namespace App\Console\Commands;

use App\Console\Traits\GuardsDemoMode;
use App\Services\Demo\ShiftSimulator;
use Illuminate\Console\Command;

/**
 * demo:run-shift — прогон смены 7:30→19:30 в сжатом real-time (~12 минут).
 *
 * 144 тика по 5 сим-минут (sleep 5с/тик). Двигает самосвалы по циклу через
 * TruckStatusService::changeStatus, стреляет скриптовые события (поломки/
 * задержки/заправки самосвалов, остановки забоев, обваловки, AI-анализ).
 * События транслируются через Reverb → панели обновляются live в браузере.
 * В конце сохраняет ShiftReport и выводит сводку.
 *
 * Опция --no-wait прогоняет без realtime-пауз (для быстрой проверки).
 *
 * Только демо-среда (GuardsDemoMode): на рабочем окружении прогон
 * пишет симулированные рейсы в живой хронометраж.
 */
class DemoRunShift extends Command
{
    use GuardsDemoMode;

    protected $signature = 'demo:run-shift {--no-wait : без realtime-пауз (для проверки)}';
    protected $description = 'Прогон смены 7:30→19:30: тик-движок, события самосвалов/забоев, AI, отчёт';

    public function handle(ShiftSimulator $simulator): int
    {
        if (!$this->checkDemoMode('demo:run-shift')) {
            return self::FAILURE;
        }

        $this->info('=== Прогон демо-смены ===');
        $report = $simulator->run($this, (bool) $this->option('no-wait'));

        $this->newLine();
        $this->info("✓ Отчёт по смене #{$report->id} сохранён ({$report->shift_date})");

        $t = $report->totals ?? [];
        $this->table(['Показатель', 'Значение'], [
            ['Рейсов завершено',          $t['trips'] ?? 0],
            ['Объём перевезено, т',       round((float) ($t['volume'] ?? 0), 1)],
            ['Поломок самосвалов',        $t['breakdowns_truck'] ?? 0],
            ['Поломок забоев',            $t['breakdowns_miner'] ?? 0],
            ['Задержек самосвалов',       $t['delays'] ?? 0],
            ['Ожиданий погрузки',         $t['waiting_loading'] ?? 0],
            ['Ожиданий разгрузки',        $t['waiting_unloading'] ?? 0],
            ['Заправок',                  $t['fuelings'] ?? 0],
            ['Плановых остановок забоев', $t['planned_stops_miner'] ?? 0],
            ['Обваловок',                 $t['berm_requests'] ?? 0],
            ['AI-оповещений',             $t['ai_alerts'] ?? 0],
        ]);

        // Таблица потерь времени — зеркало объёмных показателей: когда/где
        // произошла потеря и суммарное время, в противовес произведённому объёму.
        $timeLosses = $t['time_losses'] ?? [];
        if ($timeLosses) {
            $typeLabel = [
                'waiting_loading'   => 'Ожидание погрузки',
                'waiting_unloading' => 'Ожидание разгрузки',
                'delayed'           => 'Задержка',
                'breakdown_truck'   => 'Ремонт',
                'breakdown_miner'   => 'Поломка забоя',
            ];
            $this->newLine();
            $this->info('Потери времени (ожидание/задержки/поломки):');
            $this->table(
                ['Время', 'Объект', 'Тип', 'Место', 'Длительность, мин'],
                array_map(fn ($l) => [
                    $l['time'],
                    $l['truck'],
                    $typeLabel[$l['type']] ?? $l['type'],
                    $l['location'],
                    $l['duration_min'],
                ], $timeLosses)
            );
            $this->info(sprintf(
                'Суммарные потери: %d мин  (в противовес %s т произведённого объёма)',
                $t['time_loss_total_min'] ?? 0,
                round((float) ($t['volume'] ?? 0), 1)
            ));
        } else {
            $this->info('Потерь времени (ожидание/задержки/поломки) не зафиксировано.');
        }
        $this->info('→ Откройте панель диспетчера → кнопка «Отчёт по смене»');

        return self::SUCCESS;
    }
}