<?php

namespace Tests\Feature;

use App\Livewire\MaintenancePanel;
use App\Livewire\MasterPanel;
use App\Models\Mashine;
use App\Models\Order;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Livewire\Livewire;
use Tests\TestCase;

/**
 * Видимость осмотра и оценки заявки в контуре «Заявки».
 *
 * По процессу заявку осматривает сервисная служба и выставляет
 * критичность + время восстановления. Раньше эти данные жили только
 * в панели мастера (инлайн-редакторы) — на вкладке «Заявки»
 * диспетчера/мастера и в деталях заявки их не было видно: не понять,
 * осмотрена ли заявка вообще. Теперь:
 *  - карточка заявки на вкладке показывает критичность, осмотревшего
 *    (или «не осмотрена»), оценку времени и исполнителя;
 *  - модалка «Детали заявки» — блок Осмотрел/Критичность/Время
 *    восстановления/Выполнена (кто и когда);
 *  - оценка времени принимает до 144 часов (6 суток): плановое
 *    устранение отклонения может ждать запчастей/окна в графике,
 *    прежний потолок 8 часов резал реальные случаи.
 *
 * Прогон на SQLite :memory: (phpunit env) через demo:prepare + Livewire:
 * демо-сидер уже создаёт осмотренные заявки (inspector_id + inspected_at
 * + estimated_minutes + priority), на них и ассертим.
 */
class OrderInspectionVisibilityTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Artisan::call('demo:prepare');
    }

    /** Осмотренная демо-заявка с критичностью и оценкой времени. */
    private function inspectedOrder(): Order
    {
        $order = Order::whereNotNull('inspector_id')
            ->whereNotNull('estimated_minutes')
            ->where('priority', Order::PRIORITY_CRITICAL)
            ->firstOrFail();

        $this->assertTrue($order->isInspected());

        return $order;
    }

    /** Карточка на вкладке «Заявки»: осмотр, критичность, время, исполнитель. */
    public function test_requests_tab_card_shows_inspection_criticality_and_estimate(): void
    {
        $master = User::where('email', 'master@simqa.ru')->firstOrFail();
        $order = $this->inspectedOrder();

        Livewire::actingAs($master)
            ->test(MasterPanel::class)
            ->set('activeTab', 'requests')
            ->assertSee($order->inspector->name)              // кто осмотрел
            ->assertSee($order->priorityLabel())              // критичность
            ->assertSee($order->estimatedTimeFormatted())     // оценка времени
            ->assertDontSee('не осмотрена');
    }

    /** Карточка неосмотренной заявки честно показывает «не осмотрена». */
    public function test_requests_tab_card_marks_uninspected_order(): void
    {
        $master = User::where('email', 'master@simqa.ru')->firstOrFail();
        $mashine = Mashine::query()->firstOrFail();

        Order::create([
            'content'     => 'Течь ГЦС, проверять при ТО',
            'mashine_id'  => $mashine->id,
            'category_id' => Order::currentCategory()->id,
            'user_id_req' => $master->id,
        ]);

        Livewire::actingAs($master)
            ->test(MasterPanel::class)
            ->set('activeTab', 'requests')
            ->assertSee('не осмотрена');
    }

    /** Модалка деталей: блок Осмотрел/Критичность/Время/Выполнена. */
    public function test_order_details_modal_shows_inspection_section(): void
    {
        $master = User::where('email', 'master@simqa.ru')->firstOrFail();
        $order = $this->inspectedOrder();

        Livewire::actingAs($master)
            ->test(MasterPanel::class)
            ->set('activeTab', 'requests')
            ->call('viewOrder', $order->id)
            ->assertSee('Критичность')
            ->assertSee('Осмотрел')
            ->assertSee('Время восстановления')
            ->assertSee('Выполнена')
            ->assertSee($order->inspector->name)
            ->assertSee($order->estimatedTimeFormatted());
    }

    /** Оценка времени: до 144 часов включительно принимается. */
    public function test_estimated_time_accepts_up_to_144_hours(): void
    {
        $mechanic = User::where('email', 'mechanic@simqa.ru')->firstOrFail();
        $order = $this->inspectedOrder();

        Livewire::actingAs($mechanic)
            ->test(MaintenancePanel::class)
            ->call('updateEstimatedTime', $order->id, 144, 0);

        $this->assertSame(144 * 60, $order->fresh()->estimated_minutes);
        $this->assertSame($mechanic->id, $order->fresh()->inspector_id);
    }

    /** Оценка времени: свыше 144 часов отклоняется, значение не меняется. */
    public function test_estimated_time_rejects_over_144_hours(): void
    {
        $mechanic = User::where('email', 'mechanic@simqa.ru')->firstOrFail();
        $order = $this->inspectedOrder();
        $before = $order->estimated_minutes;

        Livewire::actingAs($mechanic)
            ->test(MaintenancePanel::class)
            ->call('updateEstimatedTime', $order->id, 145, 0)
            ->assertDispatched('notify');

        $this->assertSame($before, $order->fresh()->estimated_minutes);
    }
}
