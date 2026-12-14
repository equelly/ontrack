<?php

namespace Database\Seeders;

use App\Models\Order;
use Illuminate\Database\Seeder;

/**
 * Системные категории заявок — фиксированные позиции справочника categories:
 * id 1 = «текущие», id 2 = «выполненные», id 3 = «отклонено»
 * (App\Models\Order::WORKING_CATEGORY_IDS — единый источник позиций).
 *
 * Запуск:
 *   php artisan db:seed --class=OrderCategorySeeder --force
 * или через DatabaseSeeder / DemoSeeder::seedReferenceData() (demo:prepare).
 *
 * Зачем фиксированные id (подробно — Order::ensureWorkingCategories()):
 *  - orders.category_id: DEFAULT 1 + FK — на пустом справочнике вставка
 *    заявки без явной категории молча падает: id 1 обязан существовать;
 *  - режим сравнения: пересевы демо-стенда дают одинаковые id от прогона
 *    к прогону — снимки и логи сравнимы без пересчёта ссылок;
 *  - боевой: деплой идёт migrate --force без --seed (deploy/README) —
 *    позиции дополнительно восстанавливает Order::workingCategory()
 *    при первой же заявке, сеер — страховка для сеяных инсталляций.
 *
 * Идемпотентно: повторный запуск ничего не меняет.
 */
class OrderCategorySeeder extends Seeder
{
    public function run(): void
    {
        $this->command->info('  ✓ categories — системные категории заявок: id 1 «текущие», id 2 «выполненные», id 3 «отклонено»');

        foreach (Order::ensureWorkingCategories() as $line) {
            $this->command->info('    ' . $line);
        }
    }
}
