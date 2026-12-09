<?php

namespace App\Events;

use Illuminate\Broadcasting\Channel;
use Illuminate\Broadcasting\InteractsWithSockets;
use Illuminate\Broadcasting\PrivateChannel;
use Illuminate\Contracts\Broadcasting\ShouldBroadcast;
use Illuminate\Foundation\Events\Dispatchable;
use Illuminate\Queue\SerializesModels;

class DispatcherNotification implements ShouldBroadcast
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