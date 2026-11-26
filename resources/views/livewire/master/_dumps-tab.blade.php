<div wire:key="tab-dumps" class="mt-4 space-y-4">
            @php
                // Объём вертушки — единая точка (system_settings → VolumeConverter).
                // Считаем один раз для partial, иначе N DB-запросов на строку зоны.
                $vertushkaM3 = \App\Support\VolumeConverter::vertushkaM3();
            @endphp
            <div class="bg-white p-4 rounded-xl border shadow-sm flex gap-2">
                <input type="text" wire:model="newDumpName" placeholder="Название новой перегрузки" class="flex-1 border-gray-300 rounded-md shadow-sm py-2">
                @error('newDumpName')
                    <p class="text-red-500 text-xs mt-1">{{ $message }}</p>
                @enderror
                <button wire:click="addDump" class="px-4 py-2 bg-emerald-600 text-white rounded-md font-semibold uppercase text-sm hover:bg-emerald-700">Добавить</button>
            </div>

            @foreach($dumps as $dump)
                <div wire:key="dump-{{ $dump->id }}" class="bg-white rounded-xl border shadow-sm overflow-hidden">
                    <div class="p-4 border-b bg-slate-50 flex justify-between items-center gap-2">
                        <div class="flex items-center gap-2 flex-1 min-w-0">
                            <h3 class="font-bold text-gray-800 uppercase text-sm truncate">{{ $dump->name_dump }}</h3>
                            {{-- Бейдж обваловки — компактный, в заголовке --}}
                            @if($this->activeBermRequests->isNotEmpty() && $this->activeBermRequests->contains('dump_id', $dump->id))
                                @foreach($this->activeBermRequests->where('dump_id', $dump->id) as $berm)
                                    <span wire:key="berm-{{ $berm->id }}" class="px-2 py-0.5 bg-orange-100 text-orange-800 text-xs font-bold rounded-full border border-orange-300 whitespace-nowrap flex items-center gap-1">
                                        <i class="fas fa-mountain"></i>
                                        Обваловать {{ $berm->zone?->name_zone }}:
                                        <span class="text-emerald-600">{{ $berm->trucks_completed }}</span><span class="text-gray-400">/</span><span class="text-red-600">{{ $berm->trucks_needed }}</span>
                                        <button wire:click="cancelBermRequest({{ $berm->id }})" wire:confirm="Отменить обваловку?" class="text-red-500 hover:text-red-700 ml-0.5 leading-none" title="Отменить">×</button>
                                    </span>
                                @endforeach
                            @endif
                        </div>
                        <div class="flex gap-2 items-center">
                            <button wire:click="toggleAddZone({{ $dump->id }})" class="text-blue-500 hover:text-blue-700 text-xs font-semibold uppercase">
                                + Добавить зону
                            </button>
                            <button wire:click="deleteDump({{ $dump->id }})" wire:confirm="Удалить перегрузку?" class="text-red-400 hover:text-red-600 text-sm"><i class="fas fa-trash"></i></button>
                        </div>
                    </div>

                    <!-- Форма добавления зоны -->
                    @if($addZoneDumpId === $dump->id)
                        <div class="p-4 bg-blue-50 border-b grid grid-cols-1 md:grid-cols-5 gap-3 items-end">
                            <div class="md:col-span-2">
                                <label class="text-xs text-gray-500 uppercase">Название зоны</label>
                                <input type="text" wire:model="newZoneName" placeholder="Зона 1" class="w-full border-gray-300 rounded-md text-sm py-1 @error('newZoneName') border-red-500 bg-red-50 @enderror">
                                @error('newZoneName') <p class="text-red-500 text-xs mt-1">{{ $message }}</p> @enderror
                            </div>
                            <div>
                                <label class="text-xs text-gray-500 uppercase">Порода</label>
                                <select wire:model="newZoneRockId" class="w-full border-gray-300 rounded-md text-sm py-1 @error('newZoneRockId') border-red-500 bg-red-50 @enderror">
                                    <option value="">Выберите</option>
                                    @foreach($rocks as $rock)<option value="{{ $rock->id }}">{{ $rock->name_rock }}</option>@endforeach
                                </select>
                                @error('newZoneRockId') <p class="text-red-500 text-xs mt-1">{{ $message }}</p> @enderror
                            </div>
                            <div>
                                <label class="text-xs text-gray-500 uppercase">Вместимость (м³)</label>
                                <input type="number" wire:model="newZoneCapacity" class="w-full border-gray-300 rounded-md text-sm py-1 @error('newZoneCapacity') border-red-500 bg-red-50 @enderror">
                                @error('newZoneCapacity') <p class="text-red-500 text-xs mt-1">{{ $message }}</p> @enderror
                            </div>
                            <div class="flex gap-2">
                                <div class="flex-1">
                                    <label class="text-xs text-gray-500 uppercase">Текущ. объем (м³)</label>
                                    <input type="number" wire:model="newZoneVolume" class="w-full border-gray-300 rounded-md text-sm py-1 @error('newZoneVolume') border-red-500 bg-red-50 @enderror">
                                    @error('newZoneVolume') <p class="text-red-500 text-xs mt-1">{{ $message }}</p> @enderror
                                </div>
                                <button wire:click="addZone({{ $dump->id }})" class="px-3 py-2 bg-emerald-600 text-white rounded-md text-xs uppercase font-bold whitespace-nowrap">Создать</button>
                            </div>
                        </div>
                    @endif

                    <!-- Список зон этой перегрузки с инлайн-редактированием -->
                    @if($dump->zones->isNotEmpty())
                    <table class="w-full text-sm">
                        <thead class="bg-slate-50 border-b">
                            <tr>
                                <th class="text-left p-2 font-semibold text-gray-600 w-1/4">Зона</th>
                                <th class="text-left p-2 font-semibold text-gray-600">Порода</th>
                                <th class="text-left p-2 font-semibold text-gray-600">Текущ. (верт.)</th>
                                <th class="text-left p-2 font-semibold text-gray-600">Вмест. (верт.)</th>
                                <th class="text-center p-2 font-semibold text-gray-600">Принимает</th>
                                <th class="text-center p-2 font-semibold text-gray-600">Обваловать</th>
                                <th class="text-center p-2 font-semibold text-gray-600">Удалить</th>
                            </tr>
                        </thead>
                        <tbody>
                            @foreach($dump->zones as $zone)
                                    @php
                                        $fillPercent = $zone->capacity > 0 ? min($zone->volume / $zone->capacity * 100, 100) : 0;
                                        $currentRockId = $zone->rocks->first()?->id;
                                        // Кнопка «Цель» — только для пород с показателями качества;
                                        // у вскрыши/нерудных без метрик цели нет (K_q = 1).
                                        $zoneRockHasMetrics = $currentRockId
                                            && \App\Domain\QualityMetrics::metricsForRock((int) $currentRockId)->isNotEmpty();
                                    @endphp
                                <tr wire:key="zone-{{ $zone->id }}" class="border-b {{ !$zone->delivery ? 'opacity-50 bg-slate-50' : '' }}">
                                    <td class="p-2">
                                        {{-- Название зоны — буферизованный инлайн-редактор (Alpine).
                                             Коммит ТОЛЬКО на blur/Enter и ТОЛЬКО при изменении — нет
                                             roundtrip/уведомлений на пустые действия. Отображение
                                             управляется x-model, поэтому морф Livewire не может
                                             оставить в инпуте чужое или устаревшее значение. --}}
                                        <div x-data="{
                                                val: @js($zone->name_zone),
                                                saved: @js($zone->name_zone),
                                                get dirty() { return this.val !== this.saved },
                                                commit() {
                                                    if (! this.dirty) return;
                                                    const v = this.val.trim();
                                                    if (v === '') { this.val = this.saved; return }
                                                    $wire.call('updateZoneField', {{ $zone->id }}, 'name_zone', v);
                                                    this.saved = v;
                                                    this.val = v;
                                                }
                                            }">
                                            <input type="text" x-model="val" autocomplete="off"
                                                   value="{{ $zone->name_zone }}"
                                                   @blur="commit()"
                                                   @keydown.enter.prevent="$event.target.blur()"
                                                   class="w-full rounded-md border border-sky-200 bg-sky-50/60 text-sm py-1 px-2 outline-none transition focus:border-sky-400 focus:ring-2 focus:ring-sky-100"
                                                   :class="dirty && 'bg-amber-100 border-amber-400'">
                                        </div>
                                        <div class="flex items-center gap-2">
                                                <div class="w-24 bg-gray-200 rounded-full h-2.5">
                                                    <div class="h-2.5 rounded-full {{ $fillPercent > 90 ? 'bg-red-500' : ($fillPercent > 70 ? 'bg-amber-500' : 'bg-emerald-500') }}" style="width: {{ $fillPercent }}%"></div>
                                                </div>
                                                <span class="text-xs text-gray-500">{{ round($fillPercent) }}%</span>
                                            </div>
                                        @if($zoneRockHasMetrics)
                                            <button wire:click="openZoneQualityModal({{ $zone->id }})" class="mt-1 text-xs font-semibold uppercase text-sky-600 hover:text-sky-800 whitespace-nowrap" title="Целевое качество зоны (per-rock)">
                                            <i class="fas fa-bullseye mr-0.5"></i> Целевое качество
                                                @php $tq = is_array($zone->target_quality) ? $zone->target_quality : []; @endphp
                                                @if(!empty($tq)) <span class="text-gray-400 normal-case">· {{ count($tq) }}</span> @endif
                                            </button>
                                        @endif
                                    </td>
                                    <td class="p-2">
                                        <select wire:key="zr-{{ $zone->id }}"
                                                wire:change="updateZoneField({{ $zone->id }}, 'rock_id', $event.target.value)"
                                                class="w-full rounded-md border border-sky-200 bg-sky-50/60 text-sm py-1 px-2 outline-none transition focus:border-sky-400 focus:ring-2 focus:ring-sky-100">
                                            @foreach($rocks as $rock)
                                                <option value="{{ $rock->id }}" @if($zone->rocks->first()?->id == $rock->id) selected @endif>{{ $rock->name_rock }}</option>
                                            @endforeach
                                        </select>
                                    </td>
                                    <td class="p-2">
                                        <div class="flex items-center gap-1">
                                            {{-- Текущ. (верт.) — text + inputmode=numeric вместо type="number":
                                                 у number-спиннера КАЖДЫЙ клик по стрелке стрелял change →
                                                 roundtrip → уведомление. Теперь коммит на blur/Enter при
                                                 изменении; ввод в «вертушках», на сервер уходит ×{{ $vertushkaM3 }} (м³). --}}
                                            <div x-data="{
                                                    val: '{{ (int) round($zone->volume / $vertushkaM3) }}',
                                                    saved: '{{ (int) round($zone->volume / $vertushkaM3) }}',
                                                    get dirty() { return String(this.val) !== String(this.saved) },
                                                    commit() {
                                                        if (! this.dirty) return;
                                                        const n = parseInt(this.val, 10);
                                                        if (isNaN(n) || n < 0) { this.val = this.saved; return }
                                                        $wire.call('updateZoneField', {{ $zone->id }}, 'volume', n * {{ $vertushkaM3 }});
                                                        this.saved = String(n);
                                                        this.val = String(n);
                                                    }
                                                }">
                                                <input type="text" inputmode="numeric" x-model="val" autocomplete="off"
                                                       value="{{ (int) round($zone->volume / $vertushkaM3) }}"
                                                       @blur="commit()"
                                                       @keydown.enter.prevent="$event.target.blur()"
                                                       class="w-16 text-center rounded-md border border-sky-200 bg-sky-50/60 text-sm py-1 px-2 outline-none transition focus:border-sky-400 focus:ring-2 focus:ring-sky-100"
                                                       :class="dirty && 'bg-amber-100 border-amber-400'">
                                            </div>
                                            {{-- Класс whitespace-nowrap не даст тексту разорваться на две строки --}}
                                            <span class="text-xs text-gray-400 whitespace-nowrap">({{ number_format($zone->volume / 1000, 2, '.', ' ') }}&nbsp;т.м³)</span>
                                        </div>
                                    </td>
                                    <td class="p-2">
                                        <div class="flex items-center gap-1">
                                            {{-- Вмест. (верт.) — формат один в один как «Текущ. (верт.)»:
                                                 в инпуте вертушки (capacity / {{ $vertushkaM3 }}), в скобках т.м³.
                                                 value-атрибут — фоллбэк до инициализации Alpine:
                                                 инпут не бывает пустым даже без JS/при сбое Alpine. --}}
                                            <div x-data="{
                                                    val: '{{ (int) round($zone->capacity / $vertushkaM3) }}',
                                                    saved: '{{ (int) round($zone->capacity / $vertushkaM3) }}',
                                                    get dirty() { return String(this.val) !== String(this.saved) },
                                                    commit() {
                                                        if (! this.dirty) return;
                                                        const n = parseInt(this.val, 10);
                                                        if (isNaN(n) || n < 0) { this.val = this.saved; return }
                                                        $wire.call('updateZoneField', {{ $zone->id }}, 'capacity', n * {{ $vertushkaM3 }});
                                                        this.saved = String(n);
                                                        this.val = String(n);
                                                    }
                                                }">
                                                <input type="text" inputmode="numeric" x-model="val" autocomplete="off"
                                                       value="{{ (int) round($zone->capacity / $vertushkaM3) }}"
                                                       @blur="commit()"
                                                       @keydown.enter.prevent="$event.target.blur()"
                                                       class="w-16 text-center rounded-md border border-sky-200 bg-sky-50/60 text-sm py-1 px-2 outline-none transition focus:border-sky-400 focus:ring-2 focus:ring-sky-100"
                                                       :class="dirty && 'bg-amber-100 border-amber-400'">
                                            </div>
                                            {{-- Класс whitespace-nowrap не даст тексту разорваться на две строки --}}
                                            <span class="text-xs text-gray-400 whitespace-nowrap">({{ number_format($zone->capacity / 1000, 2, '.', ' ') }}&nbsp;т.м³)</span>
                                        </div>
                                    </td>
                                    <td class="p-2 text-center">
                                        <input type="checkbox" wire:change="updateZoneField({{ $zone->id }}, 'delivery', $event.target.checked)" {{ $zone->delivery ? 'checked' : '' }} class="rounded text-emerald-600 h-5 w-5 cursor-pointer">
                                    </td>
                                    <td class="p-2 text-center">
                                        @if($zone->delivery)
                                            <span class="text-gray-300" title="Зона открыта — обваловка не нужна">
                                                <i class="fas fa-mountain"></i>
                                            </span>
                                        @else
                                            <button wire:click="openBermModal({{ $zone->id }})" class="text-orange-500 hover:text-orange-700" title="Зона закрыта — запросить обваловку">
                                                <i class="fas fa-mountain"></i>
                                            </button>
                                        @endif
                                    </td>
                                    <td class="p-2 text-center">
                                        <button wire:click="deleteZone({{ $zone->id }})" wire:confirm="Удалить зону? Привязанные к ней маршруты станут неактивными." class="text-red-400 hover:text-red-600">
                                            <i class="fas fa-trash-alt"></i>
                                        </button>
                                    </td>
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                    @else
                        <div class="p-4 text-center text-gray-500 text-sm">Нет зон. Нажмите "+ Добавить зону".</div>
                    @endif

                </div>
            @endforeach
        </div>