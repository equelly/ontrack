<?php

namespace App\Console\Commands;

use App\Services\Demo\DemoSeeder;
use Illuminate\Console\Command;
/**
 * demo:prepare — полный засев демо-карьера для презентации Минцифры.
 *
 * Создаёт целостный мир (породы, забои, перегрузки, зоны, самосвалы, расстояния,
 * качество, пользователи) + начальное операционное состояние (маршруты назначены).
 * Идемпотентен — повторный запуск пересоздаёт данные с нуля.
 */
class DemoPrepare extends Command
{
    protected $signature = 'demo:prepare';
    protected $description = 'Засев демо-карьера (породы/забои/перегрузки/зоны/самосвалы/качество/пользователи + начальное состояние)';

    public function handle(DemoSeeder $seeder): int
    {
        $this->info('▶ Засев демо-карьера...');
        $summary = $seeder->prepare();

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