<?php

namespace App\Console\Commands;

use App\Console\Traits\GuardsDemoMode;
use App\Services\Demo\DemoSeeder;
use Illuminate\Console\Command;
/**
 * demo:prepare — полный засев демо-карьера для презентации Минцифры.
 *
 * Создаёт целостный мир (породы, забои, перегрузки, зоны, самосвалы, расстояния,
 * качество, пользователи) + начальное операционное состояние (маршруты назначены).
 * Идемпотентен — повторный запуск пересоздаёт данные с нуля.
 *
 * Только демо-среда (GuardsDemoMode): на рабочем окружении сев
 * пересоздаёт справочники карьера и чистит смену.
 */
class DemoPrepare extends Command
{
    use GuardsDemoMode;

    protected $signature = 'demo:prepare';
    protected $description = 'Засев демо-карьера (породы/забои/перегрузки/зоны/самосвалы/качество/пользователи + начальное состояние)';

    public function handle(DemoSeeder $seeder): int
    {
        if (!$this->checkDemoMode('demo:prepare')) {
            return self::FAILURE;
        }

        $this->info('▶ Засев демо-карьера...');
        $summary = $seeder->prepare();

        if (!empty($summary['miners_without_distance'])) {
            $this->warn('⚠ Забои без расстояний до отвалов — исключены из распределения: '
                . implode(', ', $summary['miners_without_distance']));
        }

        $this->info("✓ Готово:");
        $this->table(['Сущность', 'Кол-во'], [
            ['Породы', $summary['rocks']],
            ['Забои', $summary['miners']],
            ['Перегрузки', $summary['dumps']],
            ['Зоны', $summary['zones']],
            ['Самосвалы', $summary['trucks']],
        ]);
        $this->info('Учётные записи (основные панели): admin@simqa.ru / dispatcher@simqa.ru / master@simqa.ru / driver1..8@simqa.ru / operator1..4@simqa.ru — пароль 12345asdf');
        $this->info('Учётные записи (демо-стенд лендинга): demo_disp@ / demo_master@ / demo_service@ / demo_driver@ / demo_excavator@ / demo_admin@simqa.ru — пароль demo12345');
        $this->info('→ Запустите смену: php artisan demo:run-shift');
        return self::SUCCESS;
    }
}