<?php

namespace Tests\Feature;

use App\Livewire\MainDispatcherPanel;
use App\Models\Miner;
use App\Models\User;
use App\Models\Zone;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;
use Tests\TestCase;

/**
 * Вкладка «Забои» панели диспетчера: готовность зон под текущую породу забоя.
 *
 *  • порода забоя не соответствует породе НИ ОДНОЙ зоны
 *      → «В работе»: бейдж «нет зоны», «Рекомендация»: «подготовить зону»;
 *  • зоны с породой есть, но ВСЕ не подготовлены (delivery=false)
 *      → «Рекомендация»: «подготовить: <зоны>» (без «нет зоны»);
 *  • есть подготовленная зона с породой → никаких доп. бейджей.
 *
 * Прогон на SQLite :memory: (phpunit env) через demo:prepare + Livewire.
 * Демо-мир: ЭКГ-10 (руда), ЭКГ-8И (песчаник), ЭКГ-5А (вскрыша), ЭКГ-12 (известняк);
 * зоны: руда — 1/4/7 (готовы), вскрыша — Зона 2 (НЕ готова) + Зона 6 (готова),
 * песчаник — Зона 3, известняк — Зона 5.
 */
class DispatcherMinerZoneReadinessTest extends TestCase
{
    use RefreshDatabase;

    private User $dispatcher;

    protected function setUp(): void
    {
        parent::setUp();
        Artisan::call('demo:prepare');
        $this->dispatcher = User::where('email', 'dispatcher@simqa.ru')->firstOrFail();
    }

    /** Демо-мир по умолчанию: у каждого забоя есть готовая зона — бейджей нет. */
    public function test_demo_world_shows_no_zone_warnings_by_default(): void
    {
        $this->actingAs($this->dispatcher);

        Livewire::test(MainDispatcherPanel::class)
            ->assertDontSeeHtml('нет зоны')
            ->assertDontSeeHtml('подготовить');
    }

    /** Породу не принимает ни одна зона → «нет зоны» + «подготовить зону». */
    public function test_rock_without_matching_zone_shows_no_zone_badge(): void
    {
        // ЭКГ-10 добывает руду — отвязываем руду от всех зон
        DB::table('rock_zone')->where('rock_id', Miner::where('name_miner', 'ЭКГ-10')->first()->current_rock_id)->delete();

        $this->actingAs($this->dispatcher);

        Livewire::test(MainDispatcherPanel::class)
            ->assertSeeHtml('нет зоны')
            ->assertSeeHtml('подготовить зону');
    }

    /** Зоны с породой есть, но все delivery=false → «подготовить: Зона 2, Зона 6». */
    public function test_unprepared_matching_zones_listed_in_recommendation(): void
    {
        // ЭКГ-5А (вскрыша): Зона 2 уже delivery=false, выключаем и Зону 6
        Zone::where('name_zone', 'Зона 6')->update(['delivery' => false]);

        $this->actingAs($this->dispatcher);

        Livewire::test(MainDispatcherPanel::class)
            ->assertSeeHtml('подготовить: Зона 2, Зона 6')
            // «нет зоны» — только когда породу не принимает НИ ОДНА зона;
            // здесь зоны есть, они просто не подготовлены
            ->assertDontSeeHtml('нет зоны');
    }

    /** Есть и неподготовленная, и готовая зона → ситуация штатная, бейджа нет. */
    public function test_prepared_zone_silences_recommendation(): void
    {
        // Демо-мир уже даёт такой случай для ЭКГ-5А: Зона 2 (false) + Зона 6 (true)
        $this->assertSame(false, Zone::where('name_zone', 'Зона 2')->first()->delivery);
        $this->assertSame(true, Zone::where('name_zone', 'Зона 6')->first()->delivery);

        $this->actingAs($this->dispatcher);

        Livewire::test(MainDispatcherPanel::class)
            ->assertDontSeeHtml('подготовить')
            ->assertDontSeeHtml('нет зоны');
    }

    /** Статусы геттера minerZoneReadiness считаются корректно по забоям. */
    public function test_readiness_property_computed_correctly(): void
    {
        $ecg10 = Miner::where('name_miner', 'ЭКГ-10')->first(); // руда
        $ecg5a = Miner::where('name_miner', 'ЭКГ-5А')->first(); // вскрыша

        $this->actingAs($this->dispatcher);
        $readiness = Livewire::test(MainDispatcherPanel::class)->instance()->minerZoneReadiness;

        $this->assertSame('ready', $readiness[$ecg10->id]['status']);
        $this->assertSame('ready', $readiness[$ecg5a->id]['status']);

        // Все зоны вскрыши не подготовлены → unprepared с перечнем названий
        Zone::where('name_zone', 'Зона 6')->update(['delivery' => false]);
        $readiness = Livewire::test(MainDispatcherPanel::class)->instance()->minerZoneReadiness;

        $this->assertSame('unprepared', $readiness[$ecg5a->id]['status']);
        $this->assertSame(['Зона 2', 'Зона 6'], $readiness[$ecg5a->id]['names']);

        // Руда не привязана ни к одной зоне → no_zones
        DB::table('rock_zone')->where('rock_id', $ecg10->current_rock_id)->delete();
        $readiness = Livewire::test(MainDispatcherPanel::class)->instance()->minerZoneReadiness;

        $this->assertSame('no_zones', $readiness[$ecg10->id]['status']);
        $this->assertSame('руда', $readiness[$ecg10->id]['rock']);
    }
}
