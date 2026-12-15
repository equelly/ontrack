<?php

namespace Tests\Feature;

use App\Enums\Truck\TruckStatus as TruckStatusEnum;
use App\Livewire\DriverPanel;
use App\Models\MiningOrder;
use App\Models\Truck;
use App\Models\TruckTrip;
use App\Models\TripPause;
use App\Services\TruckStatusService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Livewire\Livewire;
use Tests\TestCase;

/**
 * Мелкие шероховатости панели водителя:
 *
 * 1. Задержки на этапе погрузки — только логически верные причины:
 *    «Ожидание погрузки», «Погодные условия», «Другое» (пробки/дорожные
 *    работы/очередь на выгрузку к погрузке не относятся). Сервер дополнительно
 *    нормализует присланную причину к списку этапа.
 *
 * 2. Поломка + сброс рейса: водитель, оставшись без маршрута во время
 *    поломки, НЕ должен получать новый маршрут — самосвал остаётся в
 *    поломке до устранения неисправности, просто сбрасывается маршрут.
 *    Диспетчер по-прежнему может явным решением вывести самосвал в отстой.
 *
 * Прогон на SQLite :memory: (phpunit env) через demo:prepare + Livewire.
 */
class BreakdownRouteResetAndDelayReasonsTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Artisan::call('demo:prepare');
    }

    /**
     * Самосвал с активным рейсом (после demo:prepare все 8 самосвалов
     * в to_miner с активными trip). Тесты поломки/задержки работают от него.
     */
    private function truckOnRoute(): Truck
    {
        $truck = Truck::whereHas('trips', fn ($q) => $q->whereNull('completed_at'))->first();

        $this->assertNotNull($truck, 'демо-мир должен оставить самосвал с активным рейсом');
        return $truck;
    }

    /* ====================================================================
       1. ПРИЧИНЫ ЗАДЕРЖКИ НА ЭТАПЕ ПОГРУЗКИ
       ==================================================================== */

    /** Список причин зависит от этапа: погрузка — только три верные причины. */
    public function test_delay_reasons_depend_on_trip_phase(): void
    {
        $panel = new DriverPanel();

        // Этап погрузки: только логически верные причины
        foreach (['to_miner', 'waiting_loading', 'loading'] as $phase) {
            $panel->truck = new Truck(['status' => $phase]);
            $this->assertSame(
                ['waiting_loading', 'weather', 'other'],
                array_keys($panel->delayReasons()),
                "этап «{$phase}»: причины должны быть только [ожидание погрузки, погода, другое]"
            );
        }

        // Ход с грузом: обратные причины, «ожидание погрузки» недоступно
        $panel->truck = new Truck(['status' => 'transporting']);
        $this->assertSame(
            ['traffic', 'road_works', 'waiting_unloading', 'weather', 'other'],
            array_keys($panel->delayReasons())
        );

        // Списки содержат человекочитаемые подписи
        $panel->truck = new Truck(['status' => 'loading']);
        $this->assertSame('Ожидание погрузки', $panel->delayReasons()['waiting_loading']);
        $this->assertSame('Погодные условия', $panel->delayReasons()['weather']);
        $this->assertSame('Другое', $panel->delayReasons()['other']);
    }

    /** Модалка задержки на погрузке показывает только три опции. */
    public function test_delay_modal_shows_only_loading_reasons_on_loading_phase(): void
    {
        $driver = \App\Models\User::where('email', 'driver1@simqa.ru')->firstOrFail();
        $truck = $this->truckOnRoute();

        // Ставим самосвал на этап погрузки (рейс активен, фаза — движение к забою)
        $truck->update(['status' => 'to_miner']);

        Livewire::actingAs($driver)
            ->test(DriverPanel::class)
            ->set('selectedTruckId', $truck->id)
            ->call('selectTruck')
            ->call('openDelayModal')
            ->assertSet('showDelayModal', true)
            ->assertSeeHtml('<option value="waiting_loading">')
            ->assertSeeHtml('<option value="weather">')
            ->assertSeeHtml('<option value="other">')
            ->assertDontSeeHtml('<option value="traffic">')
            ->assertDontSeeHtml('<option value="road_works">')
            ->assertDontSeeHtml('<option value="waiting_unloading">');
    }

    /** Открытие модалки нормализует устаревшую причину («Пробки» → «Ожидание погрузки»). */
    public function test_open_delay_modal_normalizes_stale_reason(): void
    {
        $driver = \App\Models\User::where('email', 'driver1@simqa.ru')->firstOrFail();
        $truck = $this->truckOnRoute();

        $truck->update(['status' => 'loading']);

        Livewire::actingAs($driver)
            ->test(DriverPanel::class)
            ->set('selectedTruckId', $truck->id)
            ->call('selectTruck')
            // подсунули причину ходового этапа — на погрузке она невалидна
            ->set('delayReason', 'traffic')
            ->call('openDelayModal')
            ->assertSet('delayReason', 'waiting_loading')
            ->assertSet('showDelayModal', true);
    }

    /** Серверный guard: подтверждение задержки с чужой причиной → причина этапа. */
    public function test_confirm_delay_normalizes_reason_to_phase_list(): void
    {
        $driver = \App\Models\User::where('email', 'driver1@simqa.ru')->firstOrFail();
        $truck = $this->truckOnRoute();

        $trip = $truck->trips()->whereNull('completed_at')->latest('id')->first();
        $this->assertNotNull($trip);

        $truck->update(['status' => 'to_miner']);

        Livewire::actingAs($driver)
            ->test(DriverPanel::class)
            ->set('selectedTruckId', $truck->id)
            ->call('selectTruck')
            // спуфнутая причина: «очередь на выгрузку» на этапе погрузки
            ->set('delayReason', 'waiting_unloading')
            ->set('delayMinutes', 20)
            ->call('confirmDelay');

        $truck->refresh();
        $trip->refresh();
        $this->assertSame(TruckStatusEnum::Delayed, $truck->status, 'самосвал должен уйти в задержку');

        $pause = TripPause::where('truck_trip_id', $trip->id)->whereNull('ended_at')->latest('id')->first();
        $this->assertNotNull($pause, 'пауза рейса должна быть открыта');
        $typeValue = $pause->type instanceof \BackedEnum ? $pause->type->value : (string) $pause->type;
        $this->assertSame(
            'waiting_loading',
            $typeValue,
            'причина нормализована к «Ожидание погрузки», а не принята спуфнутая «очередь на выгрузку»'
        );
    }

    /* ====================================================================
       2. ПОЛОМКА + СБРОС РЕЙСА: ОСТАЁТСЯ В ПОЛОМКЕ, БЕЗ НОВОГО МАРШРУТА
       ==================================================================== */

    /** «Завершить рейс» во время поломки: маршрут сброшен, самосвал остаётся сломанным. */
    public function test_cancel_trip_during_breakdown_keeps_truck_broken_and_resets_route(): void
    {
        $service = app(TruckStatusService::class);
        $truck = $this->truckOnRoute();

        $trip = $truck->trips()->whereNull('completed_at')->latest('id')->first();
        $this->assertNotNull($trip, 'предусловие: активный рейс');

        // Закрепляем заявку за самосвалом (QB, как в диспетчерском флоу:
        // truck_id у MiningOrder не fillable — модельный update его игнорирует)
        $order = $trip->miningOrder;
        $this->assertNotNull($order, 'предусловие: у рейса есть заявка (маршрут)');
        MiningOrder::where('id', $order->id)->update(['truck_id' => $truck->id]);

        // Поломка → водитель сбрасывает маршрут («Завершить рейс» в поломке)
        $service->changeStatus($truck, 'breakdown');
        $service->resolveBreakdown($truck, false);

        $truck->refresh();
        $trip->refresh();

        // Самосвал ОСТАЛСЯ в поломке — до устранения неисправности
        $this->assertSame(TruckStatusEnum::Breakdown, $truck->status, 'самосвал должен остаться в поломке');
        $this->assertNull($truck->before_breakdown, 'возвращаться к прежнему статусу не к чему — рейса нет');
        $this->assertNotNull($truck->pause_started_at, 'таймер поломки продолжает идти');

        // Маршрут сброшен: рейс закрыт с нулевым объёмом, заявка свободна
        $this->assertNotNull($trip->completed_at, 'рейс закрыт');
        $this->assertEquals(0, (float) $trip->load_volume, 'объём рейса — ноль');
        $this->assertNull(MiningOrder::find($order->id)->truck_id, 'заявка освобождена');
        $this->assertNull(MiningOrder::find($order->id)->zone_id, 'зона заявки сброшена');

        // НОВОГО маршрута не назначено
        $this->assertNull(
            $truck->trips()->whereNull('completed_at')->first(),
            'новый рейс назначаться не должен — машина сломана'
        );
    }

    /** Панель водителя после сброса маршрута: только «Поломка устранена», без продолжения рейса. */
    public function test_driver_panel_after_route_reset_shows_only_fix_breakdown(): void
    {
        $driver = \App\Models\User::where('email', 'driver1@simqa.ru')->firstOrFail();
        $service = app(TruckStatusService::class);
        $truck = $this->truckOnRoute();

        $service->changeStatus($truck, 'breakdown');
        $service->resolveBreakdown($truck, false);

        Livewire::actingAs($driver)
            ->test(DriverPanel::class)
            ->set('selectedTruckId', $truck->id)
            ->call('selectTruck')
            ->assertSee('Поломка устранена')
            ->assertDontSee('Продолжить рейс')
            ->assertDontSee('Отменить рейс')
            ->assertDontSee('Получить маршрут');
    }

    /** «Поломка устранена» после сброса маршрута: в отстой, маршрут НЕ назначается сам. */
    public function test_breakdown_fixed_after_route_reset_goes_free_without_auto_route(): void
    {
        $service = app(TruckStatusService::class);
        $truck = $this->truckOnRoute();

        $service->changeStatus($truck, 'breakdown');
        $service->resolveBreakdown($truck, false); // маршрут сброшен, самосвал сломан

        $service->resolveBreakdown($truck, true);  // «Поломка устранена»

        $truck->refresh();
        $this->assertSame(TruckStatusEnum::Free, $truck->status, 'после устранения — отстой (free)');
        $this->assertNull($truck->before_breakdown);
        $this->assertNull($truck->pause_started_at, 'таймер поломки остановлен');
        $this->assertNull(
            $truck->trips()->whereNull('completed_at')->first(),
            'новый маршрут автоматически не назначается'
        );
    }

    /** Диспетчер по-прежнему может вывести сломанный самосвал в отстой явным решением. */
    public function test_dispatcher_can_still_force_broken_truck_to_free(): void
    {
        $service = app(TruckStatusService::class);
        $truck = $this->truckOnRoute();

        $service->changeStatus($truck, 'breakdown');
        $service->resolveBreakdown($truck, false); // отмена рейса: остаётся в поломке
        $this->assertSame(TruckStatusEnum::Breakdown, $truck->refresh()->status);

        // Новый путь диспетчера (WithTrucks): после отмены — явный перевод в отстой
        $service->changeStatus($truck, 'free', ['force' => true, 'reason' => 'dispatcher']);

        $truck->refresh();
        $this->assertSame(TruckStatusEnum::Free, $truck->status, 'диспетчер выводит самосвал в отстой');
        $this->assertNull($truck->before_breakdown);
        $this->assertNull($truck->pause_started_at);
        $this->assertNull($truck->trips()->whereNull('completed_at')->first(), 'без нового маршрута');
    }

    /** Поломка без отмены рейса: «Продолжить рейс» возвращает к прежнему статусу (не сломано этим фиксом). */
    public function test_breakdown_continue_trip_still_works(): void
    {
        $service = app(TruckStatusService::class);
        $truck = $this->truckOnRoute();

        $originalStatus = $truck->status;
        $trip = $truck->trips()->whereNull('completed_at')->latest('id')->first();
        $tripId = $trip->id;
        $order = $trip->miningOrder;
        $this->assertNotNull($order, 'предусловие: у рейса есть заявка (маршрут)');
        MiningOrder::where('id', $order->id)->update(['truck_id' => $truck->id]);

        $service->changeStatus($truck, 'breakdown');
        $service->resolveBreakdown($truck, true); // «Продолжить рейс»

        $truck->refresh();
        $this->assertSame($originalStatus, $truck->status, 'вернулись к прежнему статусу');
        $this->assertNull($truck->before_breakdown);
        $this->assertNull(TruckTrip::find($tripId)->completed_at, 'рейс продолжается — не закрыт');
        $this->assertSame($truck->id, MiningOrder::find($order->id)->truck_id, 'заявка не сброшена');
    }
}
