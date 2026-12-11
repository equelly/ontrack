<?php

namespace Tests\Unit;

use App\Services\Simulation\ShiftDataset;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Валидатор датасетов смены (ShiftDataset, формат v1).
 *
 * Контракты:
 *   - синтетический датасет демо-карьера проходит валидацию;
 *   - origin=synthetic распознаётся (не выдаём синтетику за историю);
 *   - структурные ошибки (нет чёрного ящика, нет объёмов по породам,
 *     битое время события, отрицательный орг. простой) — InvalidArgumentException;
 *   - list() видит датасеты в database/seeders/data/shifts/.
 */
class ShiftDatasetTest extends TestCase
{
    use RefreshDatabase;
    private string $path;

    protected function setUp(): void
    {
        parent::setUp();
        // Абсолютный путь — работает и в Laravel, и в чистом PHPUnit.
        $this->path = __DIR__ . '/../../database/seeders/data/shifts/2026-10-15-sinteticheskaya.json';
    }

    public function test_synthetic_dataset_loads_and_validates(): void
    {
        $ds = ShiftDataset::load($this->path);

        $this->assertSame(1, $ds->version());
        $this->assertSame(ShiftDataset::ORIGIN_SYNTHETIC, $ds->origin());
        $this->assertTrue($ds->isSynthetic());
        $this->assertSame('day', $ds->shiftType());
        $this->assertSame('2026-10-15', $ds->shiftDate());

        // Метрики факта — на месте (циклы: скорость/погрузка/разгрузка)
        $m = $ds->metrics();
        $this->assertGreaterThan(0, $m['avg_speed_kmh']);
        $this->assertGreaterThan(0, $m['avg_load_time_min']);
        $this->assertGreaterThan(0, $m['avg_unload_time_min']);
    }

    public function test_black_box_has_required_fact(): void
    {
        $ar = ShiftDataset::load($this->path)->actualResults();

        // Обязательные поля чёрного ящика (решение пользователя):
        // объёмы по породам + орг. простои погрузки/разгрузки.
        $this->assertNotEmpty($ar['volume_by_rock_m3']);
        $this->assertArrayHasKey('руда', $ar['volume_by_rock_m3']);
        $this->assertArrayHasKey('wait_loading_min', $ar);
        $this->assertGreaterThanOrEqual(0, (int) $ar['wait_loading_min']);
        $this->assertArrayHasKey('wait_unloading_min', $ar);
        $this->assertGreaterThanOrEqual(0, (int) $ar['wait_unloading_min']);
        $this->assertGreaterThan(0, (int) $ar['trips_count']);
    }

    public function test_events_use_stable_refs_not_ids(): void
    {
        foreach (ShiftDataset::load($this->path)->events() as $ev) {
            // entity_ref — номер самосвала / имя забоя, НЕ числовой id
            $this->assertNotEmpty($ev['entity_ref']);
            $this->assertIsString($ev['entity_ref']);
            $this->assertNotEquals((string) (int) $ev['entity_ref'], $ev['entity_ref'],
                'entity_ref выглядит как id БД — датасет должен ссылаться по коду');
        }
    }

    public function test_missing_black_box_rejected(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->writeTmp(['version' => 1, 'origin' => 'synthetic',
            'shift' => ['date' => '2026-10-15', 'type' => 'day'],
            'metrics' => ['avg_speed_kmh' => 20, 'avg_load_time_min' => 5, 'avg_unload_time_min' => 3],
            'events' => []]);
    }

    public function test_missing_volume_by_rock_rejected(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->writeTmp(['version' => 1, 'origin' => 'synthetic',
            'shift' => ['date' => '2026-10-15', 'type' => 'day'],
            'metrics' => ['avg_speed_kmh' => 20, 'avg_load_time_min' => 5, 'avg_unload_time_min' => 3],
            'events' => [],
            'actual_results' => ['trips_count' => 100, 'total_volume_m3' => 500,
                'wait_loading_min' => 0, 'wait_unloading_min' => 0]]);
    }

    public function test_bad_event_time_rejected(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->writeTmp(['version' => 1, 'origin' => 'synthetic',
            'shift' => ['date' => '2026-10-15', 'type' => 'day'],
            'metrics' => ['avg_speed_kmh' => 20, 'avg_load_time_min' => 5, 'avg_unload_time_min' => 3],
            'events' => [['time' => '25:99', 'entity' => 'truck', 'entity_ref' => 'А001АА',
                'duration_min' => 20]],
            'actual_results' => ['trips_count' => 1, 'total_volume_m3' => 5,
                'volume_by_rock_m3' => ['руда' => 5],
                'wait_loading_min' => 0, 'wait_unloading_min' => 0]]);
    }

    public function test_negative_downtime_rejected(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->writeTmp(['version' => 1, 'origin' => 'synthetic',
            'shift' => ['date' => '2026-10-15', 'type' => 'day'],
            'metrics' => ['avg_speed_kmh' => 20, 'avg_load_time_min' => 5, 'avg_unload_time_min' => 3],
            'events' => [['time' => '08:00', 'entity' => 'truck', 'entity_ref' => 'А001АА',
                'duration_min' => -5]],
            'actual_results' => ['trips_count' => 1, 'total_volume_m3' => 5,
                'volume_by_rock_m3' => ['руда' => 5],
                'wait_loading_min' => 0, 'wait_unloading_min' => 0]]);
    }

    public function test_bad_origin_rejected(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->writeTmp(['version' => 1, 'origin' => 'синтетический',
            'shift' => ['date' => '2026-10-15', 'type' => 'day'],
            'metrics' => ['avg_speed_kmh' => 20, 'avg_load_time_min' => 5, 'avg_unload_time_min' => 3],
            'events' => [],
            'actual_results' => ['trips_count' => 1, 'total_volume_m3' => 5,
                'volume_by_rock_m3' => ['руда' => 5],
                'wait_loading_min' => 0, 'wait_unloading_min' => 0]]);
    }

    public function test_list_sees_dataset_and_marks_synthetic(): void
    {
        $list = ShiftDataset::list();
        $this->assertArrayHasKey('2026-10-15-sinteticheskaya', $list);
        $this->assertSame('synthetic', $list['2026-10-15-sinteticheskaya']['origin']);
        $this->assertStringContainsString('синтетический', $list['2026-10-15-sinteticheskaya']['label']);
    }

    private function writeTmp(array $json): string
    {
        $tmp = storage_path('app/shift-dataset-test.json');
        @mkdir(dirname($tmp), 0775, true);
        file_put_contents($tmp, json_encode($json, JSON_UNESCAPED_UNICODE));
        return ShiftDataset::load($tmp)->shiftDate(); // load бросает при невалидности
    }
}
