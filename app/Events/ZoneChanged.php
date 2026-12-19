<?php

namespace App\Events;

use App\Models\Truck;
use Illuminate\Broadcasting\Channel;
use Illuminate\Broadcasting\InteractsWithSockets;
use Illuminate\Contracts\Broadcasting\ShouldBroadcastNow;
use Illuminate\Foundation\Events\Dispatchable;
use Illuminate\Queue\SerializesModels;

/**
 * Смена зоны разгрузки самосвала: '.zone.changed' на канал truck.{id} —
 * панель водителя перерисовывает маршрут/место разгрузки.
 *
 * ВАЖНО: ShouldBroadcastNow (не ShouldBroadcast) — broadcast синхронно,
 * без queue. Queue-воркер в среде не гарантирован (BroadcastEvent jobs
 * не обрабатываются) → водитель узнаёт о смене зоны только вручную.
 * См. DispatcherNotification / LoadingCompleted — та же схема.
 */
class ZoneChanged implements ShouldBroadcastNow
{
    use Dispatchable, InteractsWithSockets, SerializesModels;

    public Truck $truck;
    public string $newZone;
    public string $newDump;

    public function __construct(Truck $truck, string $newZone, string $newDump) 
    {
        $this->truck = $truck;
        $this->newZone = $newZone;
        $this->newDump = $newDump;
    }

    public function broadcastOn()
    {
        return new Channel('truck.' . $this->truck->id);
    }

    public function broadcastWith(): array
    {
        return [
            'truck_id' => $this->truck->id,
            'truck_number' => $this->truck->number,
            'new_zone' => $this->newZone,
            'new_dump' => $this->newDump,
            'message' => "Место разгрузки изменено: {$this->newDump} - {$this->newZone}",
        ];
    }

    public function broadcastAs(): string
    {
        return 'zone.changed';
    }
}