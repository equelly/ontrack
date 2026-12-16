<?php

namespace Tests\Feature;

use App\Enums\Truck\TruckStatus as TruckStatusEnum;
use App\Livewire\MainDispatcherPanel;
use App\Models\Truck;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Tests\TestCase;

/**
 * Панель диспетчера: метрика «Авто в работе» и подписи статусов
 * в модалке принудительной смены статуса.
 *
 * Регрессия #1 (сырой статус): модалка «Оставить "..."» держала свою
 * неполную копию подписей — без completed/maintenance/fueling/service —
 * и показывала сырой ключ из БД: «Оставить "completed"» для самосвала
 * «Ожидает назначения». Теперь карта одна (WithTrucks::status_labels).
 *
 * Регрессия #2 (подсчёт): «Авто в работе» считало «все кроме
 * free/completed/breakdown» — то есть обслуживание (maintenance)
 * ЗАСЧИТЫВАЛОСЬ в работу, а свободные/ожидающие назначения — нет.
 * Требование: в работе = весь парк, готовый к работе, — не в ремонте
 * (breakdown) и не в обслуживании (maintenance).
 */
class DispatcherTrucksInWorkAndStatusLabelsTest extends TestCase
{
    use RefreshDatabase;

    private function truck(string $status, string $number): Truck
    {
        return Truck::create([
            'number'        => $number,
            'load_capacity' => 20,
            'status'        => $status,
        ]);
    }

    /**
     * Панель диспетчера под тестом: _header.blade.php рендерит
     * Auth::user()->name — нужен залогиненный пользователь.
     */
    private function panel(): \Livewire\Features\SupportTesting\Testable
    {
        $user = \App\Models\User::factory()->create([
            'role'     => \App\Models\User::ROLE_OPERATIONAL,
            'position' => \App\Models\User::POSITION_DISPATCHER,
        ]);
        return Livewire::actingAs($user)->test(MainDispatcherPanel::class);
    }

    /**
     * «Авто в работе» = все, кроме ремонта и обслуживания:
     * свободные, ожидающие назначения, в рейсе, на заправке — парк готов.
     */
    public function test_working_trucks_counts_fleet_ready_to_work(): void
    {
        $this->truck('transporting', 'А001АА01'); // в рейсе
        $this->truck('free',         'А002АА02'); // в отстое — готов к работе
        $this->truck('completed',   'А003АА03'); // ожидает назначения — готов
        $this->truck('fueling',     'А004АА04'); // заправка — готов
        $this->truck('breakdown',   'А005АА05'); // ремонт — НЕ работает
        $this->truck('maintenance', 'А006АА06'); // обслуживание — НЕ работает

        $panel = $this->panel()->instance();

        $this->assertSame(4, $panel->working_trucks_count);
    }

    /**
     * Поломка и обслуживание — единственные, кто не «в работе».
     */
    public function test_working_trucks_excludes_only_breakdown_and_maintenance(): void
    {
        // Все 13 статусов enum, по одному самосвалу
        foreach (TruckStatusEnum::cases() as $index => $case) {
            $this->truck($case->value, sprintf('А%03dАА%02d', 100 + $index, $index + 1));
        }

        $panel = $this->panel()->instance();

        // 13 самосвалов, из них не работают 2 (поломка + обслуживание)
        $this->assertSame(11, $panel->working_trucks_count);
    }

    /**
     * Модалка смены статуса: для самосвала «Ожидает назначения»
     * (status=completed) опция показывает человекочитаемую подпись,
     * а не сырой ключ БД («Оставить "completed"»).
     */
    public function test_force_status_modal_shows_human_label_for_completed_truck(): void
    {
        $truck = $this->truck('completed', 'А007АА07');

        $this->panel()
            ->call('openForceStatusModal', $truck->id)
            // assertSeeHtml: без экранирования кавычек (assertSee
            // превращает " в &quot; и не находит текст)
            ->assertSeeHtml('Оставить "Ожидает назначения"')
            ->assertDontSeeHtml('Оставить "completed"');
    }

    /**
     * Карта подписей покрывает ВСЕ статусы enum — иначе любая новая
     * дырка в карте снова начнёт показывать сырой ключ в UI.
     */
    public function test_status_labels_cover_all_enum_values(): void
    {
        $panel = $this->panel()->instance();
        $labels = $panel->status_labels;

        // Порядок ключей карты не важен (таблица ищет по ключу) — важна полнота
        $expected = TruckStatusEnum::values();
        $actual = array_keys($labels);
        sort($expected);
        sort($actual);
        $this->assertSame(
            $expected,
            $actual,
            'Карта подписей должна покрывать ВСЕ статусы TruckStatus — иначе UI покажет сырой ключ'
        );

        foreach ($labels as $key => $entry) {
            $this->assertNotSame(
                $key,
                $entry['label'],
                "Подпись для '{$key}' совпадает с сырым ключом — UI покажет ключ"
            );
            foreach (['label', 'color', 'icon'] as $field) {
                $this->assertArrayHasKey($field, $entry, "У статуса '{$key}' нет поля '{$field}'");
            }
        }
    }
}
