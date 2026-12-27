        <div x-show="tab === 'assignTab'" x-cloak class="mt-4" id="assignTab">
            <div class="bg-white rounded-xl border shadow-sm p-6">
                @php
                    // Замороженный флаг из компонента (см. selectedTruckIsLoaded):
                    // НЕ вызывать живой isSelectedTruckLoaded() — свежий DB-запрос
                    // на каждом рендере перестраивает грид во время выбора и морф
                    // сносит открытый <select>.
                    $selectedTruckIsLoaded = $this->selectedTruckIsLoaded;
                    $loadedTruckInfo = $this->loaded_truck_info;
                @endphp

                @if($selectedTruckIsLoaded && $loadedTruckInfo)
                    <div wire:key="assign-loaded-note" class="p-4 bg-amber-50 border-l-4 border-amber-500 text-amber-700 rounded mb-4 text-sm">
                        <i class="fas fa-info-circle mr-1"></i>
                        <strong>Грузовик уже загружен</strong> — выберите только зону разгрузки.
                        <br>
                        <span class="mr-3">Забой: <strong>{{ $loadedTruckInfo['miner_name'] }}</strong></span>
                        <span>Загрузка: <strong>{{ $loadedTruckInfo['load_volume'] ?? '?' }} т</strong></span>
                    </div>
                @endif
                
                <div wire:key="assign-grid" class="grid grid-cols-1 md:grid-cols-4 gap-4 mb-6">
                    <div wire:key="assign-truck">
                        <label class="block text-xs uppercase font-semibold text-gray-500 mb-1">Самосвал</label>
                        {{-- Гард открытых списков вкладки «Назначить», три слоя.
                             1) assignSelectActive. НАВЕДЕНИЕ/ФОКУС — $set(..., true, true):
                                НЕМЕДЛЕННЫЙ коммит. Раньше (до заморозки loaded_truck_info
                                и wire:key) его рендер перестраивал вкладку и сносил
                                селект, поэтому ставили deferred; теперь данные вкладки
                                заморожены на время выбора и ответ коммита идентичен DOM
                                — морф безвреден, а гард доезжает до сервера за RTT (не
                                со следующим poll/broadcast) и успевает отключить
                                loadData/pruneAssignSelection ДО первого фонового события
                                прогона. УХОД/BLUR — $set(..., false, false): снимается
                                deferred, следующим естественным запросом; защищать уже
                                нечего. В Livewire 3 третий аргумент $wire.$set — live,
                                НЕ deferred (семантика v2 — источник прошлого бага).
                             2) loaded_truck_info заморожена (frozenLoadedTruckInfo):
                                живой DB-запрос на каждом рендере менял amber-блок над
                                гридом во время прогона — «селект пропадает».
                             3) wire:key на структурных узлах вкладки: морф
                                сопоставляет узлы по ключам, а не по позициям (lookahead
                                у Livewire выключен) — смена веток @if не вытесняет грид.
                             wire:key на option — стабильный morph при смене статусов. --}}
                        <select wire:model.live="selectedTruckId" x-on:focus="$wire.$set('assignSelectActive', true, true)" x-on:blur="$wire.$set('assignSelectActive', false, false)" x-on:pointerenter="$wire.$set('assignSelectActive', true, true)" x-on:pointerleave="$wire.$set('assignSelectActive', false, false)" class="w-full border-gray-300 rounded-md shadow-sm py-2 text-sm">
                            <option value="">Выберите</option>
                            @foreach($this->free_trucks as $truck)
                                <option wire:key="truck-opt-{{ $truck->id }}" value="{{ $truck->id }}">{{ $truck->number }} ({{ $truck->load_capacity }}т) — {{ $truck->getStatusLabel() }}</option>
                            @endforeach
                        </select>
                        @if($selectedTruckId && !$selectedTruckIsLoaded)
                            @php $selectedTruck = $this->free_trucks->firstWhere('id', $selectedTruckId); @endphp
                            @if($selectedTruck && !in_array($selectedTruck->status, ['free', 'completed']))
                                <small class="text-amber-600 text-xs mt-1 block"><i class="fas fa-exclamation-triangle"></i> Переназначение (текущий будет отменён)</small>
                            @endif
                        @endif
                    </div>

                    @if(!$selectedTruckIsLoaded)
                        <div wire:key="assign-miner">
                            <label class="block text-xs uppercase font-semibold text-gray-500 mb-1">Забой</label>
                            <select wire:model.live="selectedMinerId" x-on:focus="$wire.$set('assignSelectActive', true, true)" x-on:blur="$wire.$set('assignSelectActive', false, false)" x-on:pointerenter="$wire.$set('assignSelectActive', true, true)" x-on:pointerleave="$wire.$set('assignSelectActive', false, false)" class="w-full border-gray-300 rounded-md shadow-sm py-2 text-sm">
                                <option value="">Выберите</option>
                                @foreach($this->active_miners_with_rock as $miner)
                                    <option wire:key="miner-opt-{{ $miner->id }}" value="{{ $miner->id }}">{{ $miner->name_miner }} (@if($miner->currentRock){{ $miner->currentRock->name_rock }}@elseif($miner->rocks->first()){{ $miner->rocks->first()->name_rock }}@else—@endif)</option>
                                @endforeach
                            </select>
                        </div>

                        <div wire:key="assign-order">
                            <label class="block text-xs uppercase font-semibold text-gray-500 mb-1">Маршрут</label>
                            <select wire:model.live="selectedOrderId" x-on:focus="$wire.$set('assignSelectActive', true, true)" x-on:blur="$wire.$set('assignSelectActive', false, false)" x-on:pointerenter="$wire.$set('assignSelectActive', true, true)" x-on:pointerleave="$wire.$set('assignSelectActive', false, false)" class="w-full border-gray-300 rounded-md shadow-sm py-2 text-sm" @if(!$selectedMinerId) disabled @endif>
                                <option value="">Выберите забой сначала</option>
                                @foreach($availableOrders as $order)
                                    <option wire:key="order-opt-{{ $order['id'] }}" value="{{ $order['id'] }}">{{ $order['dump_name'] }} ({{ $order['distance'] }} км)</option>
                                @endforeach
                            </select>
                            @if($availableOrders && count($availableOrders) === 0 && $selectedMinerId)
                                <small class="text-amber-600 text-xs mt-1 block">Нет маршрутов с доступными зонами</small>
                            @endif
                        </div>
                    @else
                        <div wire:key="assign-rock">
                            <label class="block text-xs uppercase font-semibold text-gray-500 mb-1">Забой (авто)</label>
                            <input type="text" class="w-full border-gray-300 rounded-md shadow-sm py-2 text-sm bg-slate-100" value="{{ $loadedTruckInfo['miner_name'] ?? '—' }}" disabled>
                        </div>
                        <div>
                            <label class="block text-xs uppercase font-semibold text-gray-500 mb-1">Порода <span class="text-gray-400 normal-case">(можно изменить)</span></label>
                            <select wire:model.live="loadedTruckRockId" x-on:focus="$wire.$set('assignSelectActive', true, true)" x-on:blur="$wire.$set('assignSelectActive', false, false)" x-on:pointerenter="$wire.$set('assignSelectActive', true, true)" x-on:pointerleave="$wire.$set('assignSelectActive', false, false)" class="w-full border-gray-300 rounded-md shadow-sm py-2 text-sm">
                                <option value="">Выберите породу</option>
                                @foreach($rocks as $rock)
                                    <option wire:key="rock-opt-{{ $rock->id }}" value="{{ $rock->id }}">{{ $rock->name_rock }}</option>
                                @endforeach
                            </select>
                        </div>
                    @endif

                    <div wire:key="assign-zone">
                        <label class="block text-xs uppercase font-semibold text-gray-500 mb-1">Зона разгрузки</label>
                        <select wire:model.live="selectedZoneId" x-on:focus="$wire.$set('assignSelectActive', true, true)" x-on:blur="$wire.$set('assignSelectActive', false, false)" x-on:pointerenter="$wire.$set('assignSelectActive', true, true)" x-on:pointerleave="$wire.$set('assignSelectActive', false, false)" class="w-full border-gray-300 rounded-md shadow-sm py-2 text-sm" @if(!$selectedTruckIsLoaded && !$selectedOrderId) disabled @endif>
                            <option value="">Автоматически (наименее заполненная)</option>
                            @foreach($availableZones as $zone)
                                <option wire:key="zone-opt-{{ $zone['id'] }}" value="{{ $zone['id'] }}">{{ $zone['dump_name'] ?? '' }} - {{ $zone['name'] }} ({{ $zone['fill'] }}%)</option>
                            @endforeach
                        </select>
                        @if($selectedTruckIsLoaded && count($availableZones) === 0)
                            <small class="text-red-600 text-xs mt-1 block"><i class="fas fa-exclamation-triangle"></i> Нет доступных зон для породы!</small>
                        @endif
                    </div>
                </div>

                <div wire:key="assign-actions" class="flex gap-3">
                    <button wire:click="assignRoute" wire:target="assignRoute" wire:loading.attr="disabled" class="relative whitespace-nowrap px-6 py-2 bg-emerald-600 text-white rounded-md font-semibold uppercase text-sm hover:bg-emerald-700 min-w-[110px] inline-flex items-center justify-center" @if(!$selectedTruckId) disabled @endif>
                        <span wire:target="assignRoute" wire:loading.class="invisible"><i class="whitespace-nowrap fas fa-check-circle mr-1"></i> Назначить</span>
                        <div wire:target="assignRoute" wire:loading class="absolute top-1/2 left-1/2 -translate-x-1/2 -translate-y-1/2">
                            <svg class="animate-spin h-4 w-4 text-white" xmlns="http://www.w3.org/2000/svg" fill="none" viewBox="0 0 24 24">
                                <circle class="opacity-25" cx="12" cy="12" r="10" stroke="currentColor" stroke-width="4"></circle>
                                <path class="opacity-75" fill="currentColor" d="M4 12a8 8 0 018-8V0C5.373 0 0 5.373 0 12h4zm2 5.291A7.962 7.962 0 014 12H0c0 3.042 1.135 5.824 3 7.938l3-2.647z"></path>
                            </svg>
                        </div>
                    </button>
                    <button wire:click="assignAllFree" wire:target="assignAllFree" wire:loading.attr="disabled" class="relative whitespace-nowrap px-6 py-2 bg-slate-200 text-slate-700 rounded-md font-semibold uppercase text-sm hover:bg-slate-300 min-w-[110px] inline-flex items-center justify-center">
                        <span wire:target="assignAllFree" wire:loading.class="invisible"><i class="whitespace-nowrap fas fa-sync mr-1"></i> Назначить всем</span>
                        <div wire:target="assignAllFree" wire:loading class="absolute top-1/2 left-1/2 -translate-x-1/2 -translate-y-1/2">
                            <svg class="animate-spin h-4 w-4 text-slate-700" xmlns="http://www.w3.org/2000/svg" fill="none" viewBox="0 0 24 24">
                                <circle class="opacity-25" cx="12" cy="12" r="10" stroke="currentColor" stroke-width="4"></circle>
                                <path class="opacity-75" fill="currentColor" d="M4 12a8 8 0 018-8V0C5.373 0 0 5.373 0 12h4zm2 5.291A7.962 7.962 0 014 12H0c0 3.042 1.135 5.824 3 7.938l3-2.647z"></path>
                            </svg>
                        </div>
                    </button>
                </div>
            </div>
        </div>