<?php

namespace Database\Seeders;

use App\Models\User;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\Hash;

/**
 * Демо-аккаунты для лендинга (блок 5 — интерактивный стенд).
 *
 * 6 аккаунтов с ролями, охватывающими все АРМ системы.
 * Пароль на все — demo12345. Логин по email (AuthenticatesUsers default).
 *
 * После входа LoginController::redirectTo() раскидывает по панелям:
 *   demo_disp       (dispatcher)              → /dispatcher
 *   demo_master     (master)                  → /master
 *   demo_service    (maintenance_dispatcher)  → /maintenance
 *   demo_driver     (driver)                  → /driver
 *   demo_excavator  (excavator_operator)      → /excavator
 *   demo_admin      (admin)                   → /admin-panel
 *
 * Сидер идемпотентен (updateOrCreate) — безопасно перезапускать:
 *   php artisan db:seed --class=DemoAccountsSeeder
 */
class DemoAccountsSeeder extends Seeder
{
    public function run(): void
    {
        $password = Hash::make('demo12345');

        $accounts = [
            [
                'name'     => 'Демо: Диспетчер',
                'email'    => 'demo_disp@simqa.ru',
                'position' => User::POSITION_DISPATCHER,
            ],
            [
                'name'     => 'Демо: Горный мастер',
                'email'    => 'demo_master@simqa.ru',
                'position' => User::POSITION_MASTER,
            ],
            [
                'name'     => 'Демо: Сервисная служба',
                'email'    => 'demo_service@simqa.ru',
                'position' => User::POSITION_MAINTENANCE_DISPATCHER,
            ],
            [
                'name'     => 'Демо: Водитель самосвала',
                'email'    => 'demo_driver@simqa.ru',
                'position' => User::POSITION_DRIVER,
            ],
            [
                'name'     => 'Демо: Машинист экскаватора',
                'email'    => 'demo_excavator@simqa.ru',
                'position' => User::POSITION_EXCAVATOR_OPERATOR,
            ],
            [
                'name'     => 'Демо: Администратор',
                'email'    => 'demo_admin@simqa.ru',
                'position' => User::POSITION_ADMIN,
            ],
        ];

        foreach ($accounts as $account) {
            User::updateOrCreate(
                ['email' => $account['email']],
                [
                    'name'     => $account['name'],
                    'password' => $password,
                    'position' => $account['position'],
                    // role вычисляется из position через карту модели — единый источник истины
                    'role'     => User::roleForPosition($account['position']),
                ]
            );
        }

        $this->command->info('✓ Создано/обновлено 6 демо-аккаунтов (пароль: demo12345):');
        foreach ($accounts as $a) {
            $this->command->info("  — {$a['email']} ({$a['position']})");
        }
    }
}