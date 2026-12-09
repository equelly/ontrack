<?php

namespace App\Console\Commands;

use App\Console\Traits\GuardsDemoMode;
use App\Events\ShiftReset;
use App\Services\Demo\DemoSeeder;
use Illuminate\Console\Command;

/**
 * demo:reset — сброс операционных данных смены между прогонами.
 *
 * Чистит: рейсы, паузы, AI-оповещения, обваловки, отчёты по смене, заявки ТО.
 * НЕ трогает справочники (породы, забои, перегрузки, зоны, самосвалы, метрики,
 * пользователей). Сбрасывает runtime-поля (статус, топливо, объём зон) к
 * подготовленным demo:prepare значениям и переназначает начальные маршруты.
 *
 * Только демо-среда (GuardsDemoMode): на рабочем окружении
 * чистит живую смену — диспетчер потеряет операционку.
 */
class DemoReset extends Command
{
    use GuardsDemoMode;

    protected $signature = 'demo:reset';
    protected $description = 'Сброс операционных данных смены (справочники сохраняются)';

    public function handle(DemoSeeder $seeder): int
    {
        if (!$this->checkDemoMode('demo:reset')) {
            return self::FAILURE;
        }

        $this->info('▶ Сброс операционных данных смены...');
        $seeder->resetOperational();

        // Сигнал панелям (dispatcher + master) что данные очищены — иначе графики
        // аналитики/KPI остаются со старыми данными до первого .truck-updated новой
        // смены (а это уже первая точка, не «пусто»). Echo .shift-reset → refresh.
        // Должно идти ПОСЛЕ resetOperational() (данные уже удалены → analytics_trends
        // пересчитается пустым). См. ShiftReset event.
        broadcast(new ShiftReset());

        $this->info('✓ Готово.');
        $this->info('  — очищено: рейсы, паузы, оповещения, обваловки, отчёты, заявки ТО');
        $this->info('  — сброшено: статусы самосвалов/забоев, топливо, объёмы зон');
        $this->info('→ Запустите смену: php artisan demo:run-shift');
        return self::SUCCESS;
    }
}