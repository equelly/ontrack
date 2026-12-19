<?php

namespace App\Console\Commands;

use App\Console\Traits\GuardsDemoMode;
use App\Events\ShiftReset;
use App\Services\Demo\DemoSeeder;
use Illuminate\Console\Command;

/**
 * demo:reset — сброс данных демо-смены.
 *
 * Без флага — операционный сброс между прогонами: чистит рейсы, паузы,
 * AI-оповещения, обваловки, отчёты по смене, заявки ТО; НЕ трогает
 * справочники (породы, забои, перегрузки, зоны, самосвалы, метрики,
 * пользователей); сбрасывает runtime-поля (статус, топливо, объём зон)
 * к подготовленным demo:prepare значениям и переназначает маршруты.
 *
 * --fresh — ПОЛНЫЙ сброс БД: стирает ВСЁ, включая справочники, старое
 * и «лишнее» оборудование (без расстояний), пользователей и рейсы, затем
 * пересевает демо-мир с нуля (эквивалент demo:prepare). Факты колонки
 * «Забои: цель/факт» и «Ожидание» берутся из рейсов новой смены —
 * накопленный мусор от прежних прогонов/добавлений стирается.
 *
 * Только демо-среда (GuardsDemoMode): на рабочем окружении
 * чистит живую смену — диспетчер потеряет операционку.
 */
class DemoReset extends Command
{
    use GuardsDemoMode;

    protected $signature = 'demo:reset {--fresh : Полный сброс БД: стереть всё (справочники, оборудование, пользователей) и пересеять демо-мир с нуля}';
    protected $description = 'Сброс данных демо-смены (по умолчанию операционных; --fresh — полный пересев мира)';

    public function handle(DemoSeeder $seeder): int
    {
        if (!$this->checkDemoMode('demo:reset')) {
            return self::FAILURE;
        }

        if ($this->option('fresh')) {
            $this->info('▶ ПОЛНЫЙ сброс БД для демо-режима: стираем всё и пересеваем мир с нуля...');
            $summary = $seeder->prepare();

            if (!empty($summary['miners_without_distance'])) {
                $this->warn('⚠ Забои без расстояний до отвалов — исключены из распределения: '
                    . implode(', ', $summary['miners_without_distance']));
            }

            broadcast(new ShiftReset());

            $this->info('✓ Готово (полный пересев):');
            $this->info("  — породы: {$summary['rocks']}, забои: {$summary['miners']}, отвалы: {$summary['dumps']}, зоны: {$summary['zones']}, самосвалы: {$summary['trucks']}");
            $this->info('  — старое/лишнее оборудование, пользователи, рейсы и справочники стёрты полностью');
            $this->info('→ Запустите смену: php artisan demo:run-shift');
            return self::SUCCESS;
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