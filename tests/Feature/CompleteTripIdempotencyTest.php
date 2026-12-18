<?php

namespace Tests\Feature;

use App\Models\Dump;
use App\Models\MiningOrder;
use App\Models\Truck;
use App\Models\TruckTrip;
use App\Models\User;
use App\Models\Zone;
use App\Services\TruckStatusService;
use App\Support\VolumeConverter;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Livewire\Livewire;
use Tests\TestCase;

/**
 * Идемпотентность завершения рейса (аудит пром-безопасности).
 *
 * Две найденные проблемы:
 *
 * 1. ДВОЙНОЕ СПИСАНИЕ ТОПЛИВА: deductFuelForTrip() был «перенесён» из
 *    DriverPanel::completeTrip() в TruckStatusService::onCompleted()
 *    (единая точка), но старый блок в панели не удалили — каждый ручной
 *    рейс списывал топливо ДВАЖДЫ (панель + сервис), причём панельное
 *    списание шло ДО смены статуса: при сбое перехода топливо пропадало
 *    «в никуда».
 *
 * 2. ГОНКА ДВОЙНОГО КЛИКА: два запроса completeTrip в полёте одновременно
 *    (плохая связь, replay) — второй видел активный рейс и «unloading»,
 *    оба проходили в onCompleted → дубли счётчиков зоны/дампа и уведомлений.
 *
 * Теперь: топливо списывается один раз внутри транзакции завершения,
 * а changeStatus('completed') под lockForUpdate по активному рейсу
 * определяет «гонку уже выиграл параллельный вызов» (статус в БД уже
 * 'completed') и выходит тихо.
 */
class CompleteTripIdempotencyTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Artisan::call('demo:prepare');
    }

    /** Самосвал на выгрузке с активным рейсом: дистанция 20 км, расход 30 л/100км, масса 10 т. */
    private function makeUnloadingTruck(): array
    {
        $driver = User::where('email', 'driver1@simqa.ru')->firstOrFail();
        $truck = Truck::where('number', 'А001АА')->firstOrFail();

        // Демо-мир оставляет на самосвале свой активный рейс — закрываем,
        // чтобы тест работал с единственным подконтрольным рейсом
        // (иначе latest() выбирал бы чужой рейс).
        TruckTrip::where('truck_id', $truck->id)
            ->whereNull('completed_at')
            ->update(['completed_at' => now()]);

        $order = MiningOrder::whereNull('truck_id')->firstOrFail();
        $zone = Zone::where('dump_id', $order->dump_id)->firstOrFail();
        $zone->update(['volume' => 0, 'capacity' => 1000, 'delivery' => true]);

        $order->update([
            'truck_id' => $truck->id,
            'zone_id'  => $zone->id,
            'distance_km' => 20,
        ]);

        $truck->truckModel->update(['fuel_consumption' => 30]);
        $truck->update(['status' => 'unloading', 'fuel_level' => 100.0]);

        $trip = TruckTrip::create([
            'truck_id'        => $truck->id,
            'driver_id'       => $driver->id,
            'miner_id'        => $order->miner_id,
            'dump_id'         => $order->dump_id,
            'mining_order_id' => $order->id,
            'zone_id'         => $zone->id,
            'load_volume'     => 10,
            'started_at'      => now(),
        ]);

        return [$driver, $truck, $trip, $zone, $order->dump_id];
    }

    /**
     * РЕГРЕССИЯ двойного списания: один рейс = ровно одно списание.
     * 20 км × 1.5 / 100 × 30 л = 9 л. До фикса панель + сервис списывали
     * по 9 л каждый (осталось бы 82, а не 91).
     */
    public function test_single_completion_deducts_fuel_exactly_once(): void
    {
        [$driver, $truck, $trip, $zone, $dumpId] = $this->makeUnloadingTruck();

        Livewire::actingAs($driver)
            ->test(\App\Livewire\DriverPanel::class)
            ->set('selectedTruckId', $truck->id)
            ->call('selectTruck')
            ->call('completeTrip');

        $truck->refresh();
        $this->assertEqualsWithDelta(91.0, (float) $truck->fuel_level, 0.001, 'Топливо должно списаться ровно один раз: 100 − 9');

        $this->assertNotNull($trip->fresh()->completed_at, 'Рейс должен быть закрыт');

        $expectedVolume = VolumeConverter::tonsToM3(10, VolumeConverter::defaultDensity());
        // zones.volume — DECIMAL с округлением до 0.1 м³
        $this->assertEqualsWithDelta($expectedVolume, (float) $zone->fresh()->volume, 0.05, 'Объём зоны должен вырасти на один рейс');

        $dump = Dump::find($dumpId);
        $this->assertSame(1, $dump->trips_count, 'Счётчик рейсов дампа должен вырасти на 1');
    }

    /** Двойной клик (второй запрос после первого): ничего не задваивается. */
    public function test_second_click_is_a_silent_no_op(): void
    {
        [$driver, $truck, $trip, $zone, $dumpId] = $this->makeUnloadingTruck();

        Livewire::actingAs($driver)
            ->test(\App\Livewire\DriverPanel::class)
            ->set('selectedTruckId', $truck->id)
            ->call('selectTruck')
            ->call('completeTrip');

        $fuelAfter = (float) $truck->fresh()->fuel_level;
        $volumeAfter = (float) $zone->fresh()->volume;
        $tripsAfter = Dump::find($dumpId)->trips_count;

        // Второй клик — уже НОВЫЙ запрос (панель смонтирована заново):
        // рейс закрыт, самосвал «completed» — тихий no-op.
        Livewire::actingAs($driver)
            ->test(\App\Livewire\DriverPanel::class)
            ->set('selectedTruckId', $truck->id)
            ->call('selectTruck')
            ->call('completeTrip');

        $this->assertEqualsWithDelta($fuelAfter, (float) $truck->fresh()->fuel_level, 0.001, 'Повторный клик не должен списывать топливо');
        $this->assertEqualsWithDelta($volumeAfter, (float) $zone->fresh()->volume, 0.001, 'Повторный клик не должен менять объём зоны');
        $this->assertSame($tripsAfter, Dump::find($dumpId)->trips_count, 'Повторный клик не должен менять счётчик дампа');
        $this->assertNotNull($trip->fresh()->completed_at);
    }

    /**
     * ГОНКА: второй запрос смонтировался ДО коммита первого — его модель
     * самосвала ещё видит «unloading» и активный рейс. changeStatus под
     * lockForUpdate видит: активного рейса нет, статус в БД уже
     * «completed» → тихий no-op, без дублей счётчиков.
     */
    public function test_race_with_stale_truck_model_is_a_no_op(): void
    {
        [$driver, $truck, $trip, $zone, $dumpId] = $this->makeUnloadingTruck();

        app(TruckStatusService::class)->changeStatus($truck, 'completed');

        $fuelAfter = (float) $truck->fresh()->fuel_level;
        $volumeAfter = (float) $zone->fresh()->volume;
        $tripsAfter = Dump::find($dumpId)->trips_count;
        $completedAt = $trip->fresh()->completed_at;
        $this->assertNotNull($completedAt);

        // «Протухшая» модель: статус в памяти — как до коммита первого вызова
        $staleTruck = Truck::find($truck->id);
        $staleTruck->status = 'unloading';
        $staleTruck->setRelation('trips', $staleTruck->trips()->get());

        app(TruckStatusService::class)->changeStatus($staleTruck, 'completed');

        $fresh = $staleTruck->fresh();
        $this->assertEqualsWithDelta($fuelAfter, (float) $fresh->fuel_level, 0.001, 'Гонка не должна списывать топливо повторно');
        $this->assertEqualsWithDelta($volumeAfter, (float) $zone->fresh()->volume, 0.001, 'Гонка не должна задваивать объём зоны');
        $this->assertSame($tripsAfter, Dump::find($dumpId)->trips_count, 'Гонка не должна задваивать счётчик дампа');
        $this->assertSame(
            $completedAt->format('Y-m-d H:i:s'),
            $trip->fresh()->completed_at->format('Y-m-d H:i:s'),
            'completed_at не должен перезаписываться'
        );
        $freshStatus = $fresh->status instanceof \App\Enums\Truck\TruckStatus ? $fresh->status->value : $fresh->status;
        $this->assertSame('completed', $freshStatus);
    }

    /**
     * Битое состояние (не гонка): самосвал «unloading» в БД, но активного
     * рейса нет вообще. Раньше это был путь «status-only completion» —
     * так и должно остаться, иначе самосвал навсегда залипнет в unloading.
     */
    public function test_unloading_without_trip_still_completes_status(): void
    {
        [$driver, $truck, $trip, $zone, $dumpId] = $this->makeUnloadingTruck();

        // «Битое» состояние: рейс завершён принудительно, статус завис в unloading
        $trip->update(['completed_at' => now()]);
        $volumeBefore = (float) $zone->fresh()->volume;

        app(TruckStatusService::class)->changeStatus($truck, 'completed');

        $fresh = $truck->fresh();
        $freshStatus = $fresh->status instanceof \App\Enums\Truck\TruckStatus ? $fresh->status->value : $fresh->status;
        $this->assertSame('completed', $freshStatus, 'Статус должен смениться даже без активного рейса (не залипать в unloading)');
        $this->assertEqualsWithDelta($volumeBefore, (float) $zone->fresh()->volume, 0.001, 'Счётчики зоны трогать нельзя — данных рейса нет');
    }
}
