<?php

namespace App\Livewire\Traits\Master;

use App\Models\Miner;
use App\Models\Zone;
use App\Domain\QualityMetrics;

/**
 * Per-rock-aware формы ввода значений качества (для MasterPanel):
 *
 *  - Забой: modal «Параметры качества забоя» — селектор породы (ТОЛЬКО породы
 *    с показателями) + поля F_c для метрик этой породы. СЕЛЕКТИВНАЯ ВЫЕМКА:
 *    один забой добывает несколько пород, F_c хранится per-rock в
 *    miner_rock_quality (Miner::getQualityParamsForRock). miners.quality_params
 *    — денормализованный кэш текущей породы. current_rock_id выбирает
 *    экскаваторщик; модалка его не меняет (кроме первого ввода новому забою).
 *
 *  - Зона: modal «Целевое качество зоны» — только ЦЕЛЬ по каждой метрике
 *    (maximize → target, minimize → max). Коридор (tolerance) под капотом —
 *    из метрики (default_tolerance), задаётся администратором.
 *    Сохраняет zone.target_quality = {"fe": {"target":34.5}, "s": {"max":0.5}}.
 *
 * Метрики берутся из фасада App\Domain\QualityMetrics::metricsForRock($rockId)
 * (per-rock, кеш на запрос). Если у породы нет показателей (вскрыша, или
 * quality_controlled=false) — поля не выводятся, K_q остаётся = 1.
 *
 * Накопленное zone.current_accumulated НЕ вводится руками — оно считается
 * автоматически при разгрузках (TruckStatusService::updateAccumulated).
 */
trait WithQuality
{
    // === Miner quality modal ===
    public bool $showMinerQualityModal = false;
    public ?int $qualityMinerId = null;
    public string $qualityMinerName = '';
    public ?int $qualityMinerRockId = null;
    /** @var array<string, string> key => значение (строка из input) */
    public array $qualityParams = [];

    // === Zone quality modal ===
    public bool $showZoneQualityModal = false;
    public ?int $qualityZoneId = null;
    public string $qualityZoneName = '';
    public ?int $qualityZoneRockId = null;
    public string $qualityZoneRockName = '';
    /** @var array<string, array{target?:string,max?:string}> key => {target (maximize) | max (minimize)} */
    public array $zoneQualityFields = [];

    // ============================================================
    //  ЗАБОЙ: miner.quality_params
    // ============================================================

    public function openMinerQualityModal(int $minerId): void
    {
        $miner = Miner::find($minerId);
        if (!$miner) {
            $this->dispatch('notify', ['type' => 'error', 'message' => 'Забой не найден']);
            return;
        }

        $this->qualityMinerId = $minerId;
        $this->qualityMinerName = $miner->name_miner;
        $this->qualityMinerRockId = $miner->current_rock_id;
        $this->seedQualityParams();
        $this->showMinerQualityModal = true;
    }

    public function closeMinerQualityModal(): void
    {
        $this->showMinerQualityModal = false;
        $this->qualityMinerId = null;
        $this->qualityMinerName = '';
        $this->qualityMinerRockId = null;
        $this->qualityParams = [];
    }

    /**
     * Livewire hook: при смене породы в селекторе — пересоздаём поля значений
     * под новый набор метрик (подставляем default_target как подсказку).
     */
    public function updatedQualityMinerRockId($value): void
    {
        $this->seedQualityParams();
    }

    /**
     * Заполнить qualityParams полями для текущей qualityMinerRockId:
     * ключ = key метрики, значение = существующее или default_target.
     */
    private function seedQualityParams(): void
    {
        $this->qualityParams = [];
        if (!$this->qualityMinerRockId) {
            return;
        }

        $existing = [];
        if ($this->qualityMinerId) {
            $miner = Miner::find($this->qualityMinerId);
            $existing = $miner ? ($miner->getQualityParamsForRock((int) $this->qualityMinerRockId) ?? []) : [];
            if (!is_array($existing)) {
                $existing = [];
            }
        }

        foreach (QualityMetrics::metricsForRock((int) $this->qualityMinerRockId) as $key => $m) {
            if (array_key_exists($key, $existing) && $existing[$key] !== null) {
                $this->qualityParams[$key] = (string) $existing[$key];
            } elseif ($m->default_target !== null) {
                $this->qualityParams[$key] = (string) (float) $m->default_target;
            } else {
                $this->qualityParams[$key] = '';
            }
        }
    }

    public function saveMinerQuality(): void
    {
        if (!$this->qualityMinerId) {
            $this->dispatch('notify', ['type' => 'error', 'message' => 'Забой не выбран']);
            return;
        }
        $miner = Miner::find($this->qualityMinerId);
        if (!$miner) {
            $this->dispatch('notify', ['type' => 'error', 'message' => 'Забой не найден']);
            return;
        }
        if (!$this->qualityMinerRockId) {
            $this->dispatch('notify', ['type' => 'error', 'message' => 'Выберите породу забоя']);
            return;
        }

        // Оставляем только ключи метрик этой породы с числовыми значениями.
        $params = [];
        foreach (QualityMetrics::metricsForRock((int) $this->qualityMinerRockId) as $key => $m) {
            $val = $this->qualityParams[$key] ?? '';
            if ($val !== '' && is_numeric($val)) {
                $params[$key] = (float) $val;
            }
        }

        // 1. Per-rock хранилище (селективная выемка) — источник истины для F_c.
        //    Одновременно включаем породу в набор забоя (miner_rock), чтобы
        //    экскаваторщик мог переключить на неё current_rock в своей панели.
        $miner->rocks()->syncWithoutDetaching([(int) $this->qualityMinerRockId]);
        $miner->rockQuality()->updateOrCreate(
            ['rock_id' => (int) $this->qualityMinerRockId],
            ['quality_params' => $params ?: null]
        );

        // 2. miners.quality_params — денормализованный кэш ТОЛЬКО для текущей
        //    породы (current_rock_id). current_rock_id не меняем, если уже задан
        //    (его выбирает экскаваторщик); задаём лишь при первом вводе, чтобы
        //    новый забой сразу мог работать.
        $update = ['last_updated_by' => auth()->id()];
        if ($miner->current_rock_id === null) {
            $update['current_rock_id'] = (int) $this->qualityMinerRockId;
            $update['quality_params']  = $params ?: null;
        } elseif ((int) $miner->current_rock_id === (int) $this->qualityMinerRockId) {
            $update['quality_params'] = $params ?: null;
        }
        $miner->update($update);

        $rockName = \App\Models\Rock::find((int) $this->qualityMinerRockId)?->name_rock ?? '';

        // Хронометраж: мастер задал параметры качества забоя (F_c per-rock).
        \App\Services\EventLogger::log(
            entityType: 'miner',
            entityId: $miner->id,
            action: 'quality_updated',
            newValue: $rockName . (empty($params) ? ' (K_q = 1)' : ': ' . count($params) . ' показ.'),
            context: ['rock_id' => (int) $this->qualityMinerRockId, 'params' => $params],
            entityLabel: 'Забой ' . $miner->name_miner,
        );

        $this->invalidateLivewireCache(['miners']);
        $this->dispatch('notify', [
            'type'    => 'success',
            'message' => "Параметры качества забоя «{$miner->name_miner}»"
                . ($rockName !== '' ? " для породы «{$rockName}»" : '')
                . " сохранены" . (empty($params) ? ' (без показателей — K_q = 1)' : ''),
        ]);
        $this->closeMinerQualityModal();
    }

    // ============================================================
    //  ЗОНА: zone.target_quality
    // ============================================================

    public function openZoneQualityModal(int $zoneId): void
    {
        $zone = Zone::with('rocks')->find($zoneId);
        if (!$zone) {
            $this->dispatch('notify', ['type' => 'error', 'message' => 'Зона не найдена']);
            return;
        }

        $this->qualityZoneId = $zoneId;
        $this->qualityZoneName = $zone->name_zone;

        // Подтягиваем ТЕКУЩУЮ породу зоны (одна порода на зону) и её значения —
        // но только если у этой породы есть показатели качества. Иначе мастер
        // выбирает породу из списка (там только quality-породы).
        $currentRock = $zone->rocks->first();
        if ($currentRock && QualityMetrics::metricsForRock($currentRock->id)->isNotEmpty()) {
            $this->qualityZoneRockId = $currentRock->id;
            $this->qualityZoneRockName = $currentRock->name_rock;
        } else {
            $this->qualityZoneRockId = null;
            $this->qualityZoneRockName = '';
        }

        $this->seedZoneQualityFields();
        $this->showZoneQualityModal = true;
    }

    public function closeZoneQualityModal(): void
    {
        $this->showZoneQualityModal = false;
        $this->qualityZoneId = null;
        $this->qualityZoneName = '';
        $this->qualityZoneRockId = null;
        $this->qualityZoneRockName = '';
        $this->zoneQualityFields = [];
    }

    /**
     * Livewire hook: при смене породы в селекторе модалки — пересоздаём поля
     * целевых значений под новый набор метрик выбранной породы.
     */
    public function updatedQualityZoneRockId($value): void
    {
        $this->seedZoneQualityFields();
    }

    /**
     * Заполнить zoneQualityFields для метрик текущей qualityZoneRockId:
     * Мастер задаёт ТОЛЬКО цель (maximize → target, minimize → max).
     * Коридор (tolerance) — под капотом, из метрики (default_tolerance),
     * задаётся администратором в справочнике показателей.
     */
    private function seedZoneQualityFields(): void
    {
        $this->zoneQualityFields = [];
        if (!$this->qualityZoneRockId) {
            return;
        }

        $zone = $this->qualityZoneId ? Zone::find($this->qualityZoneId) : null;
        $existing = $zone && is_array($zone->target_quality) ? $zone->target_quality : [];

        foreach (QualityMetrics::metricsForRock((int) $this->qualityZoneRockId) as $key => $m) {
            $spec = $existing[$key] ?? [];
            $default = $m->default_target !== null ? (string) (float) $m->default_target : '';

            if ($m->direction === 'maximize') {
                $this->zoneQualityFields[$key] = [
                    'target' => isset($spec['target']) ? (string) $spec['target'] : $default,
                ];
            } else { // minimize — верхний предел примеси
                $this->zoneQualityFields[$key] = [
                    'max' => isset($spec['max']) ? (string) $spec['max'] : $default,
                ];
            }
        }
    }

    public function saveZoneQuality(): void
    {
        if (!$this->qualityZoneId) {
            $this->dispatch('notify', ['type' => 'error', 'message' => 'Зона не выбрана']);
            return;
        }
        $zone = Zone::with('rocks')->find($this->qualityZoneId);
        if (!$zone) {
            $this->dispatch('notify', ['type' => 'error', 'message' => 'Зона не найдена']);
            return;
        }
        if (!$this->qualityZoneRockId) {
            $this->dispatch('notify', ['type' => 'error', 'message' => 'Выберите породу зоны — зона не может быть без породы']);
            return;
        }

        // 1. Синхронизируем породу зоны (одна порода на зону), если изменилась.
        $currentRockId = $zone->rocks->first()?->id;
        if ((int) $currentRockId !== (int) $this->qualityZoneRockId) {
            $zone->rocks()->sync([(int) $this->qualityZoneRockId]);
            app(\App\Services\MiningOrderSyncService::class)->syncActiveStatusForZone($zone->id);
            event(new \App\Events\RoutesUpdated());
        }

        // 2. target_quality — только цель (maximize → target, minimize → max).
        //    Коридор не хранится: QualityCalculator берёт его из метрики (default_tolerance).
        $target = [];
        foreach (QualityMetrics::metricsForRock((int) $this->qualityZoneRockId) as $key => $m) {
            $f = $this->zoneQualityFields[$key] ?? [];
            $num = fn ($v) => ($v !== '' && $v !== null && is_numeric($v)) ? (float) $v : null;

            if ($m->direction === 'maximize') {
                $tgt = $num($f['target'] ?? '');
                if ($tgt !== null) {
                    $target[$key] = ['target' => $tgt];
                }
            } else { // minimize
                $max = $num($f['max'] ?? '');
                if ($max !== null) {
                    $target[$key] = ['max' => $max];
                }
            }
        }

        $zone->update([
            'target_quality'   => $target ?: null,
            'last_updated_by'  => auth()->id(),
        ]);

        // Хронометраж: мастер задал целевое качество зоны (K_q коридор).
        \App\Services\EventLogger::log(
            entityType: 'zone',
            entityId: $zone->id,
            action: 'quality_updated',
            newValue: $this->qualityZoneRockName . (empty($target) ? ' (K_q = 1)' : ': ' . count($target) . ' показ.'),
            context: ['target' => $target, 'dump_id' => $zone->dump_id],
            entityLabel: 'Зона ' . $zone->name_zone,
        );

        // Кеш dumps — серверный (Cache::remember) + Livewire getter.
        $this->invalidateCache(['dumps']);
        $this->invalidateLivewireCache(['dumps']);
        $this->dispatch('notify', [
            'type'    => 'success',
            'message' => "Целевое качество зоны «{$zone->name_zone}» сохранено"
                . (empty($target) ? ' (без показателей — K_q = 1)' : ''),
        ]);
        $this->closeZoneQualityModal();
    }
}