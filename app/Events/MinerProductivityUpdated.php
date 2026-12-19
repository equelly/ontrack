<?php

namespace App\Events;

use Illuminate\Broadcasting\Channel;
use Illuminate\Broadcasting\InteractsWithSockets;
use Illuminate\Contracts\Broadcasting\ShouldBroadcastNow;
use Illuminate\Foundation\Events\Dispatchable;
use Illuminate\Queue\SerializesModels;

/**
 * Обновление продуктивности забоя: '.miner-productivity-updated' на канал
 * 'dispatcher' — вкладка аналитики диспетчера перерисовывает KPI забоя.
 *
 * ВАЖНО: ShouldBroadcastNow (не ShouldBroadcast) — broadcast синхронно,
 * без queue. Queue-воркер в среде не гарантирован (BroadcastEvent jobs
 * не обрабатываются) → аналитика замирает до ручного обновления.
 * См. DispatcherNotification / LoadingCompleted — та же схема.
 */
class MinerProductivityUpdated implements ShouldBroadcastNow
{
    use Dispatchable, InteractsWithSockets, SerializesModels;

    public int $minerId;
    public array $data;

    public function __construct(int $minerId, array $data = [])
    {
        $this->minerId = $minerId;
        $this->data = $data;
    }

    public function broadcastOn(): array
    {
        return [
            new Channel('dispatcher'),
        ];
    }

    public function broadcastWith(): array
    {
        return [
            'miner_id' => $this->minerId,
            'miner_name' => $this->data['miner_name'] ?? null,            
            'target_load_time' => $this->data['target_load_time'] ?? null,
            'avg_load_time' => $this->data['avg_load_time'] ?? null,
            'avg_wait_time' => $this->data['avg_wait_time'] ?? null,
            'recommended_trucks' => $this->data['recommended_trucks'] ?? null,
            'current_trucks' => $this->data['current_trucks'] ?? null,
            'balance' => $this->data['balance'] ?? null,
            'time' => now()->format('H:i:s')
        ];
    }

    public function broadcastAs(): string
    {
        return 'miner-productivity-updated';
    }
}
