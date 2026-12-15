<?php

namespace Tests\Feature;

use App\Models\Mashine;
use App\Models\MashineSet;
use App\Models\Miner;
use App\Models\Set;
use App\Models\Truck;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Livewire\Livewire;
use Tests\TestCase;

/**
 * Раздельная комплектация в панелях водителя и машиниста.
 *
 * 0017 закрыл общую модалку мастера и каталоги админки, но собственные
 * формы панелей остались на Set::all(): при создании заявки водителю
 * подтягивались позиции комплектации экскаваторщика (и наоборот),
 * а галочки из карточки заявки привязывали чужой тип без проверки.
 * Теперь списки форм и серверные сохранения — только свой тип техники.
 *
 * Прогон на SQLite :memory: (phpunit env) через demo:prepare + Livewire.
 */
class DriverExcavatorOrderComplectationTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Artisan::call('demo:prepare');
    }

    /** Водитель: в форме новой заявки только автомобильные позиции. */
    public function test_driver_create_form_lists_only_automobile_sets(): void
    {
        $driver = User::where('email', 'driver1@simqa.ru')->firstOrFail();
        $truck = Truck::where('number', 'А001АА')->firstOrFail();
        Set::firstOrCreate(['name' => 'Зубья ковша экскаватора', 'type' => Set::TYPE_EXCAVATOR]);
        Set::firstOrCreate(['name' => 'Тормозные колодки', 'type' => Set::TYPE_AUTOMOBILE]);

        Livewire::actingAs($driver)
            ->test(\App\Livewire\DriverPanel::class)
            ->set('selectedTruckId', $truck->id)
            ->call('selectTruck')
            ->call('openCreateOrderModal')
            ->assertSee('Тормозные колодки')
            ->assertDontSee('Зубья ковша экскаватора');
    }

    /** Водитель: в карточке заявки позиции только своего типа. */
    public function test_driver_view_modal_lists_only_same_type_sets(): void
    {
        $driver = User::where('email', 'driver1@simqa.ru')->firstOrFail();
        $truck = Truck::where('number', 'А001АА')->firstOrFail();
        Set::firstOrCreate(['name' => 'Ролик гусеницы', 'type' => Set::TYPE_EXCAVATOR]);
        Set::firstOrCreate(['name' => 'Камера 24"', 'type' => Set::TYPE_AUTOMOBILE]);

        Livewire::actingAs($driver)
            ->test(\App\Livewire\DriverPanel::class)
            ->set('selectedTruckId', $truck->id)
            ->call('selectTruck')
            ->set('newOrderContent', 'Сцепление — тест карточки заявки')
            ->set('newOrderSets', [])
            ->call('createOrder');

        $order = \App\Models\Order::where('mashine_id', $truck->mashine_id)->latest('id')->first();

        Livewire::actingAs($driver)
            ->test(\App\Livewire\DriverPanel::class)
            ->set('selectedTruckId', $truck->id)
            ->call('selectTruck')
            ->call('viewOrder', $order->id)
            ->assertSee('Камера 24"')
            ->assertDontSee('Ролик гусеницы');
    }

    /** Заявка водителя сохраняет только автомобильные позиции. */
    public function test_driver_create_order_attaches_only_same_type_sets(): void
    {
        $driver = User::where('email', 'driver1@simqa.ru')->firstOrFail();
        $truck = Truck::where('number', 'А001АА')->firstOrFail();
        $excavatorSet = Set::firstOrCreate(['name' => 'Зубья ковша', 'type' => Set::TYPE_EXCAVATOR]);
        $automobileSet = Set::firstOrCreate(['name' => 'Тормозные колодки', 'type' => Set::TYPE_AUTOMOBILE]);

        Livewire::actingAs($driver)
            ->test(\App\Livewire\DriverPanel::class)
            ->set('selectedTruckId', $truck->id)
            ->call('selectTruck')
            ->set('newOrderContent', 'ТО самосвала — тест раздельной комплектации')
            ->set('newOrderSets', [$excavatorSet->id, $automobileSet->id])
            ->call('createOrder');

        $attached = MashineSet::where('mashine_id', $truck->mashine_id)->pluck('set_id')->all();
        $this->assertContains($automobileSet->id, $attached, 'своя позиция сохранена');
        $this->assertNotContains($excavatorSet->id, $attached, 'экскаваторная позиция отфильтрована');
    }

    /** Самосвал без карточки оборудования: карточка создаётся типом «автомобиль». */
    public function test_driver_autocreated_mashine_gets_automobile_type(): void
    {
        $driver = User::where('email', 'driver1@simqa.ru')->firstOrFail();
        $truck = Truck::where('number', 'А001АА')->firstOrFail();
        // Отвязываем карточку — как у самосвала, впервые попавшего в заявку
        $truck->update(['mashine_id' => null]);

        Livewire::actingAs($driver)
            ->test(\App\Livewire\DriverPanel::class)
            ->set('selectedTruckId', $truck->id)
            ->call('selectTruck')
            ->set('newOrderContent', 'Первая заявка — карточка создаётся автоматически')
            ->set('newOrderSets', [])
            ->call('createOrder');

        $mashine = Mashine::where('number', 'Самосвал ' . $truck->number)->first();
        $this->assertNotNull($mashine, 'карточка оборудования создана');
        $this->assertSame(Mashine::TYPE_AUTOMOBILE, $mashine->type, 'тип — автомобиль');
        $this->assertSame('Автомобиль Самосвал ' . $truck->number, $mashine->label());
    }

    /** Кросс-типовая галочка в карточке заявки водителя не привязывается. */
    public function test_driver_toggle_set_rejects_cross_type(): void
    {
        $driver = User::where('email', 'driver1@simqa.ru')->firstOrFail();
        $auto = Mashine::where('number', 'А001АА')->firstOrFail();
        $excavatorSet = Set::firstOrCreate(['name' => 'Ковш', 'type' => Set::TYPE_EXCAVATOR]);
        $automobileSet = Set::firstOrCreate(['name' => 'Камера', 'type' => Set::TYPE_AUTOMOBILE]);

        Livewire::actingAs($driver)
            ->test(\App\Livewire\DriverPanel::class)
            ->call('toggleSet', $auto->id, $excavatorSet->id);

        $this->assertSame(
            0,
            MashineSet::where('mashine_id', $auto->id)->where('set_id', $excavatorSet->id)->count(),
            'экскаваторная позиция не привязывается к автомобилю',
        );

        Livewire::actingAs($driver)
            ->test(\App\Livewire\DriverPanel::class)
            ->call('toggleSet', $auto->id, $automobileSet->id);

        $this->assertSame(
            1,
            MashineSet::where('mashine_id', $auto->id)->where('set_id', $automobileSet->id)->count(),
            'автомобильная позиция привязывается',
        );
    }

    /** Машинист: в форме новой заявки только экскаваторные позиции. */
    public function test_excavator_create_form_lists_only_excavator_sets(): void
    {
        $operator = User::where('email', 'operator1@simqa.ru')->firstOrFail();
        $excMashine = Mashine::where('number', 'ЭКГ-10')->firstOrFail();
        $miner = Miner::where('mashine_id', $excMashine->id)->firstOrFail();
        Set::firstOrCreate(['name' => 'Зубья ковша экскаватора', 'type' => Set::TYPE_EXCAVATOR]);
        Set::firstOrCreate(['name' => 'Тормозные колодки', 'type' => Set::TYPE_AUTOMOBILE]);

        Livewire::actingAs($operator)
            ->test(\App\Livewire\ExcavatorPanel::class)
            ->set('selectedMinerId', $miner->id)
            ->call('openCreateOrderModal')
            ->assertSee('Зубья ковша экскаватора')
            ->assertDontSee('Тормозные колодки');
    }

    /** Заявка машиниста сохраняет только экскаваторные позиции. */
    public function test_excavator_create_order_attaches_only_same_type_sets(): void
    {
        $operator = User::where('email', 'operator1@simqa.ru')->firstOrFail();
        $excMashine = Mashine::where('number', 'ЭКГ-10')->firstOrFail();
        $miner = Miner::where('mashine_id', $excMashine->id)->firstOrFail();
        $excavatorSet = Set::firstOrCreate(['name' => 'Зубья ковша', 'type' => Set::TYPE_EXCAVATOR]);
        $automobileSet = Set::firstOrCreate(['name' => 'Тормозные колодки', 'type' => Set::TYPE_AUTOMOBILE]);

        Livewire::actingAs($operator)
            ->test(\App\Livewire\ExcavatorPanel::class)
            ->set('selectedMinerId', $miner->id)
            ->set('newOrderContent', 'Замена зубьев — тест раздельной комплектации')
            ->set('newOrderSets', [$excavatorSet->id, $automobileSet->id])
            ->call('saveOrder');

        $attached = MashineSet::where('mashine_id', $excMashine->id)->pluck('set_id')->all();
        $this->assertContains($excavatorSet->id, $attached, 'своя позиция сохранена');
        $this->assertNotContains($automobileSet->id, $attached, 'автомобильная позиция отфильтрована');
    }
}
