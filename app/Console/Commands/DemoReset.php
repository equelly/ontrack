<?php

namespace App\Console\Commands;

use App\Services\Demo\DemoSeeder;
use Illuminate\Console\Command;

/**
 * demo:reset — сброс операционных данных смены между прогонами.
 *
 * Чистит: рейсы, паузы, AI-оповещения, обваловки, отчёты по смене, заявки ТО.
 * НЕ трогает справочники (породы, забои, перегрузки, зоны, самосвалы, метрики,
 * пользователей). Сбрасывает runtime-поля (статус, топливо, объём зон) к
 * подготовленным demo:prepare значениям и переназначает начальные маршруты.
 */
class DemoReset extends Command
{
    protected $signature = 'demo:reset';
    protected $description = 'Сброс операционных данных смены (справочники сохраняются)';

    public function handle(DemoSeeder $seeder): int
    {
        $this->info('▶ Сброс операционных данных смены...');
        $seeder->resetOperational();
        $this->info('✓ Готово.');
        $this->info('  — очищено: рейсы, паузы, оповещения, обваловки, отчёты, заявки ТО');
        $this->info('  — сброшено: статусы самосвалов/забоев, топливо, объёмы зон');
        $this->info('→ Запустите смену: php artisan demo:run-shift');
        return self::SUCCESS;
    }
}