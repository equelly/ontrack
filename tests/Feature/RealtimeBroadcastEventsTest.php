<?php

namespace Tests\Feature;

use App\Events\BermProgress;
use App\Events\DispatcherNotification;
use App\Events\MinerProductivityUpdated;
use App\Events\ShiftReset;
use App\Events\ZoneChanged;
use App\Events\ZoneFillWarning;
use Illuminate\Contracts\Broadcasting\ShouldBroadcastNow;
use PHPUnit\Framework\TestCase;

/**
 * Guard-тест после инцидента «демо идёт — панели замерли» (2026-12-18).
 *
 * Симптом: «запустить демо-смену» отрабатывает, тики пишут в БД, но панели
 * не обновляются — таймер 0мин, самосвалы «в отстое», живая картина появляется
 * только после ручного «обновить»/«планировать смену».
 *
 * Причина: события-обновляторы панелей реализовали ShouldBroadcast (через
 * очередь). BroadcastEvent jobs обрабатываются только запущенным queue:work,
 * а воркер в среде не гарантирован (исторически так и было — см. комментарии
 * в LoadingCompleted / ExcavatorNotification: «ShouldBroadcast через queue
 * НЕ работает»). Все события, доставляющие live-обновления панелей, обязаны
 * реализовывать ShouldBroadcastNow (broadcast синхронно, без очереди).
 *
 * Этот тест не даёт случайно вернуть их на очередь при рефакторинге.
 */
class RealtimeBroadcastEventsTest extends TestCase
{
    public static function criticalEventsProvider(): array
    {
        return [
            'DispatcherNotification (.truck-updated — все 4 панели, каждый тик демо)' => [DispatcherNotification::class],
            'ShiftReset (.shift-reset — сброс смены)'                                 => [ShiftReset::class],
            'ZoneChanged (.zone.changed — панель водителя)'                           => [ZoneChanged::class],
            'MinerProductivityUpdated (.miner-productivity-updated — аналитика)'      => [MinerProductivityUpdated::class],
            'ZoneFillWarning (.zone.fill.warning — предупреждение заполнения)'        => [ZoneFillWarning::class],
            'BermProgress (.berm.progress — прогресс обваловки)'                      => [BermProgress::class],
        ];
    }

    /**
     * @dataProvider criticalEventsProvider
     */
    public function test_panel_update_event_broadcasts_now(string $event): void
    {
        $this->assertContains(
            ShouldBroadcastNow::class,
            class_implements($event) ?: [],
            "{$event} должен implements ShouldBroadcastNow (broadcast синхронно, без queue-воркера). "
            . 'ShouldBroadcast (через очередь) в среде без воркера НЕ доходит до панелей: '
            . 'прогон идёт, а UI обновляется только вручную.'
        );
    }

    public function test_dispatcher_notification_broadcast_contract(): void
    {
        // Контракт фронта: _scripts.blade.php и #[On('echo:dispatcher,.truck-updated')]
        // слушают имя '.truck-updated' на каналах dispatcher/master/truck.{id}/miner.{id}.
        // Случайное переименование broadcastAs молча рвёт live-обновления всех панелей.
        $event = new DispatcherNotification(1, 'free', ['from' => 'transporting', 'to' => 'free'], null);

        $this->assertSame('truck-updated', $event->broadcastAs());
        $channels = array_map(
            fn ($c) => method_exists($c, 'name') ? $c->name() : (string) $c,
            $event->broadcastOn()
        );
        $this->assertContains('dispatcher', $channels);
        $this->assertContains('master', $channels);
        $this->assertContains('private-truck.1', $channels);
    }

    public function test_shift_reset_broadcast_contract(): void
    {
        $event = new ShiftReset();
        $this->assertSame('shift-reset', $event->broadcastAs());
        $this->assertGreaterThan(0, count($event->broadcastOn()));
    }
}
