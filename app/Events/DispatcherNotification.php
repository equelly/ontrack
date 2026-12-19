<?php

namespace App\Events;

use Illuminate\Broadcasting\Channel;
use Illuminate\Broadcasting\InteractsWithSockets;
use Illuminate\Broadcasting\PrivateChannel;
use Illuminate\Contracts\Broadcasting\ShouldBroadcastNow;
use Illuminate\Foundation\Events\Dispatchable;
use Illuminate\Queue\SerializesModels;

/**
 * Универсальное real-time событие статусов самосвалов: вещается как
 * '.truck-updated' на каналы dispatcher / master / truck.{id} / miner.{id} —
 * через него панели диспетчера, мастера, экскаваторщика и водителя получают
 * live-обновления, в т.ч. на каждом тике демо-прогона (144 тика подряд).
 *
 * ВАЖНО: implements ShouldBroadcastNow (не ShouldBroadcast) — отправляет в
 * Reverb СИНХРОННО, без queue. ShouldBroadcast через queue НЕ работает без
 * запущенного queue:work (BroadcastEvent jobs не обрабатываются) → панели
 * замирают: прогон в БД идёт, а UI обновляется только по клику «обновить»/
 * «планировать смену». См. LoadingCompleted / ExcavatorNotification — та же
 * схема для тех же причин. Вызовы notifyDispatcher() в TruckStatusService
 * обёрнуты в try/catch — недоступный Reverb не ломает смену статуса.
 */
class DispatcherNotification implements ShouldBroadcastNow
{
    use Dispatchable, InteractsWithSockets, SerializesModels;

    public int $truckId;
    public string $status;
    public array $payload;
    public ?int $minerId;

    public function __construct(
        int $truckId,
        string $status,
        array $payload = [],
        ?int $minerId = null
    ) {
        $this->truckId = $truckId;
        $this->status = $status;
        $this->payload = $payload;
        $this->minerId = $minerId;
    }

    public function broadcastOn(): array
    {
        // Broadcast и на dispatcher, и на master — чтобы обе панели
        // получали обновления статусов самосвалов в real-time.
        $channels = [
            new Channel('dispatcher'),
            new Channel('master'),
        ];

        // truck.{id} — только для событий самосвала (truckId > 0).
        // Системные уведомления (смена статуса забоя/зоны, route-sync)
        // шлют truckId=0 — им канал самосвала не нужен (да и авторизация
        // truck.0 всё равно не пройдёт). Избегаем лишнего auth-запроса.
        if ($this->truckId) {
            $channels[] = new PrivateChannel("truck.{$this->truckId}");
        }

        // miner.{id} — панель ЭКСКАВАТОРЩИКА получает событие:
        //  • при смене статуса самосвала этого забоя (truckId>0, minerId из рейса)
        //    — убирает самосвал из очереди/перерисовывает карточки;
        //  • при смене статуса самого забоя (truckId=0, minerId из MinerStatusService)
        //    — обновляет бейдж статуса экскаватора.
        // В обоих случаях — штатная или принудительная смена диспетчером.
        if ($this->minerId) {
            $channels[] = new PrivateChannel("miner.{$this->minerId}");
        }

        return $channels;
    }

    public function broadcastWith(): array
    {
        return [
            'truck_id' => $this->truckId,
            'status' => $this->status,
            'payload' => $this->payload,
            'time' => now()->format('H:i:s')
        ];
    }

    public function broadcastAs(): string
    {
        return 'truck-updated';
    }
}