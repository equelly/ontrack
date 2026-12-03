<?php

namespace App\Livewire\Traits\Master;

use App\Models\Dump;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Cache;

trait WithDumps
{
    public $newDumpName;
    public $addZoneDumpId = null;
    public $newZoneName = 'Зона 1';
    public $newZoneRockId;
    public $newZoneCapacity = 10000;
    public $newZoneVolume = 0;
    public ?int $bermZoneId = null;
    public ?string $bermZoneName = null;
    public int $bermTrucksNeeded = 1;
    public ?int $bermRockId = null;
    public bool $showBermModal = false;

    public function getDumpsProperty()
    {
        return Cache::remember('master_panel.dumps', 300, function () {
            // Порядок зон фиксируем по id (порядок создания). БЕЗ orderBy Postgres
            // возвращает строки в физическом порядке кучи, а UPDATE зоны
            // (increment объёма после рейса, правки полей) перемещает строку —
            // из-за этого зоны «перескакивали» после каждого обновления данных.
            // Отвалы — по имени, как и было.
            return Dump::with(['zones' => fn ($q) => $q->orderBy('id'), 'zones.rocks'])
                ->orderBy('name_dump')
                ->get();
        });
    }

    public function getActiveBermRequestsProperty()
    {
        return \App\Models\BermRequest::active()
            ->with(['zone', 'dump', 'rock'])
            ->orderBy('created_at')
            ->get();
    }

    public function addDump()
    {
        $this->validate(['newDumpName' => 'required|string|max:255']);
        $dump = \App\Models\Dump::create([
            'name_dump' => $this->newDumpName,
            'last_updated_by' => auth()->id() // Фиксируем автора
        ]);

        // Хронометраж: мастер создал отвал.
        \App\Services\EventLogger::log(
            entityType: 'dump',
            entityId: $dump->id,
            action: 'created',
            newValue: $dump->name_dump,
            entityLabel: 'Отвал ' . $dump->name_dump,
        );

        $this->reset('newDumpName');
        
        // Автоматически открываем форму создания зоны для нового отвала
        $this->addZoneDumpId = $dump->id;

        // Автозапуск оптимизации — добавлен новый отвал, нужно пересчитать маршруты
        $this->autoOptimizeRoutes('добавлении отвала');

        // Сброс кеша перегрузок + Livewire getter activeRoutes (маршруты зависят от зон)
        $this->invalidateCache(['dumps']);
        $this->invalidateLivewireCache(['activeRoutes']);

        $this->dispatch('notify', ['type' => 'success', 'message' => 'Перегрузка добавлена. Создайте зону.']);
    }

    public function deleteDump($id)
    {
        $dump = \App\Models\Dump::find($id);
        $dumpName = $dump?->name_dump ?? '#' . $id;

        // Хронометраж: до delete — после имя уже не достать.
        \App\Services\EventLogger::log(
            entityType: 'dump',
            entityId: (int) $id,
            action: 'deleted',
            oldValue: $dumpName,
            entityLabel: 'Отвал ' . $dumpName,
        );

        try { $dump?->delete(); } catch (\Exception $e) {}

        // Автозапуск оптимизации — отвал удалён, нужно пересчитать маршруты
        $this->autoOptimizeRoutes('удалении отвала');

        // Сброс кеша перегрузок + Livewire getter activeRoutes
        $this->invalidateCache(['dumps']);
        $this->invalidateLivewireCache(['activeRoutes']);
        $this->dispatch('notify', ['type' => 'info', 'message' => 'Перегрузка удалена']);
    }

    public function toggleAddZone($dumpId)
    {
        $this->addZoneDumpId = $this->addZoneDumpId === $dumpId ? null : $dumpId;
    }

    public function addZone($dumpId)
    {
        $this->validate([
            'newZoneName' => 'required|string',
            'newZoneRockId' => 'required|exists:rocks,id',
            'newZoneCapacity' => 'required|numeric',
            'newZoneVolume' => 'required|numeric',
        ]);

        $zone = \App\Models\Zone::create([
            'dump_id' => $dumpId,
            'name_zone' => $this->newZoneName,
            'capacity' => $this->newZoneCapacity,
            'volume' => $this->newZoneVolume,
            'delivery' => true,
            'last_updated_by' => auth()->id() // Фиксируем автора
        ]);
        
        $zone->rocks()->sync([$this->newZoneRockId]);

        // Хронометраж: мастер создал зону отвала.
        \App\Services\EventLogger::log(
            entityType: 'zone',
            entityId: $zone->id,
            action: 'created',
            newValue: $zone->name_zone . ', вместимость ' . $zone->capacity,
            context: ['dump_id' => $dumpId],
            entityLabel: 'Зона ' . $zone->name_zone,
        );

        $this->reset(['newZoneName', 'newZoneRockId', 'newZoneCapacity', 'newZoneVolume', 'addZoneDumpId']);

        // Сброс кеша перегрузок + Livewire getter activeRoutes (зона изменилась → маршруты тоже)
        $this->invalidateCache(['dumps']);
        $this->invalidateLivewireCache(['activeRoutes']);
        $this->dispatch('notify', ['type' => 'success', 'message' => 'Зона добавлена']);
    }

    public function updateZoneField($zoneId, $field, $value)
    {
        $zone = \App\Models\Zone::find($zoneId);
        if (!$zone) return;

        // Запоминаем старое значение delivery — нужно для выбора ZoneOpened vs ZoneClosed
        $oldDelivery = $zone->delivery;

        // Старое значение поля — для журнала хронометража (до мутации).
        $oldFieldValue = match ($field) {
            'rock_id' => $zone->rocks->first()?->name_rock,
            default   => isset($zone->{$field}) ? (string) $zone->{$field} : null,
        };

        // === No-op guard: без реального изменения не дёргаем БД, события и уведомления.
        // Инлайн-редакторы мастер-панели коммитятся на blur/Enter — защита от
        // повторных коммитов того же значения (спам «Зона обновлена» + лишние
        // RoutesUpdated/пересинхронизации на каждый чих).
        if ($field === 'delivery') {
            $newValue = filter_var($value, FILTER_VALIDATE_BOOLEAN);
            if ($newValue === (bool) $zone->delivery) return;
            $zone->delivery = $newValue;
        } elseif (in_array($field, ['volume', 'capacity'])) {
            if (!is_numeric($value)) {
                $this->dispatch('notify', ['type' => 'error', 'message' => 'Объём и вместимость должны быть числом']);
                return;
            }
            $newValue = (float) $value;
            if ($newValue < 0) {
                $this->dispatch('notify', ['type' => 'error', 'message' => 'Значение не может быть отрицательным']);
                return;
            }
            if (abs($newValue - (float) $zone->$field) < 0.001) return; // не изменилось — молча
            $zone->$field = $newValue;
        } elseif ($field === 'name_zone') {
            $newValue = trim((string) $value);
            if ($newValue === '') {
                $this->dispatch('notify', ['type' => 'error', 'message' => 'Название зоны не может быть пустым']);
                return;
            }
            if ($newValue === $zone->name_zone) return; // не изменилось — молча
            $zone->name_zone = $newValue;
        } elseif ($field === 'rock_id') {
            // Зона не может быть без породы — пустое значение игнорируем,
            // иначе sync([""]) падает с SQL ERROR invalid bigint: "" (Postgres).
            if ($value === '' || $value === null || !is_numeric($value)) {
                $this->dispatch('notify', ['type' => 'error', 'message' => 'Зона не может быть без породы — выберите породу.']);
                $this->invalidateCache(['dumps']);
                $this->invalidateLivewireCache(['dumps']);
                return;
            }
            // Та же порода — молча, без sync/событий
            if ((int) $value === (int) ($zone->rocks->first()?->id ?? 0)) return;
            $zone->rocks()->sync([(int) $value]);
        } else {
            return; // неизвестное поле — игнорируем
        }

        // Фиксируем, кто изменил зону
        $zone->last_updated_by = auth()->id();
        $zone->save();

        // Хронометраж: правка зоны мастером (old → new по полю). Кто — актёр
        // из auth (last_updated_by пишется в саму зону).
        \App\Services\EventLogger::log(
            entityType: 'zone',
            entityId: $zone->id,
            action: 'updated',
            oldValue: (string) ($oldFieldValue ?? '—'),
            newValue: (string) match ($field) {
                'rock_id' => $zone->rocks->first()?->name_rock ?? '—',
                default   => $zone->{$field} ?? '—',
            },
            context: ['field' => $field, 'dump_id' => $zone->dump_id],
            entityLabel: 'Зона ' . $zone->name_zone,
        );

        app(\App\Services\MiningOrderSyncService::class)->syncActiveStatusForZone($zone->id);

        // ОТПРАЛЯЕМ СИГНАЛ ВОДИТЕЛЯМ
        event(new \App\Events\RoutesUpdated());

        // === EVENT-DRIVEN (Подход B): диспатчим ZoneOpened или ZoneClosed ===
        // Process Manager (RouteAssignmentListener) через queue worker найдёт
        // ждущих драйверов и попытается им назначить маршрут.
        if ($field === 'delivery') {
            // Сохранили delivery в зоне — проверяем, изменилось ли
            $zone->refresh();
            if ($zone->delivery && !$oldDelivery) {
                // Была закрыта, теперь открыта
                try {
                    event(new \App\Events\ZoneOpened(
                        zone: $zone,
                        userId: auth()->id(),
                    ));
                } catch (\Exception $e) {
                    Log::error('updateZoneField ZoneOpened dispatch: ' . $e->getMessage());
                }
            } elseif (!$zone->delivery && $oldDelivery) {
                // Была открыта, теперь закрыта
                try {
                    event(new \App\Events\ZoneClosed(
                        zone: $zone,
                        userId: auth()->id(),
                    ));
                } catch (\Exception $e) {
                    Log::error('updateZoneField ZoneClosed dispatch: ' . $e->getMessage());
                }
            }
        }

        // Сброс кеша перегрузок + Livewire getter activeRoutes (зона изменилась)
        $this->invalidateCache(['dumps']);
        $this->invalidateLivewireCache(['activeRoutes']);
        // Инлайн-правки НЕ тостят «Зона обновлена»: визуальный отклик — сама
        // таблица (верт./т.м³/проценты синхронно обновились), уведомления —
        // только об ошибках (см. guards выше). Иначе blur каждой ячейки
        // плодил всплывашки.
    }

        public function deleteZone($zoneId)
    {
        $zone = \App\Models\Zone::find($zoneId);
        if (!$zone) return;

        // 1. Снимаем привязку зоны с маршрутами и делаем их неактивными
        \App\Models\MiningOrder::where('zone_id', $zoneId)->update([
            'zone_id' => null,
            'active' => false
        ]);

        // Хронометраж: до delete (имя/объём после — не достать).
        \App\Services\EventLogger::log(
            entityType: 'zone',
            entityId: $zone->id,
            action: 'deleted',
            oldValue: $zone->name_zone . ' (' . $zone->volume . ' из ' . $zone->capacity . ' т.м³)',
            context: ['dump_id' => $zone->dump_id],
            entityLabel: 'Зона ' . $zone->name_zone,
        );

        // 2. Удаляем саму зону
        $zone->delete();

        // Сброс кеша перегрузок + Livewire getter activeRoutes
        $this->invalidateCache(['dumps']);
        $this->invalidateLivewireCache(['activeRoutes']);
        $this->dispatch('notify', ['type' => 'info', 'message' => 'Зона удалена']);
    }

    public function openBermModal(int $zoneId): void
    {
        $zone = \App\Models\Zone::with('dump', 'rocks')->find($zoneId);
        if (!$zone) {
            $this->dispatch('notify', ['type' => 'error', 'message' => 'Зона не найдена']);
            return;
        }

        // Проверяем, нет ли уже активной обваловки
        $bermService = app(\App\Services\BermService::class);
        if ($bermService->isZoneUnderBerm($zoneId)) {
            $this->dispatch('notify', ['type' => 'warning', 'message' => 'На эту зону уже есть активный запрос обваловки']);
            return;
        }

        // Проверяем, что у зоны заданы породы
        if ($zone->rocks->isEmpty()) {
            $this->dispatch('notify', ['type' => 'error', 'message' => 'У зоны не заданы породы. Сначала укажите породу через панель мастера.']);
            return;
        }

        $this->bermZoneId = $zoneId;
        $this->bermZoneName = $zone->name_zone . ' (' . $zone->dump?->name_dump . ')';
        $this->bermTrucksNeeded = 1;
        // Порода берётся автоматически из зоны (первая порода)
        // — селект выбора убран, т.к. порода определяется зоной
        $this->bermRockId = $zone->rocks->first()->id;
        $this->showBermModal = true;
    }

    public function closeBermModal(): void
    {
        $this->showBermModal = false;
        $this->bermZoneId = null;
        $this->bermZoneName = null;
        $this->bermTrucksNeeded = 1;
        $this->bermRockId = null;
    }

    public function createBermRequest(): void
    {
        if (!$this->bermZoneId) {
            $this->dispatch('notify', ['type' => 'error', 'message' => 'Зона не выбрана']);
            return;
        }

        if ($this->bermTrucksNeeded < 1 || $this->bermTrucksNeeded > 50) {
            $this->dispatch('notify', ['type' => 'error', 'message' => 'Количество самосвалов должно быть от 1 до 50']);
            return;
        }

        try {
            $bermService = app(\App\Services\BermService::class);
            $request = $bermService->createRequest(
                $this->bermZoneId,
                $this->bermTrucksNeeded,
                $this->bermRockId,
                auth()->id()
            );

            // Проверяем результат — сколько реально назначено сейчас
            $request->refresh();
            $assigned = $request->trucks_assigned;
            $needed = $request->trucks_needed;
            $remaining = $request->remainingToAssign();

            if ($assigned > 0 && $remaining === 0) {
                // Все назначены сразу
                $this->dispatch('notify', [
                    'type' => 'success',
                    'message' => "Запрос на обваловку создан. Назначено: {$assigned}/{$needed}.",
                ]);
            } elseif ($assigned > 0) {
                // Часть назначена, часть в очереди
                $this->dispatch('notify', [
                    'type' => 'success',
                    'message' => "Запрос на обваловку создан. Назначено: {$assigned}/{$needed}, остаток: {$remaining} — будут назначены по мере освобождения самосвалов.",
                ]);
            } else {
                // Никто не назначен сейчас — это нормально!
                // Запрос создан и ждёт в очереди. Самосвалы назначатся автоматически
                // когда освободятся (через RouteAssignmentService::assignForTruck → BermService::assignTrucks)
                $freeTrucks = \App\Models\Truck::whereIn('status', ['free', 'completed'])->count();

                \Illuminate\Support\Facades\Log::info('BermRequest: создан, самосвалы в очереди', [
                    'request_id'      => $request->id,
                    'zone_id'         => $this->bermZoneId,
                    'dump_id'         => $request->dump_id,
                    'trucks_needed'   => $needed,
                    'trucks_assigned' => $assigned,
                    'free_trucks'     => $freeTrucks,
                ]);

                $this->dispatch('notify', [
                    'type' => 'success',
                    'message' => "Запрос на обваловку создан (нужно {$needed}). Самосвалы будут назначены автоматически по мере их освобождения.",
                ]);
            }

            $this->closeBermModal();

            // Сброс кеша — создан berm-запрос, dumps и activeBermRequests изменились
            $this->invalidateCache(['dumps']);
            $this->invalidateLivewireCache(['activeBermRequests', 'dumps']);

        } catch (\Exception $e) {
            Log::error('createBermRequest failed', ['error' => $e->getMessage()]);
            $this->dispatch('notify', ['type' => 'error', 'message' => $e->getMessage()]);
        }
    }

    public function cancelBermRequest(int $requestId): void
    {
        try {
            $bermService = app(\App\Services\BermService::class);
            $bermService->cancelRequest($requestId, auth()->id());

            $this->dispatch('notify', [
                'type' => 'info',
                'message' => 'Запрос на обваловку отменён. Обычные маршруты снова доступны.',
            ]);

            // Сброс кеша — berm-запрос отменён
            $this->invalidateCache(['dumps']);
            $this->invalidateLivewireCache(['activeBermRequests', 'dumps']);

        } catch (\Exception $e) {
            $this->dispatch('notify', ['type' => 'error', 'message' => $e->getMessage()]);
        }
    }

}