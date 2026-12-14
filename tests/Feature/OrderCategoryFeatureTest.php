<?php

namespace Tests\Feature;

use App\Models\Category;
use App\Models\Mashine;
use App\Models\Order;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Tests\TestCase;

/**
 * Системные категории заявок — фиксированные позиции справочника
 * categories: id 1 = «текущие», id 2 = «выполненные», id 3 = «отклонено».
 *
 * Зачем фиксированные id (Order::ensureWorkingCategories — источник контракта):
 *  - orders.category_id имеет DEFAULT 1 + FK: на пустом справочнике вставка
 *    без явной категории молча падает — id 1 обязан существовать;
 *  - режим сравнения: пересевы демо-стенда дают одинаковые id от прогона к
 *    прогону, снимки/логи сравнимы без пересчёта ссылок;
 *  - боевой: деплой — migrate --force без --seed (deploy/README), позиции
 *    восстанавливает Order::workingCategory() при первой же заявке.
 *
 * Контракты:
 *  1) первое обращение workingCategory() на пустой БД ставит все три на 1/2/3;
 *  2) идемпотентность: повторный запуск не меняет ничего, отчёт пуст;
 *  3) категории не на своих позициях без заявок (в т.ч. обмен местами
 *     «текущие»@2 ↔ «выполненные»@1) → переезд на фиксированные id;
 *  4) позиция занята НЕ системной категорией → чужие данные не трогаем,
 *     название сеется на свободную позицию, runtime работает по названию;
 *  5) категория с заявками не двигается (FK), предупреждение в отчёте;
 *  6) demo:prepare (режим сравнения) дважды подряд даёт одинаковые позиции,
 *     демо-заявки — в «текущих» (id 1);
 *  7) сидер OrderCategorySeeder запускается отдельно и идемпотентен.
 */
class OrderCategoryFeatureTest extends TestCase
{
    use RefreshDatabase;

    public function test_first_working_category_call_establishes_fixed_positions(): void
    {
        $this->assertSame(0, Category::count());

        $current = Order::workingCategory(Order::CATEGORY_CURRENT);

        $this->assertSame(1, $current->id);
        $this->assertSame(2, Category::where('title', Order::CATEGORY_DONE)->value('id'));
        $this->assertSame(3, Category::where('title', Order::CATEGORY_REJECTED)->value('id'));
        // currentCategory — общий вход панелей и демо-севера
        $this->assertSame(1, Order::currentCategory()->id);
    }

    public function test_ensure_is_idempotent(): void
    {
        $before = Order::ensureWorkingCategories();
        $this->assertSame(3, Category::count());
        $this->assertNotSame([], $before); // первый запуск сеет с отчётом

        $snapshot = Category::orderBy('id')->pluck('title', 'id')->all();

        $second = Order::ensureWorkingCategories();

        $this->assertSame([], $second); // всё на месте — отчёт пуст
        $this->assertSame($snapshot, Category::orderBy('id')->pluck('title', 'id')->all());
        $this->assertSame(3, Category::count());
    }

    public function test_categories_at_wrong_ids_without_orders_move_to_fixed(): void
    {
        // «выполненные» засеяна первой (id 1), «текущие» — второй (id 2):
        // обмен местами — каждая системная категория занимает позицию другой.
        Category::create(['title' => Order::CATEGORY_DONE]);
        Category::create(['title' => Order::CATEGORY_CURRENT]);

        Order::ensureWorkingCategories();

        $this->assertSame(1, Category::where('title', Order::CATEGORY_CURRENT)->value('id'));
        $this->assertSame(2, Category::where('title', Order::CATEGORY_DONE)->value('id'));
        $this->assertSame(3, Category::where('title', Order::CATEGORY_REJECTED)->value('id'));
    }

    public function test_occupied_fixed_id_is_not_taken_from_foreign_category(): void
    {
        // Админская категория заняла id 1 — чужие данные не трогаем,
        // «текущие» сеется на свободную позицию, runtime ищет по названию.
        $admin = Category::create(['title' => 'Админская']);

        $report = Order::ensureWorkingCategories();

        $this->assertTrue($admin->fresh()->exists(), 'чужая категория не удаляется и не переносится');
        $current = Order::workingCategory(Order::CATEGORY_CURRENT);
        $this->assertNotSame(1, $current->id, 'позиция id 1 не отбирается у чужой категории');
        $this->assertSame($admin->id, Category::where('title', 'Админская')->value('id'));
        $this->assertNotEmpty(array_filter($report, fn ($line) => str_contains($line, 'занят')));
    }

    public function test_category_with_orders_stays_in_place(): void
    {
        // «текущие» на чужой позиции id 2 с заявкой: перенос сломал бы FK.
        Category::create(['id' => 1, 'title' => 'Админская']);
        $busy = Category::create(['id' => 2, 'title' => Order::CATEGORY_CURRENT]);
        $mashine = Mashine::create(['number' => 'ЭКГ-тест']);
        $user = User::create([
            'name' => 'Тест', 'email' => 't@t.ru', 'password' => 'x',
            'role' => 'operational', 'position' => 'master',
        ]);
        Order::create([
            'mashine_id'  => $mashine->id,
            'user_id_req' => $user->id,
            'category_id' => $busy->id,
            'content'     => 'заявка держит категорию',
        ]);

        $report = Order::ensureWorkingCategories();

        $this->assertSame(2, Category::where('title', Order::CATEGORY_CURRENT)->value('id'), 'не двигается');
        $this->assertNotEmpty(array_filter($report, fn ($line) => str_contains($line, 'заявки')));
        // runtime продолжает работать: find по названию возвращает ту же строку
        $this->assertSame(2, Order::workingCategory(Order::CATEGORY_CURRENT)->id);
        // остальные позиции — фиксированные
        $this->assertSame(3, Category::where('title', Order::CATEGORY_DONE)->value('id'));
    }

    public function test_demo_prepare_gives_same_fixed_positions_twice(): void
    {
        Artisan::call('demo:prepare');
        $first = Category::orderBy('id')->pluck('title', 'id')->all();
        $this->assertSame(
            [1 => Order::CATEGORY_CURRENT, 2 => Order::CATEGORY_DONE, 3 => Order::CATEGORY_REJECTED],
            $first,
        );
        // демо-заявки — «текущие» на позиции 1 (дефолт FK orders.category_id)
        $this->assertTrue(Order::where('category_id', 1)->exists());
        $this->assertSame(0, Order::whereNotIn('category_id', [1])->count());

        // повторный пересев: справочник затирается и сеется заново —
        // позиции обязаны совпасть (режим сравнения)
        Artisan::call('demo:prepare');
        $this->assertSame($first, Category::orderBy('id')->pluck('title', 'id')->all());
    }

    public function test_order_category_seeder_is_runnable_and_idempotent(): void
    {
        $this->artisan('db:seed', ['class' => 'OrderCategorySeeder', '--force' => true])->assertExitCode(0);
        $this->assertSame(3, Category::count());
        $snapshot = Category::orderBy('id')->pluck('title', 'id')->all();

        $this->artisan('db:seed', ['class' => 'OrderCategorySeeder', '--force' => true])->assertExitCode(0);

        $this->assertSame($snapshot, Category::orderBy('id')->pluck('title', 'id')->all());
        $this->assertSame(3, Category::count());
    }
}
