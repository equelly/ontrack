<?php

namespace Tests\Feature;

use App\Livewire\MainDispatcherPanel;
use App\Models\Dump;
use App\Models\User;
use App\Models\Zone;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Livewire\Livewire;
use Tests\TestCase;

/**
 * Вкладка «Зоны разгрузки» панели диспетчера: стабильный DOM и группировка
 * зон по перегрузкам.
 *
 * Раньше getZonesProperty() не имел ORDER BY → после каждого UPDATE volume
 * (отработка разгрузки) СУБД возвращала строки в новом порядке → карточки
 * перескакивали при каждом realtime-обновлении.
 *
 * Теперь: перегрузки — отдельные блоки-карточки, отсортированные по названию;
 * зоны внутри — по id; у каждой карточки стабильный wire:key. Изменение
 * объёмов/статусов НЕ меняет порядок.
 *
 * Прогон на SQLite :memory: (phpunit env) через demo:prepare + Livewire.
 * Демо-мир: перегрузки 1-3 («Перегрузка №1/№2/№3»), зоны: 1-3 → П.№1,
 * 4-6 → П.№2, 7 → П.№3.
 */
class DispatcherZonesStableDomTest extends TestCase
{
    use RefreshDatabase;

    private User $dispatcher;

    protected function setUp(): void
    {
        parent::setUp();
        Artisan::call('demo:prepare');
        $this->dispatcher = User::where('email', 'dispatcher@simqa.ru')->firstOrFail();
    }

    /** Порядок блоков wire:key="dump-block-N" в HTML вкладки. */
    private function dumpBlockOrder(string $html): array
    {
        preg_match_all('/wire:key="dump-block-(\d+)"/', $html, $m);

        return array_map('intval', $m[1]);
    }

    /** Порядок карточек wire:key="zone-card-N" в HTML вкладки. */
    private function zoneCardOrder(string $html): array
    {
        preg_match_all('/wire:key="zone-card-(\d+)"/', $html, $m);

        return array_map('intval', $m[1]);
    }

    /** Рендер панели: HTML вкладки (вкладки всегда в DOM, скрыты через x-show). */
    private function renderZonesTab(): string
    {
        return Livewire::test(MainDispatcherPanel::class)->html();
    }

    /** Блоки идут по НАЗВАНИЮ перегрузки, зоны внутри — по id. */
    public function test_zones_grouped_by_dump_and_sorted_by_dump_name(): void
    {
        // Меняем названия перегрузок: у первой (id=1) — «№9», у третьей (id=3) — «№0».
        // Порядок блоков должен стать по именам: №0, №2, №9 — а не по id.
        Dump::where('name_dump', 'Перегрузка №1')->update(['name_dump' => 'Перегрузка №9']);
        Dump::where('name_dump', 'Перегрузка №3')->update(['name_dump' => 'Перегрузка №0']);

        $this->actingAs($this->dispatcher);
        $html = $this->renderZonesTab();

        // Блоки: П.№0 (id=3) → П.№2 (id=2) → П.№9 (id=1)
        $this->assertSame([3, 2, 1], $this->dumpBlockOrder($html));
        // Карточки: Зона 7 (в П.№0), затем 4-6 (в П.№2), затем 1-3 (в П.№9)
        $this->assertSame([7, 4, 5, 6, 1, 2, 3], $this->zoneCardOrder($html));

        // Заголовок блока = название перегрузки, карточка = только зона
        $this->assertStringContainsString('Перегрузка №0', $html);
        $this->assertStringNotContainsString('Перегрузка №9 - Зона 1', $html);
    }

    /** Отработка разгрузок (изменение volume) НЕ пересортировывает карточки. */
    public function test_unload_volume_change_does_not_reshuffle_cards(): void
    {
        $this->actingAs($this->dispatcher);

        $before = $this->renderZonesTab();
        $dumpsBefore = $this->dumpBlockOrder($before);
        $cardsBefore = $this->zoneCardOrder($before);

        // «Отработка разгрузок»: объёмы выросли/упали, зона заполнена под крышку —
        // именно такие UPDATE раньше меняли физический порядок строк в выборке
        Zone::where('name_zone', 'Зона 6')->update(['volume' => 999999]);
        Zone::where('name_zone', 'Зона 1')->update(['volume' => 0]);
        Zone::where('name_zone', 'Зона 4')->increment('volume', 3000);
        Zone::where('name_zone', 'Зона 7')->update(['volume' => 1]);

        $after = $this->renderZonesTab();

        $this->assertSame($dumpsBefore, $this->dumpBlockOrder($after), 'порядок блоков перегрузок изменился');
        $this->assertSame($cardsBefore, $this->zoneCardOrder($after), 'порядок карточек зон изменился после отработки разгрузок');

        // Объём реально отрисовался новым — вкладка живая, просто без пересортировки
        $this->assertStringContainsString('999,999', $after);
    }

    /** Каждая зона получает карточку со стабильным wire:key. */
    public function test_every_zone_has_card_with_stable_key(): void
    {
        $this->actingAs($this->dispatcher);
        $html = $this->renderZonesTab();

        $cards = $this->zoneCardOrder($html);
        $this->assertCount(7, $cards, 'в демо-мире 7 зон');
        $this->assertEquals(range(1, 7), $cards, 'карточки идут по id внутри своих перегрузок');

        foreach (range(1, 3) as $dumpId) {
            $this->assertStringContainsString("wire:key=\"dump-block-{$dumpId}\"", $html);
        }
    }
}
