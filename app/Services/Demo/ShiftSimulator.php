<?php

namespace App\Services\Demo;

use App\Enums\Truck\TruckStatus;
use App\Models\Miner;
use App\Models\Truck;
use App\Models\Zone;
use App\Models\TruckTrip;
use App\Models\ShiftReport;
use App\Models\User;
use App\Services\TruckStatusService;
use App\Services\MinerStatusService;
use App\Services\RouteAssignmentService;
use App\Services\BermService;
use App\Services\AnomalyDetectionService;
use Illuminate\Console\Command;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * ShiftSimulator — тик-движок прогона смены для демо.
 *
 * Compressed real-time: 144 тика по 5 сим-минут (смена 7:30→19:30 ≈ 12 реальных
 * минут при sleep 5с/тик). На каждом тике:
 *   1. стреляет скриптовыми событиями из DemoScenario::events() по времени;
 *   2. восстанавливает самосвалы/забои, чья задержка/поломка/ТО закончились;
 *   3. продвигает активные самосвалы по циклу to_miner→loading→transporting→
 *      unloading→completed через TruckStatusService::changeStatus (та же точка,
 *      что и ручной flow водителя);
 *   4. назначает маршруты свободным/завершившим (assignRoutesToAllFree);
 *   5. отправляет на заправку самосвалы с отложенным запросом.
 * Раз в час — AnomalyDetectionService::analyzeFleetMaintenance().
 * События (changeStatus) транслируются через Reverb → панели обновляются live.
 *
 * Вся логика обёрнута в try/catch — сбой одной операции не рвёт смену.
 */
class ShiftSimulator
{
    /** @var array<int,int> truckId => sim-минуты входа в текущую фазу цикла */
    private array $phaseStart = [];

    /** @var array<int,int> truckId => sim-минуты входа в waiting_loading (для FIFO очереди у забоя) */
    private array $waitingSince = [];

    /** @var array<string,bool> ключи уже сработавших событий (time|kind|entity) */
    private array $fired = [];

    /** @var array<int,array> активные восстановления: [entity, kind, ends, payload] */
    private array $recoveries = [];

    /** @var array<int,true> truckId => ожидает заправку (между рейсами) */
    private array $pendingFueling = [];

    /** @var array<int,array> truckId => [reason,duration] — задержка между рейсами */
    private array $pendingDelay = [];

    /** @var array<int,array> зафиксированные события смены для отчёта */
    private array $eventsLog = [];

    /** @var array<int,array> зафиксированные потери времени (ожидание/задержки):
     *  [{time, type, truck, location, duration_min}] для таблицы «Потери времени». */
    private array $timeLosses = [];

    /** @var array<string,string> code => label статусов забоя (из MinerStatus::defaultRows) */
    private array $minerStatusLabels = [];

    private array $trucksByNumber = [];
    private array $minersByName = [];
    private array $zonesByName = [];
    private ?int $adminId = null;
    /** miner_id => sim-минуты последнего назначения (для inter-assignment gap). */
    private array $lastAssignedSimAt = [];

    public function run(Command $cmd, bool $noWait = false): ShiftReport
    {
        $this->loadLookups();
        $cmd->info(sprintf('▶ Старт смены %s→%s, %d тиков (%d%s/тик)',
            DemoScenario::SHIFT_START, DemoScenario::SHIFT_END,
            DemoScenario::TOTAL_TICKS, DemoScenario::TICK_MINUTES,
            $noWait ? '' : 'с realtime 5с'));

        $startReal = microtime(true);

        for ($tick = 0; $tick <= DemoScenario::TOTAL_TICKS; $tick++) {
            $sim = $this->tickToMinutes($tick);
            $label = $this->minutesToHhmm($sim);

            $this->processEvents($sim, $label);
            $this->processRecoveries($sim, $label);
            $this->advanceTrucks($sim);
            $this->processPendingFueling($sim, $label);
            $this->processPendingDelay($sim, $label);
            $this->cleanupStaleTrips($sim);
            $this->assignFreeTrucks($sim);

            if ($tick > 0 && $tick % 12 === 0) {
                $cmd->info("  ⏱ {$label} — тик {$tick}/" . DemoScenario::TOTAL_TICKS);
                $this->dumpStatusCounts($cmd, $label);
            }

            if (!$noWait && $tick < DemoScenario::TOTAL_TICKS) {
                usleep(5_000_000); // 5 реальных секунд = 5 сим-минут
            }
        }

        $elapsed = round(microtime(true) - $startReal);
        $cmd->info("✓ Смена завершена за {$elapsed}s, рейсов завершено: " . $this->countCompletedTrips());
        $this->dumpFinalStatus($cmd);

        // Закрываем «хвосты»: самосвалы, всё ещё ждущие в очереди к забою на
        // конец смены, — фиксируем потерю до момента закрытия смены.
        $this->flushWaitingLosses($this->tickToMinutes(DemoScenario::TOTAL_TICKS));

        // Финал: закрыть застрявшие mid-фазе рейсы + самосвалы в free + убрать sim-clock
        // файл — иначе активные рейсы дают growing JS-таймер (>3ч после прогона, simNow
        // clamp к shiftEnd). См. finalizeShift().
        $this->finalizeShift();

        return $this->buildReport();
    }

    // ===== lookup =====

    private function loadLookups(): void
    {
        $this->trucksByNumber = Truck::all()->keyBy('number')->all();
        $this->minersByName   = Miner::all()->keyBy('name_miner')->all();
        $this->zonesByName    = Zone::all()->keyBy('name_zone')->all();
        // Метки статусов забоя (maintenance→«Обслуживание» и т.д.) — чтобы в Журнале
        // событий и таблице потерь не светились сырые code-ключи.
        $this->minerStatusLabels = \App\Models\MinerStatus::defaultRows()
            ->keyBy('code')->map(fn ($s) => $s->label)->all();
        $admin = User::where('position', 'admin')->first();
        $this->adminId = $admin?->id ?? 1;
    }

    private function tickToMinutes(int $tick): int
    {
        [$h, $m] = explode(':', DemoScenario::SHIFT_START);
        return ((int)$h * 60 + (int)$m) + $tick * DemoScenario::TICK_MINUTES;
    }

    private function minutesToHhmm(int $minutes): string
    {
        return sprintf('%02d:%02d', intdiv($minutes, 60), $minutes % 60);
    }

    private function hhmmToMinutes(string $hhmm): int
    {
        [$h, $m] = explode(':', $hhmm);
        return (int)$h * 60 + (int)$m;
    }

    // ===== события по таймлайну =====

    private function processEvents(int $sim, string $label): void
    {
        foreach (DemoScenario::events() as $ev) {
            $key = ($ev['time'] ?? '') . '|' . $ev['kind'] . '|' . ($ev['miner'] ?? $ev['truck'] ?? $ev['zone'] ?? '');
            if (!empty($this->fired[$key])) {
                continue;
            }
            if ($this->hhmmToMinutes($ev['time']) > $sim) {
                continue;
            }
            $this->fired[$key] = true;
            $this->dispatchEvent($ev, $sim, $label);
        }
    }

    private function dispatchEvent(array $ev, int $sim, string $label): void
    {
        try {
            switch ($ev['kind']) {
                case 'truck_breakdown':
                    if ($truck = $this->trucksByNumber[$ev['truck']] ?? null) {
                        app(TruckStatusService::class)->changeStatus($truck, 'breakdown');
                        $this->scheduleRecovery('truck', $truck->id, 'breakdown', $sim + (int)$ev['duration'], ['continue' => true]);
                        $this->logEvent($label, 'Поломка самосвала', $ev['truck'] . ' (ремонт ' . $ev['duration'] . ' мин)');
                        // Тип потери = 'Ремонт' (в $tlTypeLabel блейда/консоли — было
                        // 'Поломка самосвала'). Место = статус самосвала до поломки + такт
                        // смены (где в цикле сломался). before_breakdown установлен
                        // changeStatus выше; sim-время уже в колонке Время. Поля идут в
                        // jsonb totals отчёта — колонки БД не трогаем.
                        $statusEnum = \App\Enums\Truck\TruckStatus::tryFrom((string) $truck->before_breakdown);
                        $statusLabel = $statusEnum?->label() ?? (($truck->before_breakdown ?: '—'));
                        $tickN = DemoScenario::TICK_MINUTES > 0
                            ? intdiv(max(0, $sim - $this->hhmmToMinutes(DemoScenario::SHIFT_START)), DemoScenario::TICK_MINUTES)
                            : 0;
                        $this->recordTimeLoss($label, 'breakdown_truck', $ev['truck'], 'статус: ' . $statusLabel . ', такт ' . $tickN, (int) $ev['duration']);
                    }
                    break;

                case 'truck_delay':
                    if ($truck = $this->trucksByNumber[$ev['truck']] ?? null) {
                        // Задержка возможна только из to_miner/transporting — иначе откладываем до окна.
                        $st = $this->truckStatusValue($truck);
                        if (in_array($st, ['to_miner', 'transporting'], true)) {
                            app(TruckStatusService::class)->changeStatus($truck, 'delayed', [
                                'reason' => $ev['reason'],
                                'estimated_delay_minutes' => (int)$ev['duration'],
                            ]);
                            $this->scheduleRecovery('truck', $truck->id, 'delay', $sim + (int)$ev['duration'], []);
                            $reasonLabel = $this->pauseReasonLabel($ev['reason']);
                            $this->logEvent($label, 'Задержка самосвала', $ev['truck'] . ' (' . $reasonLabel . ', ' . $ev['duration'] . ' мин)');
                            // Немедленный путь задержки — фиксируем потерю (старт = $label, длительность = duration).
                            $this->recordTimeLoss($label, 'delayed', $ev['truck'], $reasonLabel, (int) $ev['duration']);
                        } else {
                            $this->pendingDelay[$truck->id] = [$ev['reason'], (int)$ev['duration']];
                        }
                    }
                    break;

                case 'truck_fueling':
                    if ($truck = $this->trucksByNumber[$ev['truck']] ?? null) {
                        $this->pendingFueling[$truck->id] = true;
                        $this->logEvent($label, 'Заправка (запланирована)', $ev['truck']);
                    }
                    break;

                case 'miner_breakdown':
                    if ($miner = $this->minersByName[$ev['miner']] ?? null) {
                        app(MinerStatusService::class)->changeStatus($miner, 'breakdown', $this->adminId);
                        $this->scheduleRecovery('miner', $miner->id, 'miner_status', $this->hhmmToMinutes($ev['ends']), ['status' => 'active']);
                        $this->logEvent($label, 'Поломка забоя', $ev['miner'] . ' → восстановление ' . $ev['ends']);
                        $this->recordTimeLoss($label, 'breakdown_miner', $ev['miner'], 'Поломка', max(0, $this->hhmmToMinutes($ev['ends']) - $sim));
                    }
                    break;

                case 'miner_planned':
                    if ($miner = $this->minersByName[$ev['miner']] ?? null) {
                        app(MinerStatusService::class)->changeStatus($miner, $ev['status'], $this->adminId);
                        $this->scheduleRecovery('miner', $miner->id, 'miner_status', $this->hhmmToMinutes($ev['ends']), ['status' => 'active']);
                        $this->logEvent($label, 'Плановая остановка забоя', $ev['miner'] . ' (' . $this->minerStatusLabel($ev['status']) . ') до ' . $ev['ends']);
                    }
                    break;

                case 'berm':
                    if ($zone = $this->zonesByName[$ev['zone']] ?? null) {
                        // sim-время маркирует created_at запроса обваловки (через
                        // BermRequest::booted() creating-листener), чтобы отчёт
                        // (shiftBounds = сегодня 07:30-19:30) считал его при прогоне
                        // демо вне реального окна смены. Зеркалит AiAlert::setSimTime.
                        \App\Models\BermRequest::setSimTime($label);
                        try {
                            $berm = app(BermService::class)->createRequest($zone->id, (int)$ev['trucks'], $zone->rocks->first()?->id, $this->adminId);
                            app(BermService::class)->assignTrucks($berm);
                        } catch (\Throwable $e) { Log::error('demo berm: ' . $e->getMessage()); }
                        finally { \App\Models\BermRequest::setSimTime(null); }
                        $this->logEvent($label, 'Обваловка', $ev['zone'] . ' (нужно ' . $ev['trucks'] . ' рейсов)');
                    }
                    break;

                case 'ai_hourly':
                    // sim-время маркирует все AiAlert, созданные в этом проходе
                    // (через AiAlert::booted() creating-листener → data.sim_time),
                    // чтобы карточка показывала «конкретное время отклонения» в часах
                    // смены, а не wall-clock сжатого прогона. finally — сброс, чтобы
                    // алерты вне AI-прохода не получили устаревшее sim-время.
                    \App\Models\AiAlert::setSimTime($label);
                    try {
                        app(AnomalyDetectionService::class)->analyzeFleetMaintenance();
                    } catch (\Throwable $e) { Log::error('demo ai_hourly: ' . $e->getMessage()); }
                    finally { \App\Models\AiAlert::setSimTime(null); }
                    $this->logEvent($label, 'AI-анализ парка', !empty($ev['final']) ? 'финальный сводный отчёт' : 'часовой анализ аномалий');
                    break;
            }
        } catch (\Throwable $e) {
            Log::error('demo event failed', ['kind' => $ev['kind'], 'err' => $e->getMessage()]);
        }
    }

    // ===== восстановления =====

    private function scheduleRecovery(string $entityKind, int $entityId, string $kind, int $endsSim, array $payload): void
    {
        $this->recoveries[] = [
            'entity_kind' => $entityKind,
            'entity_id'   => $entityId,
            'kind'        => $kind,
            'ends'        => $endsSim,
            'payload'     => $payload,
        ];
    }

    private function processRecoveries(int $sim, string $label): void
    {
        foreach ($this->recoveries as $i => $r) {
            if ($r['ends'] > $sim) {
                continue;
            }
            unset($this->recoveries[$i]);
            try {
                if ($r['entity_kind'] === 'truck') {
                    $truck = Truck::find($r['entity_id']);
                    if (!$truck) {
                        continue;
                    }
                    if ($r['kind'] === 'breakdown') {
                        app(TruckStatusService::class)->resolveBreakdown($truck, !empty($r['payload']['continue']));
                        unset($this->phaseStart[$truck->id]);
                        $this->logEvent($label, 'Восстановление самосвала', $truck->number);
                    } elseif ($r['kind'] === 'delay') {
                        app(TruckStatusService::class)->resumeFromDelay($truck);
                        unset($this->phaseStart[$truck->id]);
                        $this->logEvent($label, 'Возобновление после задержки', $truck->number);
                    } elseif ($r['kind'] === 'fueling') {
                        $truck->update(['fuel_level' => 95]);
                        app(TruckStatusService::class)->changeStatus($truck, 'free');
                        unset($this->phaseStart[$truck->id]);
                        $this->logEvent($label, 'Заправка завершена', $truck->number . ' (топливо 95%)');
                    }
                } elseif ($r['entity_kind'] === 'miner') {
                    $miner = Miner::find($r['entity_id']);
                    if (!$miner) {
                        continue;
                    }
                    app(MinerStatusService::class)->changeStatus($miner, $r['payload']['status'] ?? 'active', $this->adminId);
                    $this->logEvent($label, 'Запуск забоя', $miner->name_miner);
                }
            } catch (\Throwable $e) {
                Log::error('demo recovery failed', ['kind' => $r['kind'], 'err' => $e->getMessage()]);
            }
        }
    }

    // ===== продвижение самосвалов по циклу =====

    private function advanceTrucks(int $sim): void
    {
        // Фазы, продвигаемые таймером. Длительность считается из расстояния и скорости
        // (phaseDurationMinutes). waiting_loading таймером не продвигается — он
        // освобождается, когда закончивший loading самосвал уступает слот погрузки на забое.
        $timerPhases = ['to_miner', 'loading', 'transporting', 'unloading'];

        $trucks = Truck::whereIn('status', $timerPhases)->get();
        $freedMiners = []; // miner_id, где слот погрузки освободился → продвинуть очередь

        foreach ($trucks as $truck) {
            $st = $this->truckStatusValue($truck);
            if (!in_array($st, $timerPhases, true)) {
                unset($this->phaseStart[$truck->id]);
                continue;
            }
            if (!isset($this->phaseStart[$truck->id])) {
                $this->phaseStart[$truck->id] = $sim;
                if ($st === 'to_miner') {
                    // «Получить маршрут»: фиксируем started_at в СИМ-времени
                    // (createTripAndAssign ставит real now() — переопределяем, чтобы
                    // длительность порожнего хода считалась по сим-минутам, а не ~0 сек).
                    $this->stampTripTimes($truck, 'to_miner', $sim);
                }
                continue;
            }
            $need = $this->phaseDurationMinutes($truck, $st);
            if ($sim - $this->phaseStart[$truck->id] < $need) {
                continue;
            }

            try {
                $svc = app(TruckStatusService::class);
                if ($st === 'to_miner') {
                    // Прибытие к забою: слот погрузки занят — в очередь, иначе на погрузку.
                    $minerId = $this->tripMinerId($truck);
                    if ($minerId && $this->minerLoadingBusy($minerId, $truck->id)) {
                        $svc->changeStatus($truck, 'waiting_loading');
                        // Постановка в очередь на погрузку: фиксируем wait_start —
                        // на ней считается колонка «Ожидание» забоя
                        // (Miner::getAvgWaitTime = wait_start→load_start).
                        // Раньше в демо wait_start не ставился никогда →
                        // колонка всегда «—». Только первая постановка.
                        $queued = $this->activeTripFor($truck);
                        if ($queued && $queued->wait_start === null) {
                            $queued->update(['wait_start' => $this->simTime($sim)]);
                        }
                        $this->waitingSince[$truck->id] = $sim;
                        unset($this->phaseStart[$truck->id]); // waiting — не таймер
                    } else {
                        $svc->changeStatus($truck, 'loading');
                        // «Прибыл на погрузку»: load_start = started_at + порожний ход / 30 км/ч.
                        // onLoading ставит real now() — переопределяем на сим-время.
                        $this->stampTripTimes($truck, 'loading', $sim);
                        $this->phaseStart[$truck->id] = $sim; // loading — старт сразу
                    }
                } elseif ($st === 'loading') {
                    // Погрузка завершена → перевозка. Слот забоя свободен —
                    // продвинем следующего из очереди (ниже, после цикла).
                    // loaded_at = load_start + длительность погрузки (ставит машинист
                    // экскаватора в реале; в симуляции эмулируем тут).
                    $this->stampTripTimes($truck, 'transporting', $sim);
                    // Снапшот качества забоя на момент погрузки (F_c) — тот же шаг,
                    // что панель экскаваторщика (confirmLoading): без него демо-рейсы
                    // завершаются без качества, зоны не накапливают усреднение и K_q
                    // всегда вырождается в базовый WRR. Источник — селективная выемка
                    // (miner_rock_quality по породе рейса), кэш miners.quality_params —
                    // fallback (как в Miner::getQualityParamsForRock).
                    $trip = $this->activeTripFor($truck);
                    $miner = $trip?->miner;
                    $quality = $trip && $trip->rock_id
                        ? $miner?->getQualityParamsForRock((int) $trip->rock_id)
                        : null;
                    $trip?->update(['quality_snapshot' => $quality ?? $miner?->quality_params]);
                    $svc->changeStatus($truck, 'transporting');
                    $minerId = $this->tripMinerId($truck);
                    if ($minerId) {
                        $freedMiners[] = $minerId;
                    }
                    $this->phaseStart[$truck->id] = $sim; // transporting — старт сразу
                } else {
                    // transporting → unloading → completed (onCompleted: топливо, объём, качество, AI)
                    $next = $st === 'transporting' ? 'unloading' : 'completed';
                    if ($next === 'unloading') {
                        // «Прибыл на разгрузку»: unloading_started_at = loaded_at + гружёный ход / 20 км/ч.
                        $this->stampTripTimes($truck, 'unloading', $sim);
                    }
                    $svc->changeStatus($truck, $next);
                    if ($next === 'completed') {
                        // onCompleted поставил completed_at = now() (РЕАЛ). Переопределяем
                        // СИМ-временем — чтобы completed_at был в окне смены 07:30-19:30
                        // (см. case 'completed' в stampTripTimes). Без этого отчёт не считает
                        // рейсы, завершённые при прогоне демо вне реального окна 07:30-19:30.
                        $this->stampTripTimes($truck, 'completed', $sim);
                        unset($this->phaseStart[$truck->id]); // ждёт назначения
                    } else {
                        $this->phaseStart[$truck->id] = $sim; // unloading — старт сразу
                    }
                }
            } catch (\Throwable $e) {
                Log::error('demo advance failed', ['truck' => $truck->id, 'st' => $st, 'err' => $e->getMessage()]);
                unset($this->phaseStart[$truck->id]);
            }
        }

        // Продвигаем очередь у забоев, где освободился слот погрузки.
        foreach (array_unique($freedMiners) as $minerId) {
            $this->promoteNextLoader($minerId, $sim);
        }
    }

    /**
     * Длительность фазы в сим-минутах — из расстояния и скорости.
     * to_miner  = empty_run_km / SPEED_EMPTY  * 60
     * loading   = miner.target_load_time (сек → мин)
     * transporting = distance_km / SPEED_LOADED * 60
     * unloading = UNLOADING_MINUTES (фикс)
     * Фолбэк на PHASE_MINUTES, если данных нет. Минимум 1 тик (TICK_MINUTES).
     */
    private function phaseDurationMinutes(Truck $truck, string $st): float
    {
        $trip = $this->activeTripFor($truck);

        switch ($st) {
            case 'to_miner':
                $empty = (float) ($trip?->empty_run_km ?? 0);
                if ($empty <= 0) {
                    $empty = (float) ($trip?->miningOrder?->distance_km ?? DemoScenario::PHASE_MINUTES['to_miner']);
                }
                return max(DemoScenario::TICK_MINUTES, ($empty / DemoScenario::SPEED_EMPTY_KMH) * 60);

            case 'loading':
                $miner = $trip?->miner;
                $loadMin = ($miner && $miner->target_load_time)
                    ? $miner->target_load_time / 60
                    : DemoScenario::PHASE_MINUTES['loading'];
                return max(DemoScenario::TICK_MINUTES, (float) $loadMin);

            case 'transporting':
                $loaded = (float) ($trip?->distance_km ?? 0);
                if ($loaded <= 0) {
                    $loaded = (float) ($trip?->miningOrder?->distance_km ?? DemoScenario::PHASE_MINUTES['transporting']);
                }
                return max(DemoScenario::TICK_MINUTES, ($loaded / DemoScenario::SPEED_LOADED_KMH) * 60);

            case 'unloading':
                return DemoScenario::UNLOADING_MINUTES;
        }

        return DemoScenario::PHASE_MINUTES[$st] ?? 10;
    }

    /** Активный (незавершённый) trip самосвала. */
    private function activeTripFor(Truck $truck): ?TruckTrip
    {
        return TruckTrip::where('truck_id', $truck->id)
            ->whereNull('completed_at')
            ->latest('id')
            ->first();
    }

    /** miner_id активного trip'а самосвала. */
    private function tripMinerId(Truck $truck): ?int
    {
        return $this->activeTripFor($truck)?->miner_id;
    }

    /** Грузится ли уже кто-то на забое (кроме данного самосвала). */
    private function minerLoadingBusy(int $minerId, int $exceptTruckId): bool
    {
        $truckIds = TruckTrip::where('miner_id', $minerId)
            ->whereNull('completed_at')
            ->pluck('truck_id')
            ->unique()
            ->all();
        if (!$truckIds) {
            return false;
        }
        return Truck::whereIn('id', $truckIds)
            ->where('status', 'loading')
            ->where('id', '!=', $exceptTruckId)
            ->exists();
    }

    /** Продвинуть следующего в очереди waiting_loading самосвала на забое в loading (FIFO). */
    private function promoteNextLoader(int $minerId, int $sim): void
    {
        $truckIds = TruckTrip::where('miner_id', $minerId)
            ->whereNull('completed_at')
            ->pluck('truck_id')
            ->unique();
        if ($truckIds->isEmpty()) {
            return;
        }
        $waiters = Truck::whereIn('id', $truckIds)->where('status', 'waiting_loading')->get();
        if ($waiters->isEmpty()) {
            return;
        }
        // FIFO — самый ранний по времени входа в очередь.
        $waiter = $waiters->sortBy(fn ($t) => $this->waitingSince[$t->id] ?? PHP_INT_MAX)->first();

        try {
            app(TruckStatusService::class)->changeStatus($waiter, 'loading');
            $this->phaseStart[$waiter->id] = $sim;
            // Фиксируем потерю времени на ожидание погрузки (вход в очередь → продвижение).
            $entrySim = $this->waitingSince[$waiter->id] ?? null;
            if ($entrySim !== null) {
                $this->recordTimeLoss(
                    $this->minutesToHhmm($entrySim),
                    'waiting_loading',
                    $waiter->number,
                    Miner::find($minerId)?->name_miner ?? "Забой #{$minerId}",
                    max(0, $sim - $entrySim)
                );
            }
            unset($this->waitingSince[$waiter->id]);
        } catch (\Throwable $e) {
            Log::error('demo promote loader failed', ['miner' => $minerId, 'truck' => $waiter->id, 'err' => $e->getMessage()]);
        }
    }

    // ===== отложенные заправка/задержка (между рейсами) =====

    private function processPendingFueling(int $sim, string $label): void
    {
        if (!$this->pendingFueling) {
            return;
        }
        foreach (array_keys($this->pendingFueling) as $truckId) {
            $truck = Truck::find($truckId);
            if (!$truck) {
                unset($this->pendingFueling[$truckId]);
                continue;
            }
            $st = $this->truckStatusValue($truck);
            if (!in_array($st, ['free', 'completed'], true)) {
                continue; // ждём, пока самосвал освободится между рейсами
            }
            try {
                if ($st === 'completed') {
                    app(TruckStatusService::class)->changeStatus($truck, 'free'); // completed→free разрешён
                }
                app(TruckStatusService::class)->changeStatus($truck, 'fueling');   // free→fueling разрешён
                $this->scheduleRecovery('truck', $truck->id, 'fueling', $sim + 20, []);
                $this->logEvent($label, 'Заправка начата', $truck->number);
            } catch (\Throwable $e) {
                Log::error('demo fueling start failed', ['truck' => $truck->id, 'err' => $e->getMessage()]);
            }
            unset($this->pendingFueling[$truckId]);
        }
    }

    private function processPendingDelay(int $sim, string $label): void
    {
        if (!$this->pendingDelay) {
            return;
        }
        foreach ($this->pendingDelay as $truckId => $d) {
            $truck = Truck::find($truckId);
            if (!$truck) {
                unset($this->pendingDelay[$truckId]);
                continue;
            }
            $st = $this->truckStatusValue($truck);
            if (!in_array($st, ['to_miner', 'transporting'], true)) {
                continue;
            }
            try {
                app(TruckStatusService::class)->changeStatus($truck, 'delayed', [
                    'reason' => $d[0],
                    'estimated_delay_minutes' => $d[1],
                ]);
                $this->scheduleRecovery('truck', $truck->id, 'delay', $sim + $d[1], []);
                $reasonLabel = $this->pauseReasonLabel($d[0]);
                $this->logEvent($label, 'Задержка самосвала', $truck->number . ' (' . $reasonLabel . ', ' . $d[1] . ' мин)');
                // Фиксируем потерю времени на задержку (отложенный путь; старт = $label, длительность = $d[1]).
                $this->recordTimeLoss($label, 'delayed', $truck->number, $reasonLabel, (int) $d[1]);
            } catch (\Throwable $e) {
                Log::error('demo delay start failed', ['truck' => $truck->id, 'err' => $e->getMessage()]);
            }
            unset($this->pendingDelay[$truckId]);
        }
    }

    private function assignFreeTrucks(int $sim): void
    {
        // Запоминаем free/completed ДО назначения — чтобы gap-проверка применялась
        // только к самосвалам, получившим маршрут в ЭТОМ тике (не к тем, что в to_miner
        // с прошлых тиков — иначе их откатит повторно).
        $freeIdsBefore = Truck::whereIn('status', ['free', 'completed'])->pluck('id')->all();

        try {
            app(RouteAssignmentService::class)->assignRoutesToAllFree();
        } catch (\Throwable $e) {
            Log::error('demo assignFreeTrucks: ' . $e->getMessage());
        }

        // Inter-assignment gap per miner: assignRoutesToAllFree раздаёт ВСЕ free-самосвалы
        // одним вызовом → на N забоев >N самосвалов = 2-3 на забой → очередь → таймер
        // растёт >3ч. Откатываем (hard-delete trip + free) тех, чей забой получил
        // маршрут < loading_time×1.5 сим-мин назад. Route scoring (last_assigned_at
        // ~now → big recentPenalty) уведёт откатанный самосвал на другой забой след. тиком.
        $this->enforceAssignmentGap($sim, $freeIdsBefore);
    }

    /** Gap между назначениями на один забой = loading_time × BUFFER_COEFFICIENT (1.5). */
    private function enforceAssignmentGap(int $sim, array $justDispatchedIds): void
    {
        if (!$justDispatchedIds) {
            return;
        }
        $justDispatched = Truck::whereIn('id', $justDispatchedIds)
            ->where('status', 'to_miner') // только успешно назначенные в этом тике
            ->get(['id']);
        foreach ($justDispatched as $truck) {
            $trip = $this->activeTripFor($truck);
            if (!$trip || !$trip->miner_id) {
                continue;
            }
            $minerId = $trip->miner_id;
            $lastSim = $this->lastAssignedSimAt[$minerId] ?? null;
            if ($lastSim === null) {
                $this->lastAssignedSimAt[$minerId] = $sim;
                continue;
            }
            $gap = $this->minerLoadingTimeMin($minerId) * RouteAssignmentService::BUFFER_COEFFICIENT;
            if ($sim - $lastSim < $gap) {
                try {
                    $trip->delete();
                    $truck->update(['status' => TruckStatus::Free]);
                } catch (\Throwable $e) {
                    Log::error('demo enforceAssignmentGap revert', ['truck' => $truck->id, 'err' => $e->getMessage()]);
                }
            } else {
                $this->lastAssignedSimAt[$minerId] = $sim;
            }
        }
    }

    /** Время погрузки забоя в сим-минутах (target_load_time сек → мин, дефолт 5). */
    private function minerLoadingTimeMin(int $minerId): float
    {
        $miner = Miner::find($minerId);
        if ($miner && $miner->target_load_time && $miner->target_load_time > 0) {
            return (float) $miner->target_load_time / 60;
        }
        return (float) RouteAssignmentService::DEFAULT_LOADING_TIME_MINUTES;
    }

    /**
     * Финал смены: незавершённые рейсы (застрявшие mid-фазе) — hard-delete (не
     * complete с load_volume=0 — иначе 0-объём рейсы засоряют аналитику и отчёт).
     * Все самосвалы → free. Удалить файл run-started-at → JS simNow fallback на
     * realNow → нет открытых sim-рейсов → таймер «—» (не growing >3ч после прогона).
     */
    private function finalizeShift(): void
    {
        TruckTrip::whereNull('completed_at')->delete();
        Truck::query()->update(['status' => TruckStatus::Free->value]);
        @unlink(storage_path('app/demo-run-started-at'));
    }

    // ===== сим-время / защита / диагностика =====

    /** Сим-время (сегодня SHIFT_START + смещение) для таймстампов рейса. */
    private function simTime(int $sim): Carbon
    {
        [$h, $m] = explode(':', DemoScenario::SHIFT_START);
        $start = (int)$h * 60 + (int)$m;

        return Carbon::today()->setTime((int)$h, (int)$m, 0)->addMinutes($sim - $start);
    }

    /**
     * Фиксировать таймстампы рейса в СИМ-времени по целевым скоростям.
     *
     * Логика MVP (такты цикла кликает водитель, в будущем — GPS):
     *   получить маршрут (started_at) → прибыл на погрузку (load_start) →
     *   погрузка завершена (loaded_at, машинист экскаватора) →
     *   прибыл на разгрузку (unloading_started_at).
     *
     * Скорость = расстояние / время между кликами. Симулятор эмулирует время
     * исходя из целевых 30 км/ч (порожний, to_miner) и 20 км/ч (гружёный,
     * transporting), поэтому:
     *   - load_start   = started_at + emptyDist/30 часов   → скорость порожняя = 30
     *   - loaded_at    = load_start + длительность погрузки
     *   - unloading_started_at = loaded_at + distance/20 часов → скорость гружёная = 20
     *
     * KPI «ср. скорость» считает по load_start − started_at (фаза to_miner, ~30),
     * прочие блоки (DriverPanel/WithDashboard/ShiftStatistics) — по getTransportingHours
     * (фаза transporting, ~20). Оба дают корректные значения, т.к. таймстампы
     * вычисляются от started_at, а не от real now() (~0 сек → бесконечная скорость).
     */
    private function stampTripTimes(Truck $truck, string $phase, int $sim): void
    {
        $trip = $this->activeTripFor($truck);
        if (!$trip) {
            return;
        }

        $distance  = (float) ($trip->distance_km ?? $trip->miningOrder?->distance_km ?? 0);
        $emptyDist = (float) ($trip->empty_run_km ?? $distance); // та же дорога miner↔dump

        switch ($phase) {
            case 'to_miner': // «получить маршрут»
                $trip->update(['started_at' => $this->simTime($sim)]);
                break;

            case 'loading': // «прибыл на погрузку» — конец порожнего хода (30 км/ч)
                $start = $trip->started_at ?: $this->simTime($sim);
                $travelMin = $emptyDist > 0 ? ($emptyDist / 30) * 60 : 5;
                $trip->update(['load_start' => $start->copy()->addMinutes((int) round($travelMin))]);
                break;

            case 'transporting': // «погрузка завершена» (машинист экскаватора)
                $loadStart = $trip->load_start ?: ($trip->started_at ?: $this->simTime($sim));
                $loadDur = max(5, (float) ($trip->miningOrder?->target_load_time ?? 120) / 60);
                $trip->update(['loaded_at' => $loadStart->copy()->addMinutes((int) round($loadDur))]);
                break;

            case 'unloading': // «прибыл на разгрузку» — конец гружёного хода (20 км/ч)
                $loadedAt = $trip->loaded_at ?: ($trip->load_start ?: $this->simTime($sim));
                $travelMin = $distance > 0 ? ($distance / 20) * 60 : 5;
                $trip->update(['unloading_started_at' => $loadedAt->copy()->addMinutes((int) round($travelMin))]);
                break;

            case 'completed': // «разгрузка завершена» — completed_at в СИМ-времени
                // onCompleted (TruckStatusService) ставит completed_at = now() (РЕАЛ-время).
                // Переопределяем СИМ-временем, чтобы completed_at лежал в окне смены
                // 07:30-19:30 — иначе отчёт (shiftBounds = сегодня 07:30-19:30) не считает
                // рейсы, завершённые при прогоне демо вне этого РЕАЛЬНОГО окна (ночью/вечером),
                // и часовой график падает не в те часы. Аналогично started_at/loaded_at выше.
                $trip->update(['completed_at' => $this->simTime($sim)]);
                break;
        }
    }

    /**
     * Самосвал в free/completed не должен иметь активный (незавершённый) trip —
     * иначе assignForTruck бросит «уже есть активный trip» и самосвал застрянет
     * в free/completed навсегда (assignRoutesToAllFree берёт только free+completed,
     * а assignForTruck отказывает при наличии активного trip). Завершаем такие
     * stale-рейсы (load_volume=0) — эмуляция решения диспетчера.
     * НЕ функциональная правка, только демо-чистка. Логируем, чтобы видеть частоту.
     */
    private function cleanupStaleTrips(int $sim): void
    {
        $stuckIds = Truck::whereIn('status', ['free', 'completed'])->pluck('id');
        if ($stuckIds->isEmpty()) {
            return;
        }
        $count = TruckTrip::whereIn('truck_id', $stuckIds)
            ->whereNull('completed_at')
            ->update(['completed_at' => $this->simTime($sim), 'load_volume' => 0]);
        if ($count > 0) {
            Log::warning('demo cleanupStaleTrips: завершены stale-рейсы у free/completed', ['count' => $count]);
        }
    }

    /** Сводка по статусам парка — для диагностики стоянок (каждые 12 тиков). */
    private function dumpStatusCounts(Command $cmd, string $label): void
    {
        $counts = Truck::all()
            ->groupBy(fn ($t) => $this->truckStatusValue($t))
            ->map->count()
            ->sortDesc();
        $parts = [];
        foreach ($counts as $status => $n) {
            $parts[] = "{$status}={$n}";
        }
        $cmd->line("    статусы: " . implode(', ', $parts));

        // Если есть свободные/завершённые самосвалы — покажем, ПОЧЕМУ им не
        // назначается маршрут (diagnoseForTruck). Это выявляет фильтр-блокировку
        // (NO_AVAILABLE_ZONES / MINER_NOT_WORKING / NO_CURRENT_ROCK / …) или
        // косвенно указывает на \Error в assignForTruck (тогда причина будет
        // «маршруты есть», но назначение всё равно падает — см. лог ошибки).
        $freeTruck = Truck::whereIn('status', ['free', 'completed'])->orderBy('id')->first();
        if ($freeTruck) {
            try {
                $d = app(RouteAssignmentService::class)->diagnoseForTruck($freeTruck);
                $cmd->line("    free #{$freeTruck->number}: " . ($d['can_assign'] ? 'маршруты ЕСТЬ → см. лог «Ошибка назначения»' : ($d['primary_reason'] ?? '?')));
            } catch (\Throwable $e) {
                $cmd->line("    free #{$freeTruck->number}: diagnose throw — {$e->getMessage()}");
            }
        }
    }

    /** Финальный дамп по каждому самосвалу — где остановился. */
    private function dumpFinalStatus(Command $cmd): void
    {
        $cmd->info('=== Финальное состояние парка ===');
        $trucks = Truck::with(['trips' => fn ($q) => $q->whereNull('completed_at')->latest('id')])
            ->orderBy('number')->get();
        foreach ($trucks as $truck) {
            $st = $this->truckStatusValue($truck);
            $trip = $truck->trips->first();
            $miner = $trip?->miner?->name_miner ?? '—';
            $cmd->line(sprintf('  %s: %s | active trip #%s → %s',
                $truck->number, $st, $trip?->id ?? '—', $miner));
        }
    }

    // ===== отчёт =====

    private function countCompletedTrips(): int
    {
        return TruckTrip::whereBetween('completed_at', $this->shiftBounds())
            ->whereNotNull('completed_at')
            ->count();
    }

    private function shiftBounds(): array
    {
        $day = Carbon::today();
        return [
            $day->copy()->setTimeFromTimeString(DemoScenario::SHIFT_START),
            $day->copy()->setTimeFromTimeString(DemoScenario::SHIFT_END),
        ];
    }

    private function buildReport(): ShiftReport
    {
        [$start, $end] = $this->shiftBounds();
        $trips = TruckTrip::whereNotNull('completed_at')
            ->whereBetween('completed_at', [$start, $end])
            ->with(['rock', 'dump', 'miner', 'truck'])
            ->get();

        $byRock = $trips->groupBy(fn ($t) => $t->rock_id)->map(fn ($g) => [
            'name'   => $g->first()->rock?->name_rock,
            'trips'  => $g->count(),
            'volume' => (float) $g->sum(fn ($t) => $t->volumeM3()),
        ])->all();
        $byDump = $trips->groupBy(fn ($t) => $t->dump_id)->map(fn ($g) => [
            'name'   => $g->first()->dump?->name_dump,
            'trips'  => $g->count(),
            'volume' => (float) $g->sum(fn ($t) => $t->volumeM3()),
        ])->all();
        $byMiner = $trips->groupBy(fn ($t) => $t->miner_id)->map(fn ($g) => [
            'name'  => $g->first()->miner?->name_miner,
            'cycles'=> $g->count(),
            'volume'=> (float) $g->sum(fn ($t) => $t->volumeM3()),
        ])->all();
        $byTruck = $trips->groupBy(fn ($t) => $t->truck_id)->map(fn ($g) => [
            'name'   => $g->first()->truck?->number,
            'trips'  => $g->count(),
            'volume' => (float) $g->sum(fn ($t) => $t->volumeM3()),
        ])->all();

        $timeLosses  = $this->timeLosses;
        $tlByType    = collect($timeLosses)->groupBy(fn ($l) => $l['type']);
        $tlTotalMin  = (int) collect($timeLosses)->sum('duration_min');

        $totals = [
            'trips'              => $trips->count(),
            'volume'             => (float) $trips->sum(fn ($t) => $t->volumeM3()),
            'ai_alerts'          => DB::table('ai_alerts')->whereBetween('created_at', [$start, $end])->count(),
            'berm_requests'      => DB::table('berm_requests')->whereBetween('created_at', [$start, $end])->count(),
            'breakdowns_truck'   => $this->countEvents('Поломка самосвала'),
            'breakdowns_miner'   => $this->countEvents('Поломка забоя'),
            'delays'             => $this->countEvents('Задержка самосвала'),
            'waiting_loading'    => $tlByType->get('waiting_loading')?->count() ?? 0,
            'waiting_unloading'  => $tlByType->get('waiting_unloading')?->count() ?? 0,
            'time_loss_total_min'=> $tlTotalMin,
            'time_losses'        => $timeLosses,
            'fuelings'           => $this->countEvents('Заправка начата'),
            'planned_stops_miner'=> $this->countEvents('Плановая остановка забоя'),
        ];

        return ShiftReport::create([
            'shift_date' => $start->toDateString(),
            'started_at' => $start,
            'ended_at'   => $end,
            'status'     => 'completed',
            'totals'     => $totals,
            'by_rock'    => $byRock,
            'by_dump'    => $byDump,
            'by_miner'   => $byMiner,
            'by_truck'   => $byTruck,
            'events_log' => $this->eventsLog,
        ]);
    }

    private function countEvents(string $type): int
    {
        return collect($this->eventsLog)->where('type', $type)->count();
    }

    /**
     * Зафиксировать потерю времени (ожидание погрузки/разгрузки, задержка) —
     * для таблицы «Потери времени» в отчёте, в противовес объёмным показателям.
     * type ∈ {waiting_loading, waiting_unloading, delayed}.
     */
    private function recordTimeLoss(string $time, string $type, string $truck, string $location, int $durationMin): void
    {
        if ($durationMin <= 0) {
            return;
        }
        $this->timeLosses[] = [
            'time'         => $time,           // HH:MM — когда началась потеря
            'type'         => $type,
            'truck'        => $truck,
            'location'     => $location,       // забой / зона / причина задержки
            'duration_min' => $durationMin,
        ];
    }

    /**
     * Закрыть «хвосты» на конец смены: самосвалы, всё ещё ждущие в очереди к
     * забою (status=waiting_loading), — фиксируем потерю до момента закрытия.
     */
    private function flushWaitingLosses(int $endSim): void
    {
        foreach ($this->waitingSince as $truckId => $entrySim) {
            $truck = Truck::find($truckId);
            if (!$truck) {
                continue;
            }
            $minerName = '—';
            $minerId = $this->tripMinerId($truck);
            if ($minerId) {
                $minerName = Miner::find($minerId)?->name_miner ?? "Забой #{$minerId}";
            }
            $this->recordTimeLoss(
                $this->minutesToHhmm($entrySim),
                'waiting_loading',
                $truck->number,
                $minerName,
                max(0, $endSim - $entrySim)
            );
        }
        $this->waitingSince = [];
    }

    /**
     * Человекочитаемая метка статуса забоя (maintenance→«Обслуживание»,
     * face_dismantling→«Разбор забоя» и т.д.) — чтобы в Журнале событий и таблице
     * потерь не светились сырые code-ключи. Источник: MinerStatus::defaultRows().
     */
    private function minerStatusLabel(string $code): string
    {
        return $this->minerStatusLabels[$code] ?? $code;
    }

    /**
     * Человекочитаемая метка причины задержки самосвала: road_works→«Дорожные
     * работы», traffic→«Пробка», weather→«Погода» (через TripPauseType). Если
     * причина не является типом паузы — вернуть как есть (свободный текст).
     */
    private function pauseReasonLabel(string $reason): string
    {
        $t = \App\Enums\Trip\TripPauseType::tryFrom($reason);
        return $t ? $t->label() : $reason;
    }

    private function logEvent(string $time, string $type, string $detail): void
    {
        $this->eventsLog[] = ['time' => $time, 'type' => $type, 'detail' => $detail];
    }

    private function truckStatusValue(Truck $truck): string
    {
        $st = $truck->status;
        return $st instanceof \App\Enums\Truck\TruckStatus ? $st->value : (string)$st;
    }
}