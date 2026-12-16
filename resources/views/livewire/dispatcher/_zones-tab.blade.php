        <div x-show="tab === 'zonesTab'" x-cloak class="mt-4" id="zonesTab">
            @php
                $zonesLoad = $this->zones_load;
                $overloadedZones = $this->overloaded_zones;
                // Зоны по перегрузкам: детерминированный порядок (см. WithZones::getZonesByDumpProperty)
                $zonesByDump = $this->zones_by_dump;
            @endphp

            <div class="flex justify-between items-center mb-4">
                <h5 class="font-bold text-gray-800 uppercase text-sm">Мониторинг зон разгрузки</h5>
                            <!-- Плашка пакетного применения -->
                        <div class="bg-amber-50 border-l-4 border-amber-400 p-4 mb-6 rounded flex flex-col sm:flex-row justify-between items-center gap-4">
                            <div class="text-amber-700 text-sm">
                                <i class="fas fa-exclamation-triangle mr-2"></i>
                                <strong>Внимание!</strong> Изменения статусов зон вступят в силу для самосвалов только после нажатия кнопки.
                            </div>
                                <button wire:click="applyZoneChanges" wire:target="applyZoneChanges" wire:loading.attr="disabled" class="relative px-6 py-2 bg-emerald-600 text-white rounded-md font-semibold uppercase text-sm hover:bg-emerald-700 whitespace-nowrap w-full sm:w-auto min-w-[110px] inline-flex items-center justify-center">
                                    <span wire:loading.class="invisible" wire:target="applyZoneChanges"><i class="whitespace-nowrap fas fa-truck mr-1"></i> Перенаправить технику</span>
                                    <div wire:loading wire:target="applyZoneChanges" class="absolute top-1/2 left-1/2 -translate-x-1/2 -translate-y-1/2">
                                        <svg class="animate-spin h-4 w-4 text-white" xmlns="http://www.w3.org/2000/svg" fill="none" viewBox="0 0 24 24">
                                            <circle class="opacity-25" cx="12" cy="12" r="10" stroke="currentColor" stroke-width="4"></circle>
                                            <path class="opacity-75" fill="currentColor" d="M4 12a8 8 0 018-8V0C5.373 0 0 5.373 0 12h4zm2 5.291A7.962 7.962 0 014 12H0c0 3.042 1.135 5.824 3 7.938l3-2.647z"></path>
                                        </svg>
                                    </div>
                                </button>
                        </div>
                <div class="flex gap-2">
                    @if(count($overloadedZones) > 0)
                        <button class="relative whitespace-nowrap px-4 py-2 bg-amber-500 text-white rounded-md text-xs font-semibold uppercase hover:bg-amber-600 min-w-[110px] inline-flex items-center justify-center" wire:click="balanceZones" wire:target="balanceZones" wire:loading.attr="disabled">
                            <span wire:target="balanceZones" wire:loading.class="invisible"><i class="whitespace-nowrap fas fa-balance-scale mr-1"></i> Балансировка</span>
                            <div wire:target="balanceZones" wire:loading class="absolute top-1/2 left-1/2 -translate-x-1/2 -translate-y-1/2">
                                <svg class="animate-spin h-4 w-4 text-white" xmlns="http://www.w3.org/2000/svg" fill="none" viewBox="0 0 24 24">
                                    <circle class="opacity-25" cx="12" cy="12" r="10" stroke="currentColor" stroke-width="4"></circle>
                                    <path class="opacity-75" fill="currentColor" d="M4 12a8 8 0 018-8V0C5.373 0 0 5.373 0 12h4zm2 5.291A7.962 7.962 0 014 12H0c0 3.042 1.135 5.824 3 7.938l3-2.647z"></path>
                                </svg>
                            </div>
                        </button>
                    @endif
                </div>
            </div>

            <!-- Статистика по зонам -->
            <div class="grid grid-cols-2 md:grid-cols-4 gap-4 mb-6">
                <div class="bg-white p-4 rounded-xl border shadow-sm text-center">
                    <p class="text-xs text-gray-500 uppercase">Всего зон</p>
                    <p class="text-2xl font-bold text-gray-800">{{ count($zonesLoad) }}</p>
                </div>
                <div class="bg-white p-4 rounded-xl border shadow-sm text-center">
                    <p class="text-xs text-gray-500 uppercase">Доступны</p>
                    <p class="text-2xl font-bold text-emerald-600">{{ count(array_filter($zonesLoad, fn($z) => $z['status'] === 'available')) }}</p>
                </div>
                <div class="bg-white p-4 rounded-xl border shadow-sm text-center">
                    <p class="text-xs text-gray-500 uppercase">Заняты</p>
                    <p class="text-2xl font-bold text-amber-500">{{ count(array_filter($zonesLoad, fn($z) => $z['status'] === 'busy')) }}</p>
                </div>
                <div class="bg-white p-4 rounded-xl border shadow-sm text-center">
                    <p class="text-xs text-gray-500 uppercase">Перегружены</p>
                    <p class="text-2xl font-bold text-red-600">{{ count(array_filter($zonesLoad, fn($z) => $z['status'] === 'overloaded')) }}</p>
                </div>
            </div>

            {{-- Карточки зон, сгруппированные по перегрузкам.
                Порядок детерминированный (перегрузки — по названию, зоны — по id,
                см. WithZones::getZonesByDumpProperty): при отработке разгрузок
                меняются только объёмы/статусы, МЕСТО каждой карточки неизменно.
                wire:key фиксирует элементы при Livewire-морфе — DOM не пересоздаётся.
                min-height слоты (мини-грид ТС и кнопка перенаправления) резервируем
                ПОСТОЯННО — высота карточек стабильна при любых изменениях данных. --}}
            <div class="space-y-5" wire:key="zones-by-dump">
                @foreach($zonesByDump as $dumpId => $dumpZones)
                    @php
                        $dumpName = $dumpZones->first()?->dump?->name_dump ?? 'Без перегрузки';
                        $zonesTotal = $dumpZones->count();
                        $zonesOpen = $dumpZones->where('delivery', true)->count();
                        $zoneWord = ($zonesTotal % 10 == 1 && $zonesTotal % 100 != 11) ? 'зона'
                            : (in_array($zonesTotal % 10, [2, 3, 4]) && !in_array($zonesTotal % 100, [12, 13, 14]) ? 'зоны' : 'зон');
                    @endphp
                    <section class="bg-slate-50/70 rounded-2xl border p-4" wire:key="dump-block-{{ $dumpId }}">
                        <div class="flex items-center gap-2 mb-3 flex-wrap">
                            <i class="fas fa-layer-group text-gray-400"></i>
                            <h5 class="font-bold text-gray-700 uppercase text-sm">{{ $dumpName }}</h5>
                            <span class="px-2 py-0.5 text-xs font-medium rounded-md bg-slate-200 text-slate-600">{{ $zonesTotal }} {{ $zoneWord }}</span>
                            <span class="px-2 py-0.5 text-xs font-medium rounded-md {{ $zonesOpen > 0 ? 'bg-emerald-100 text-emerald-700' : 'bg-red-100 text-red-700' }}">открыто {{ $zonesOpen }} из {{ $zonesTotal }}</span>
                        </div>
                        <div class="grid grid-cols-1 md:grid-cols-3 gap-4">
                            @foreach($dumpZones as $zone)
                                @php
                                    $fillPercent = $zone->capacity > 0 ? min($zone->volume / $zone->capacity * 100, 100) : 0;
                                    $loadStats = $zone->getLoadStats();
                                    $isOverloaded = $loadStats['is_overloaded'];
                                    $statusColors = ['available' => 'emerald', 'busy' => 'amber', 'overloaded' => 'red', 'full' => 'slate'];
                                    $statusLabels = ['available' => 'Доступна', 'busy' => 'Занята', 'overloaded' => 'ПЕРЕГРУЖЕНА', 'full' => 'Заполнена'];
                                    $statusColor = $statusColors[$loadStats['status']] ?? 'slate';
                                    $statusLabel = $statusLabels[$loadStats['status']] ?? $loadStats['status'];
                                    // Цвет ползунка заполнения = порода зоны (primary rock). Каждый тип
                                    // породы — свой цвет, чтобы визуально различать зоны на вкладке.
                                    // Ширина ползунка = реальный % заполнения (volume/capacity), перегруз
                                    // показан рамкой карточки ($isOverloaded → border-red-500).
                                    $rockBarColors = [
                                        'руда'      => 'bg-red-500',
                                        'вскрыша'   => 'bg-emerald-500',
                                        'песчаник'  => 'bg-amber-500',
                                        'известняк' => 'bg-sky-500',
                                    ];
                                    $primaryRockName = $zone->rocks->first()?->name_rock;
                                    $barColorClass = $rockBarColors[$primaryRockName] ?? 'bg-slate-400';
                                @endphp
                                <div wire:key="zone-card-{{ $zone->id }}" class="bg-white rounded-xl border shadow-sm p-4 relative {{ !$zone->delivery ? 'opacity-60' : '' }} {{ $isOverloaded ? 'border-red-500' : '' }}">

                                    <!-- Индикатор загрузки ТОЛЬКО для этой зоны -->
                                    {{-- wire:target по ИМЕНИ метода (без args): Livewire матчит любой вызов
                                         toggleZone(id, true|false) → overlay показывается во время тогла.
                                         ВАЖНО: нельзя писать два wire:target в одном атрибуте
                                         (wire:target="toggleZone(id,true) wire:target="toggleZone(id,false)")
                                         — HTML-парсер режет это на невалидное имя атрибута `togglezone(id,`
                                         с апострофом → Livewire morph бросает DOMException на КАЖДОМ
                                         refresh-dispatcher-data → морф ВСЕГО компонента обрывается →
                                         статусы/таймер/аналитика стейлятся во время демо-смены. --}}
                                    <div wire:loading wire:target="toggleZone" class="absolute inset-0 bg-white/70 rounded-xl flex items-center justify-center z-10">
                                        <i class="fas fa-spinner fa-spin text-emerald-600 text-2xl"></i>
                                    </div>

                                    <div class="flex justify-between items-center mb-3">
                                        <h5 class="font-bold text-gray-800">{{ $zone->name_zone }}</h5>
                                        <label class="flex items-center gap-2 cursor-pointer">
                                            <input type="checkbox"
                                                {{ $zone->delivery ? 'checked' : '' }}
                                                wire:change="toggleZone({{ $zone->id }}, {{ $zone->delivery ? 'false' : 'true' }})"
                                                wire:loading.attr="disabled"
                                                wire:target="toggleZone"
                                                class="rounded text-emerald-600 focus:ring-emerald-500">
                                            <span class="text-xs">{{ $zone->delivery ? 'Открыта' : 'Закрыта' }}</span>
                                        </label>
                                    </div>

                                    <div class="flex justify-between items-center mb-2">
                                        <span class="px-2 py-0.5 text-xs font-medium rounded-md bg-{{ $statusColor }}-100 text-{{ $statusColor }}-700">{{ $statusLabel }}</span>
                                        @if($loadStats['total_trucks'] > 0)
                                            <span class="px-2 py-0.5 text-xs font-medium rounded-md bg-blue-100 text-blue-700"><i class="fas fa-truck mr-1"></i>{{ $loadStats['total_trucks'] }} ТС</span>
                                        @endif
                                    </div>

                                    {{-- Слот мини-грида ТС: место резервируем ПОСТОЯННО (min-height),
                                         грид с числами появляется/исчезает БЕЗ изменения высоты карточки. --}}
                                    <div class="mb-2" style="min-height:44px">
                                        @if($loadStats['total_trucks'] > 0)
                                            <div class="grid grid-cols-3 gap-2 text-center text-xs">
                                                <div class="bg-slate-50 rounded p-1">
                                                    <div class="font-bold text-cyan-600">{{ $loadStats['transporting_count'] }}</div>
                                                    <div class="text-gray-500">В пути</div>
                                                </div>
                                                <div class="bg-slate-50 rounded p-1">
                                                    <div class="font-bold text-amber-600">{{ $loadStats['unloading_count'] }}</div>
                                                    <div class="text-gray-500">Разгрузка</div>
                                                </div>
                                                <div class="{{ $loadStats['waiting_count'] > 0 ? 'bg-red-100' : 'bg-slate-50' }} rounded p-1">
                                                    <div class="font-bold {{ $loadStats['waiting_count'] > 0 ? 'text-red-600' : 'text-gray-500' }}">{{ $loadStats['waiting_count'] }}</div>
                                                    <div class="text-gray-500">Ожидание</div>
                                                </div>
                                            </div>
                                        @endif
                                    </div>

                                    <small class="text-gray-500 block mb-2">
                                        <i class="fas fa-gem mr-1"></i>
                                        {{ $zone->rocks->pluck('name_rock')->join(', ') ?: 'Не указаны' }}
                                    </small>

                                    <div class="mt-2">
                                        <div class="flex justify-between text-xs mb-1">
                                            <span class="text-gray-500">Заполнение</span>
                                            <span class="font-medium">{{ number_format($zone->volume, 0) }} / {{ number_format($zone->capacity, 0) }} ({{ (int)round($fillPercent) }}%)</span>
                                        </div>
                                        <div class="w-full bg-gray-200 rounded-full h-2.5">
                                            {{-- Ширина = реальный % заполнения (PHP, обновляется при Livewire-морфе
                                                на refresh-dispatcher-data). Цвет = порода зоны ($barColorClass).
                                                Раньше был хардкод x-data="{ fillPercent: 75 }" → у всех зон 75% + amber
                                                (75 попадает в диапазон 40-80), и Alpine-стейт не переинициализируется
                                                при real-time refresh → ползунок «висел» на 75% всю смену. --}}
                                            <div class="h-2.5 rounded-full transition-all duration-300 {{ $barColorClass }}" style="width: {{ (int)round($fillPercent) }}%"></div>

                                        </div>
                                    </div>

                                    {{-- Слот кнопки «Перенаправить ТС»: место резервируем ПОСТОЯННО,
                                         кнопка появляется при перегрузке без сдвига высоты карточки. --}}
                                    <div class="mt-4" style="min-height:36px">
                                        @if($isOverloaded && $loadStats['waiting_count'] > 0)
                                            <button wire:click="redirectFromZone({{ $zone->id }})" wire:target="redirectFromZone({{ $zone->id }})" wire:loading.attr="disabled" class="relative whitespace-nowrap w-full px-4 py-2 bg-amber-500 text-white rounded-md text-xs font-semibold uppercase hover:bg-amber-600 min-w-[110px] inline-flex items-center justify-center">
                                                <span wire:target="redirectFromZone({{ $zone->id }})" wire:loading.class="invisible"><i class="whitespace-nowrap fas fa-route mr-1"></i> Перенаправить ТС</span>
                                                <div wire:target="redirectFromZone({{ $zone->id }})" wire:loading class="absolute top-1/2 left-1/2 -translate-x-1/2 -translate-y-1/2">
                                                    <svg class="animate-spin h-4 w-4 text-white" xmlns="http://www.w3.org/2000/svg" fill="none" viewBox="0 0 24 24">
                                                        <circle class="opacity-25" cx="12" cy="12" r="10" stroke="currentColor" stroke-width="4"></circle>
                                                        <path class="opacity-75" fill="currentColor" d="M4 12a8 8 0 018-8V0C5.373 0 0 5.373 0 12h4zm2 5.291A7.962 7.962 0 014 12H0c0 3.042 1.135 5.824 3 7.938l3-2.647z"></path>
                                                    </svg>
                                                </div>
                                            </button>
                                        @endif
                                    </div>
                                </div>
                            @endforeach
                        </div>
                    </section>
                @endforeach
            </div>
        </div>
