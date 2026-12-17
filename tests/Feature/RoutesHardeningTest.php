<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Tests\TestCase;

/**
 * Закрытие публичных маршрутов (аудит промышленной безопасности).
 *
 * Раньше без авторизации были доступны:
 *   - Route::resource('drivers') — ПОЛНЫЙ CRUD самосвалов (index/store/show/
 *     update/destroy), включая удаление самосвала гостем;
 *   - GET /test (TestComponent) — песочница с write-действиями:
 *     saveMiningOrders, distribute, autoDistributeTrucks, setTruckStatus,
 *     emergencyBreakdown, fixCurrentShift;
 *   - GET /dump/distribution — статистика распределения (утечка данных);
 *   - POST /api/driver/status — стоял ВНЕ sanctum-группы в routes/api.php;
 *   - GET /user/* — CRUD отвалов/забоев/пород + POST /user/distribute
 *     (только auth, без ролей — водитель мог удалять зоны и дёргать
 *     оптимизацию);
 *   - GET /main — view не существует (500).
 *
 * Всё это удалено: управление — только в Livewire-панелях за
 * auth+roles. Данные тесты — регрессионная защита от возврата.
 */
class RoutesHardeningTest extends TestCase
{
    use RefreshDatabase;

    /**
     * Удалённые маршруты: для гостя — 404 (маршрута больше нет).
     * 404 приходит из роутера до какого-либо middleware, поэтому
     * проверяется именно «маршрут отсутствует», а не «доступ запрещён».
     */
    public static function deletedRoutesProvider(): array
    {
        return [
            'GET /drivers (resource index)'      => ['GET', '/drivers'],
            'GET /drivers/1 (resource show)'     => ['GET', '/drivers/1'],
            'GET /drivers/1/edit (edit)'         => ['GET', '/drivers/1/edit'],
            'POST /drivers (store)'              => ['POST', '/drivers'],
            'PUT /drivers/1 (update)'             => ['PUT', '/drivers/1'],
            'DELETE /drivers/1 (destroy)'        => ['DELETE', '/drivers/1'],
            'GET /test (TestComponent)'          => ['GET', '/test'],
            'GET /dump/distribution'             => ['GET', '/dump/distribution'],
            'GET /main (view не существует)'     => ['GET', '/main'],
            'GET /user/dump (legacy CRUD)'       => ['GET', '/user/dump'],
            'GET /user/dumps (legacy CRUD)'      => ['GET', '/user/dumps'],
            'GET /user/dumps/create'             => ['GET', '/user/dumps/create'],
            'GET /user/miners (resource)'        => ['GET', '/user/miners'],
            'POST /user/miners (store)'          => ['POST', '/user/miners'],
            'GET /user/rocks'                    => ['GET', '/user/rocks'],
            'GET /user/distribution'             => ['GET', '/user/distribution'],
            'GET /user/distribution-status'      => ['GET', '/user/distribution-status'],
            'POST /user/distribute (AJAX)'       => ['POST', '/user/distribute'],
            'GET /user/test-optimal-zone/1'     => ['GET', '/user/test-optimal-zone/1'],
            'POST /api/driver/status (был вне sanctum)' => ['POST', '/api/driver/status'],
        ];
    }

    /**
     * @dataProvider deletedRoutesProvider
     */
    public function test_deleted_route_returns_404_for_guest(string $method, string $uri): void
    {
        $this->{$this->lowerMethod($method)}($uri)->assertNotFound();
    }

    /**
     * Удалённые маршруты недоступны и авторизованному пользователю —
     * чтобы после чистки не осталось «полузакрытых» версий.
     *
     * @dataProvider deletedRoutesProvider
     */
    public function test_deleted_route_returns_404_for_authenticated_user(string $method, string $uri): void
    {
        Artisan::call('demo:prepare');
        $user = User::where('email', 'dispatcher@simqa.ru')->firstOrFail();

        $this->actingAs($user)
            ->{$this->lowerMethod($method)}($uri)
            ->assertNotFound();
    }

    /**
     * Панели за auth+roles: гость уходит на логин (302),
     * а не получает содержимое.
     */
    public function test_guest_is_redirected_to_login_from_panels(): void
    {
        foreach (['/driver', '/master', '/admin-panel', '/excavator', '/maintenance', '/dispatcher'] as $uri) {
            $this->get($uri, ['Referer' => '/'])->assertRedirect(route('login'));
        }
    }

    /**
     * Публичные страницы (лендинг, вход, gate стенда, CSRF-heartbeat)
     * остаются доступны — чистка их не задела.
     */
    public function test_public_pages_remain_available(): void
    {
        $this->get('/')->assertOk();
        $this->get('/login')->assertOk();
        $this->get('/stand/access')->assertOk();
        $this->getJson('/refresh-csrf')->assertOk()->assertJsonStructure(['csrf_token']);
    }

    /**
     * Диспетчер входит в свою панель — защищённые маршруты
     * после удаления legacy продолжают работать.
     */
    public function test_dispatcher_panel_still_works_for_dispatcher(): void
    {
        Artisan::call('demo:prepare');
        $dispatcher = User::where('email', 'dispatcher@simqa.ru')->firstOrFail();

        $this->actingAs($dispatcher)->get('/dispatcher')->assertOk();
    }

    /** Водитель по-прежнему может открыть свою панель. */
    public function test_driver_panel_still_works_for_driver(): void
    {
        Artisan::call('demo:prepare');

        $driver = User::where('email', 'driver1@simqa.ru')->firstOrFail();

        $this->actingAs($driver)->get('/driver')->assertOk();
    }

    private function lowerMethod(string $method): string
    {
        return 'json' === strtolower($method) ? 'json' : strtolower($method);
    }
}
