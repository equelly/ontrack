<?php

namespace App\Events;

use Illuminate\Broadcasting\Channel;
use Illuminate\Broadcasting\InteractsWithSockets;
use Illuminate\Contracts\Broadcasting\ShouldBroadcastNow;
use Illuminate\Foundation\Events\Dispatchable;
use Illuminate\Queue\SerializesModels;

/**
 * ShiftReset — broadcast'ится командой demo:reset по завершении сброса смены.
 *
 * Проблема: demo:reset запускается в фоне (nohup ... &) из runDemoShift()/
 * stopDemoShift(). Сброс асинхронный — в момент вызова loadData() в stopDemoShift()
 * рейсы ещё не удалены, а runDemoShift() вообще не обновляет панель. Без события
 * «данные очищены» диспетчер не знает когда обновляться → графики (Chart.js под
 * wire:ignore) + KPI остаются со СТАРЫМИ данными прошлой смены до первого
 * .truck-updated нового рейса (а это уже первая точка новой смены, не «пусто»).
 *
 * Фикс: demo:reset по завершении broadcast'ит .shift-reset на dispatcher + master.
 * Echo-слушатели в _scripts.blade.php триггерят refresh-dispatcher-data /
 * refresh-master-data → loadData() сбрасывает кэш computed (см. MainDispatcherPanel::
 * loadData — analytics_trends и др. в unset-списке) → analytics_trends пересчитывается
 * пустым (рейсов нет) → #analytics-data JSON морфится в пустой → morph-хук в
 * _analytics-tab.blade.php переинитит Chart.js по пустым данным → графики сброшены
 * без перезагрузки страницы.
 *
 * ВАЖНО: ShouldBroadcastNow (не ShouldBroadcast) — broadcast синхронно, без
 * queue: demo:reset идёт в фоновом artisan-процессе, queue-воркер в среде
 * может не работать → «данные очищены», а панели не узнают и держат старые
 * графики. Same reasons as DispatcherNotification / LoadingCompleted.
 */
class ShiftReset implements ShouldBroadcastNow
{
    use Dispatchable, InteractsWithSockets, SerializesModels;

    public function broadcastOn(): array
    {
        // Обе панели — диспетчер (графики/KPI аналитики) и мастер (свои счётчики).
        return [
            new Channel('dispatcher'),
            new Channel('master'),
        ];
    }

    public function broadcastAs(): string
    {
        return 'shift-reset';
    }

    public function broadcastWith(): array
    {
        return [
            'reset_at' => now()->toIso8601String(),
        ];
    }
}
