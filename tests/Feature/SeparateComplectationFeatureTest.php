<?php

namespace Tests\Feature;

use App\Models\Mashine;
use App\Models\MashineSet;
use App\Models\Set;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Livewire\Livewire;
use Tests\TestCase;

/**
 * Раздельная комплектация для экскаваторов и автомобилей.
 *
 * Раньше: в mashines лежат оба вида техники без признака типа, каталог
 * sets один → автомобили получали те же позиции, что и экскаваторы.
 * Теперь: mashines.type + sets.type, списки раздельные, кросс-типовые
 * привязки блокируются на сервере.
 *
 * Прогон на SQLite :memory: (phpunit env) через demo:prepare + Livewire.
 */
class SeparateComplectationFeatureTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Artisan::call('demo:prepare');
    }

    /** Миграция/демо проставили тип техники по факту парка. */
    public function test_demo_fleet_gets_machine_types(): void
    {
        // Автомобили пришли из trucks (номера вида А001АА)
        $auto = Mashine::where('number', 'А001АА')->first();
        $this->assertNotNull($auto, 'mashines должен содержать А001АА из trucks');
        $this->assertSame(Mashine::TYPE_AUTOMOBILE, $auto->type);
        $this->assertSame('Автомобиль А001АА', $auto->label());

        // Экскаваторы пришли из miners (имена вида ЭКГ-10)
        $exc = Mashine::where('number', 'ЭКГ-10')->first();
        $this->assertNotNull($exc, 'mashines должен содержать ЭКГ-10 из miners');
        $this->assertSame(Mashine::TYPE_EXCAVATOR, $exc->type);
        $this->assertSame('ЭКГ-10', $exc->label());

        // Весь парк типизирован без исключений
        $this->assertSame(
            0,
            Mashine::whereNotIn('type', [Mashine::TYPE_EXCAVATOR, Mashine::TYPE_AUTOMOBILE])->count(),
            'каждая единица техники имеет тип',
        );
    }

    /** Каталоги позиций раздельные; одно название допустимо в обоих списках. */
    public function test_sets_catalog_is_split_by_type(): void
    {
        $excavatorSet = Set::firstOrCreate(['name' => 'Фильтр', 'type' => Set::TYPE_EXCAVATOR]);
        $automobileSet = Set::firstOrCreate(['name' => 'Фильтр', 'type' => Set::TYPE_AUTOMOBILE]);

        $this->assertNotSame($excavatorSet->id, $automobileSet->id, 'одно имя — две позиции в разных каталогах');
        $this->assertSame(1, Set::ofType(Set::TYPE_EXCAVATOR)->where('name', 'Фильтр')->count());
        $this->assertSame(1, Set::ofType(Set::TYPE_AUTOMOBILE)->where('name', 'Фильтр')->count());

        // Подбор позиций по типу техники (используется в форме заявки)
        $auto = Mashine::where('number', 'А001АА')->first();
        $ids = $auto->typeSets()->pluck('id');
        $this->assertTrue($ids->contains($automobileSet->id));
        $this->assertFalse($ids->contains($excavatorSet->id));
    }

    /** Админ-панель: добавление позиции в выбранный тип каталога. */
    public function test_admin_addset_creates_position_in_selected_type(): void
    {
        $admin = User::where('email', 'admin@simqa.ru')->firstOrFail();

        Livewire::actingAs($admin)
            ->test(\App\Livewire\AdminPanel::class)
            ->set('newSetType', Set::TYPE_AUTOMOBILE)
            ->set('newSetName', 'Камера 24"')
            ->call('addSet');

        $this->assertSame(
            1,
            Set::ofType(Set::TYPE_AUTOMOBILE)->where('name', 'Камера 24"')->count(),
            'позиция создана в автомобильном каталоге',
        );
        $this->assertSame(
            0,
            Set::ofType(Set::TYPE_EXCAVATOR)->where('name', 'Камера 24"')->count(),
            'экскаваторный каталог не затронут',
        );

        // Дубль внутри типа отклоняется, то же имя в другом типе — разрешено
        Livewire::actingAs($admin)
            ->test(\App\Livewire\AdminPanel::class)
            ->set('newSetType', Set::TYPE_EXCAVATOR)
            ->set('newSetName', 'Камера 24"')
            ->call('addSet');

        $this->assertSame(1, Set::ofType(Set::TYPE_EXCAVATOR)->where('name', 'Камера 24"')->count());
    }

    /** Раздел «Расходники» админки: вкладки двух каталогов, список только активного. */
    public function test_admin_references_tab_shows_split_lists(): void
    {
        $admin = User::where('email', 'admin@simqa.ru')->firstOrFail();
        Set::firstOrCreate(['name' => 'Зуб ковша', 'type' => Set::TYPE_EXCAVATOR]);
        Set::firstOrCreate(['name' => 'Камера 24"', 'type' => Set::TYPE_AUTOMOBILE]);

        $panel = Livewire::actingAs($admin)
            ->test(\App\Livewire\AdminPanel::class)
            ->call('setTab', 'references');

        // Вкладки обоих каталогов присутствуют
        $panel->assertSee('Экскаваторы')->assertSee('Автомобили');

        // Активен экскаваторный каталог по умолчанию
        $panel->assertSee('Зуб ковша')->assertDontSee('Камера 24"');

        // Переключение на автомобили меняет список
        $panel->call('setSetType', Set::TYPE_AUTOMOBILE)
            ->assertSee('Камера 24"')
            ->assertDontSee('Зуб ковша');
    }

    /** Кросс-типовая галочка в деталях заявки не привязывается. */
    public function test_toggle_set_rejects_cross_type_attachment(): void
    {
        $master = User::where('email', 'master@simqa.ru')->firstOrFail();
        $auto = Mashine::where('number', 'А001АА')->firstOrFail();
        $excavatorSet = Set::firstOrCreate(['name' => 'Ковш', 'type' => Set::TYPE_EXCAVATOR]);
        $automobileSet = Set::firstOrCreate(['name' => 'Камера', 'type' => Set::TYPE_AUTOMOBILE]);

        Livewire::actingAs($master)
            ->test(\App\Livewire\MasterPanel::class)
            ->call('toggleSet', $auto->id, $excavatorSet->id);

        $this->assertSame(
            0,
            MashineSet::where('mashine_id', $auto->id)->where('set_id', $excavatorSet->id)->count(),
            'экскаваторная позиция не привязывается к автомобилю',
        );

        Livewire::actingAs($master)
            ->test(\App\Livewire\MasterPanel::class)
            ->call('toggleSet', $auto->id, $automobileSet->id);

        $this->assertSame(
            1,
            MashineSet::where('mashine_id', $auto->id)->where('set_id', $automobileSet->id)->count(),
            'автомобильная позиция привязывается к автомобилю',
        );
    }

    /** Заявка сохраняет только позиции типа выбранной техники. */
    public function test_create_order_filters_foreign_type_sets(): void
    {
        $master = User::where('email', 'master@simqa.ru')->firstOrFail();
        $auto = Mashine::where('number', 'А001АА')->firstOrFail();
        $excavatorSet = Set::firstOrCreate(['name' => 'Зубья ковша', 'type' => Set::TYPE_EXCAVATOR]);
        $automobileSet = Set::firstOrCreate(['name' => 'Тормозные колодки', 'type' => Set::TYPE_AUTOMOBILE]);

        Livewire::actingAs($master)
            ->test(\App\Livewire\MasterPanel::class)
            ->set('newOrderMashineId', $auto->id)
            ->set('newOrderContent', 'Комплектация автомобиля — тест раздельных каталогов')
            ->set('newOrderSets', [$excavatorSet->id, $automobileSet->id])
            ->call('createOrder');

        $attached = MashineSet::where('mashine_id', $auto->id)->pluck('set_id')->all();
        $this->assertContains($automobileSet->id, $attached, 'своя позиция сохранена');
        $this->assertNotContains($excavatorSet->id, $attached, 'чужая позиция отфильтрована');
    }
}
