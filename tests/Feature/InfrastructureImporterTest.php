<?php

namespace Tests\Feature;

use App\Services\Simulation\InfrastructureImporter;
use App\Models\Rock;
use App\Models\Truck;
use App\Models\Miner;
use App\Models\Zone;
use App\Models\MinerDumpDistance;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * InfrastructureImporter — одна механика загрузки мира карьера:
 *   - демо (wipe=true): полный пересев из quarry.json;
 *   - внедрение (wipe=false): идемпотентный updateOrCreate по кодам,
 *     НЕ затирает ручные правки мастера (емкость зоны, статус самосвала).
 *
 * quarry.json — зеркало DemoScenario: 4 породы, 4 забоя, 8 самосвалов,
 * 7 зон, 3 перегрузки, 12 расстояний (пользователь: не забыть расстояния).
 */
class InfrastructureImporterTest extends TestCase
{
    use RefreshDatabase;

    private InfrastructureImporter $importer;

    protected function setUp(): void
    {
        parent::setUp();
        $this->importer = new InfrastructureImporter('quarry.json');
    }

    public function test_wipe_import_builds_full_world(): void
    {
        $counts = $this->importer->import(true);

        $this->assertSame(4, $counts['rocks']);
        $this->assertSame(4, $counts['miners']);
        $this->assertSame(8, $counts['trucks']);
        $this->assertSame(7, $counts['zones']);
        $this->assertSame(3, $counts['dumps']);
        $this->assertSame(12, $counts['distances']);
        $this->assertSame(2, $counts['quality']);

        $this->assertSame(4, Rock::count());
        $this->assertSame(4, Miner::count());
        $this->assertSame(8, Truck::count());
        $this->assertSame(7, Zone::count());
        $this->assertSame(12, MinerDumpDistance::count());
    }

    public function test_distances_present_for_every_miner_dump_pair(): void
    {
        $this->importer->import(true);

        foreach (Miner::all() as $miner) {
            $this->assertSame(3, MinerDumpDistance::where('miner_id', $miner->id)->count(),
                "У забоя {$miner->name_miner} должны быть расстояния до всех 3 перегрузок");
        }
    }

    public function test_zones_carry_rock_targets_and_capacity(): void
    {
        $this->importer->import(true);

        $z1 = Zone::where('name_zone', 'Зона 1')->first();
        $this->assertSame(22800.0, (float) $z1->capacity);
        $this->assertTrue($z1->delivery);
        $this->assertSame(['fe' => 34.5, 's' => 0.4], $z1->target_quality);
        // Зона 2 — под обваловкой: delivery=false
        $z2 = Zone::where('name_zone', 'Зона 2')->first();
        $this->assertFalse($z2->delivery);
    }

    public function test_no_wipe_is_idempotent_and_keeps_manual_edits(): void
    {
        $this->importer->import(true);

        // «Мастер руками поправил» пробег самосвала (вне JSON-контракта).
        Truck::where('number', 'А001АА')->update(['mileage' => 12345]);

        $this->importer->import(false); // идемпотентный ре-импорт (внедрение)

        // Поля вне JSON-контракта importer не трогает — пробег сохранён.
        $this->assertSame(12345, (int) Truck::where('number', 'А001АА')->value('mileage'));
        // Повторный импорт не плодит дубли: updateOrCreate по кодам.
        $this->assertSame(7, Zone::count());
        $this->assertSame(8, Truck::count());
        $this->assertSame(4, Miner::count());
        // Поля контракта (capacity) осознанно приводятся к файлу —
        // quarry.json остаётся источником истины для ёмкости.
        $this->assertSame(22800.0, (float) Zone::where('name_zone', 'Зона 1')->value('capacity'));
    }

    public function test_fill_fraction_random_in_demo_mode(): void
    {
        config(['app.demo_mode' => true]);
        $this->importer->import(true);

        foreach (Zone::all() as $zone) {
            $rho = $zone->volume / $zone->capacity;
            $this->assertGreaterThan(0, $rho, "{$zone->name_zone}: объём > 0");
            $this->assertLessThan(1, $rho, "{$zone->name_zone}: объём < capacity");
        }
    }
}
