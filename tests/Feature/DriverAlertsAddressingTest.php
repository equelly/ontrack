<?php

namespace Tests\Feature;

use App\Livewire\DriverPanel;
use App\Models\AiAlert;
use App\Models\Truck;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Livewire\Livewire;
use Tests\TestCase;

/**
 * Адресность AI-алертов водителя: колокол показывает отклонения рейса
 * только по ТЕКУЩЕМУ самосвалу водителя.
 *
 * Раньше selectTruck() забирал выбранный самосвал, но не отпускал прежние
 * (trucks.driver_id копились), а driverTruckIds() собирал все когда-либо
 * «свои» машины + user->truck_id + session. Водитель, менявший машины в
 * селекторе, видел в колоколе алерты всех машин, на которых когда-либо
 * ездил, — «всё для всех».
 *
 * Теперь: один водитель — один текущий самосвал. selectTruck() отпускает
 * прежние привязки; driverTruckIds() = текущая привязка (+ назначенный
 * user->truck_id как фолбэк, пока машину не вёл другой водитель). Алерт
 * привязан к машине — его видит текущий водитель этой машины.
 *
 * Прогон на SQLite :memory: (phpunit env) через demo:prepare + Livewire.
 */
class DriverAlertsAddressingTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Artisan::call('demo:prepare');
    }

    private function alert(Truck $truck, string $title): AiAlert
    {
        return AiAlert::create([
            'type'        => AiAlert::TYPE_TRUCK_ANOMALY,
            'severity'    => AiAlert::SEVERITY_WARNING,
            'title'       => $title,
            'message'     => $title,
            'entity_type' => 'truck',
            'entity_id'   => $truck->id,
            'status'      => AiAlert::STATUS_NEW,
        ]);
    }

    /** Водитель видит алерты только своей машины — не чужие и не глобальные. */
    public function test_driver_sees_only_own_current_truck_alerts(): void
    {
        $d1 = User::where('email', 'driver1@simqa.ru')->firstOrFail();
        $d2 = User::where('email', 'driver2@simqa.ru')->firstOrFail();
        $t1 = Truck::where('driver_id', $d1->id)->firstOrFail();
        $t2 = Truck::where('driver_id', $d2->id)->firstOrFail();

        $this->alert($t1, 'СВОЙ-АНОМАЛИЯ-А001');
        $this->alert($t2, 'ЧУЖОЙ-АНОМАЛИЯ-А002');
        AiAlert::create([
            'type'        => AiAlert::TYPE_ZONE_OVERFLOW,
            'severity'    => AiAlert::SEVERITY_INFO,
            'title'       => 'ГЛОБАЛЬНЫЙ-ЗОНА',
            'message'     => 'зона',
            'entity_type' => 'zone',
            'entity_id'   => 999,
            'status'      => AiAlert::STATUS_NEW,
        ]);

        Livewire::actingAs($d1)
            ->test(DriverPanel::class)
            ->assertSee('СВОЙ-АНОМАЛИЯ-А001')
            ->assertDontSee('ЧУЖОЙ-АНОМАЛИЯ-А002')
            ->assertDontSee('ГЛОБАЛЬНЫЙ-ЗОНА');
    }

    /**
     * Смена машины: прежний самосвал отпускается, колокол показывает
     * алерты только новой машины (не копит историю).
     */
    public function test_switching_truck_releases_old_and_readdresses_alerts(): void
    {
        $d1 = User::where('email', 'driver1@simqa.ru')->firstOrFail();
        $t1 = Truck::where('driver_id', $d1->id)->firstOrFail();
        $t2 = Truck::where('number', '!=', $t1->number)->firstOrFail();

        $this->alert($t1, 'СТАРЫЙ-АНОМАЛИЯ');
        $this->alert($t2, 'НОВЫЙ-АНОМАЛИЯ');

        Livewire::actingAs($d1)
            ->test(DriverPanel::class)
            ->set('selectedTruckId', $t2->id)
            ->call('selectTruck')
            ->assertSee('НОВЫЙ-АНОМАЛИЯ')
            ->assertDontSee('СТАРЫЙ-АНОМАЛИЯ');

        $this->assertNull($t1->fresh()->driver_id, 'прежний самосвал должен быть отпущен');
        $this->assertSame($d1->id, $t2->fresh()->driver_id, 'новый самосвал привязан к водителю');
    }

    /**
     * Машину забрал другой водитель — прежний водитель её алерты больше
     * не видит (алерт живёт у текущего водителя машины).
     */
    public function test_previous_driver_loses_alerts_when_truck_taken(): void
    {
        $d1 = User::where('email', 'driver1@simqa.ru')->firstOrFail();
        $d2 = User::where('email', 'driver2@simqa.ru')->firstOrFail();
        $t1 = Truck::where('driver_id', $d1->id)->firstOrFail();
        $t2 = Truck::where('driver_id', $d2->id)->firstOrFail();

        $this->alert($t2, 'АНОМАЛИЯ-ПЕРЕХВАЧЕННОЙ-МАШИНЫ');

        // Водитель 1 забирает машину водителя 2
        Livewire::actingAs($d1)
            ->test(DriverPanel::class)
            ->set('selectedTruckId', $t2->id)
            ->call('selectTruck');

        $this->assertSame($d1->id, $t2->fresh()->driver_id);

        // В бою у каждого водителя своя сессия браузера; в тест-харнессе
        // сессия одна на процесс — чистим выбор машины водителя 1.
        session()->forget('selected_truck_id');

        Livewire::actingAs($d2)
            ->test(DriverPanel::class)
            ->assertDontSee('АНОМАЛИЯ-ПЕРЕХВАЧЕННОЙ-МАШИНЫ');
    }

    /**
     * Нет текущей машины (водитель ещё не выбрал или его машину забрали) —
     * колокол пуст: алерт живёт только у текущего водителя машины.
     */
    public function test_driver_without_current_truck_sees_no_alerts(): void
    {
        $d3 = User::where('email', 'driver3@simqa.ru')->firstOrFail();
        $t3 = Truck::where('driver_id', $d3->id)->firstOrFail();

        $this->alert($t3, 'АНОМАЛИЯ-БЕЗ-ВОДИТЕЛЯ');

        // Машину отпустили (смена смены/пересадка) — водитель её алерты
        // больше не видит
        $t3->update(['driver_id' => null]);
        session()->forget('selected_truck_id');

        Livewire::actingAs($d3)
            ->test(DriverPanel::class)
            ->assertDontSee('АНОМАЛИЯ-БЕЗ-ВОДИТЕЛЯ');
    }

    /** Подтвердить можно только свой алерт — чужой молча игнорируется. */
    public function test_acknowledge_only_own_alerts(): void
    {
        $d1 = User::where('email', 'driver1@simqa.ru')->firstOrFail();
        $d2 = User::where('email', 'driver2@simqa.ru')->firstOrFail();
        $t2 = Truck::where('driver_id', $d2->id)->firstOrFail();

        $foreign = $this->alert($t2, 'ЧУЖОЙ-НА-ПОДТВЕРЖДЕНИЕ');

        Livewire::actingAs($d1)
            ->test(DriverPanel::class)
            ->call('acknowledgeAlert', $foreign->id);

        $this->assertSame(AiAlert::STATUS_NEW, $foreign->fresh()->status, 'чужой алерт не подтверждается');
    }
}
