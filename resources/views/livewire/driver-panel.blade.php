<div class="min-h-screen flex flex-col bg-slate-50" x-data="{ tab: 'route' }">
    <!-- ТЕМНАЯ ШАПКА С ВЫБОРОМ ГРУЗОВИКА (Адаптивная) -->
    <header class="bg-slate-900 text-white shadow-lg mb-4 rounded-xl">
        <div class="px-4 py-3 flex flex-col lg:flex-row lg:items-center justify-between gap-3 lg:gap-4">
            <h1 class="text-lg font-bold uppercase tracking-wider whitespace-nowrap">Панель водителя</h1> 
            
            <!-- ПРАВЫЙ БЛОК: Обновить, Пользователь, Выход -->
            <div class="w-full lg:w-auto lg:ml-auto flex flex-wrap items-center justify-between lg:justify-end gap-2 sm:gap-4">
                {{-- AI Алерты водителя: только «Аномалии рейса» (truck_anomaly) по своим
                    самосвалам. Кнопка всегда в DOM (зарезервированное место) — цвет/точка
                    условно, чтобы при появлении/исчезновении алертов соседние элементы
                    (селектор самосвала, кнопки) не смещались. --}}
                @php $newAlertsCount = $this->new_alerts_count; @endphp
                <div x-data="{ showAlerts: false }" class="relative">
                    <button @click="showAlerts = !showAlerts"
                            class="relative flex items-center gap-1.5 px-3 py-2 {{ $newAlertsCount > 0 ? 'bg-red-600 hover:bg-red-700' : 'bg-slate-700 hover:bg-slate-600' }} text-white rounded-md text-xs font-semibold uppercase transition">
                        <i class="fas fa-bell"></i>
                        <span class="min-w-[1ch] text-center inline-flex justify-center tabular-nums">{{ $newAlertsCount }}</span>
                        @if($newAlertsCount > 0)
                            <span class="absolute -top-1 -right-1 w-3 h-3 bg-amber-400 rounded-full animate-pulse"></span>
                        @endif
                    </button>

                    {{-- Выпадающий список алертов водителя (без фильтров — только свои аномалии рейса) --}}
                    <div x-show="showAlerts" x-cloak x-transition
                        @click.outside="showAlerts = false"
                        class="absolute left-0 lg:left-auto lg:right-0 top-full mt-1 min-w-[290px] sm:min-w-[320px] max-w-[480px] w-[calc(100vw-2rem)] bg-white rounded-xl shadow-2xl border border-gray-200 z-50 max-h-[85vh] overflow-y-auto">

                        <div class="sticky top-0 bg-slate-800 text-white px-4 py-2.5 flex justify-between items-center rounded-t-xl z-20">
                            <div class="flex items-center gap-2">
                                <i class="fas fa-bell text-amber-400"></i>
                                <span class="font-semibold text-sm uppercase">Аномалии рейса</span>
                                @if($newAlertsCount > 0)
                                    <span class="px-2 py-0.5 bg-red-500 text-white text-xs font-bold rounded-full">{{ $newAlertsCount }} новых</span>
                                @endif
                            </div>
                            <button wire:click="acknowledgeAllAlerts"
                                    wire:target="acknowledgeAllAlerts" wire:loading.attr="disabled"
                                    class="relative inline-flex items-center justify-center text-xs text-emerald-400 hover:text-emerald-300 disabled:opacity-50 whitespace-nowrap min-w-[110px]">
                                <span wire:target="acknowledgeAllAlerts" wire:loading.class="invisible">Подтвердить все</span>
                                <div wire:target="acknowledgeAllAlerts" wire:loading class="absolute top-1/2 left-1/2 -translate-x-1/2 -translate-y-1/2">
                                    <svg class="animate-spin h-3 w-3 text-emerald-400" xmlns="http://www.w3.org/2000/svg" fill="none" viewBox="0 0 24 24">
                                        <circle class="opacity-25" cx="12" cy="12" r="10" stroke="currentColor" stroke-width="4"></circle>
                                        <path class="opacity-75" fill="currentColor" d="M4 12a8 8 0 018-8V0C5.373 0 0 5.373 0 12h4zm2 5.291A7.962 7.962 0 014 12H0c0 3.042 1.135 5.824 3 7.938l3-2.647z"></path>
                                    </svg>
                                </div>
                            </button>
                        </div>

                        <div class="divide-y divide-gray-100">
                            @php $alerts = $this->recent_alerts; @endphp
                            @foreach($alerts as $alert)
                                @include('components.ai-alert-card', ['alert' => $alert])
                            @endforeach
                            @if($alerts->isEmpty())
                                <div class="p-8 text-center text-gray-400 text-sm">
                                    <i class="fas fa-check-circle text-3xl text-emerald-400 mb-2"></i>
                                    <p>Нет активных уведомлений</p>
                                    <p class="text-xs mt-1">Аномалий времени рейса не обнаружено</p>
                                </div>
                            @endif
                        </div>
                    </div>
                </div>

                <!-- Селект и Кнопка (группируем, чтобы не разрывались) -->
                <div class="flex items-center gap-2 w-full sm:w-auto sm:flex-1 lg:flex-initial min-w-[240px] order-3 sm:order-none">
                    <select wire:model.live="selectedTruckId" class="bg-slate-800 border-slate-700 text-white focus:border-emerald-500 focus:ring-emerald-500 rounded-md shadow-sm py-2 pl-3 pr-8 text-sm flex-1 min-w-0">
                        <option value="">-- Выберите грузовик --</option>
                        @foreach($trucks as $t)
                            <option value="{{ $t['id'] }}" {{ $t['id'] == $selectedTruckId ? 'selected' : '' }}>
                                {{ $t['number'] }}
                                @if($t['is_mine'] && $t['is_breakdown'])
                                    (на ремонте)
                                @elseif(!$t['is_free'] && !$t['is_mine'])
                                    ({{ $t['driver_name'] ?? 'занят' }})
                                @endif
                            </option>
                        @endforeach
                    </select>
                    
                    <button wire:click="selectTruck" wire:target="selectTruck" wire:loading.attr="disabled" class="relative inline-flex items-center justify-center px-4 py-2 bg-emerald-600 border border-transparent rounded-md font-semibold text-xs text-white uppercase tracking-widest hover:bg-emerald-700 active:bg-emerald-900 transition ease-in-out duration-150 whitespace-nowrap min-w-[110px]">
                        <span wire:target="selectTruck" wire:loading.class="invisible">Выбрать</span>
                        <div wire:target="selectTruck" wire:loading class="absolute top-1/2 left-1/2 -translate-x-1/2 -translate-y-1/2">
                            <svg class="animate-spin h-4 w-4 text-white" xmlns="http://www.w3.org/2000/svg" fill="none" viewBox="0 0 24 24">
                                <circle class="opacity-25" cx="12" cy="12" r="10" stroke="currentColor" stroke-width="4"></circle>
                                <path class="opacity-75" fill="currentColor" d="M4 12a8 8 0 018-8V0C5.373 0 0 5.373 0 12h4zm2 5.291A7.962 7.962 0 014 12H0c0 3.042 1.135 5.824 3 7.938l3-2.647z"></path>
                            </svg>
                        </div>
                    </button>
                </div>

                <!-- Информация о пользователе и кнопка Выход -->
                <div class="flex items-center gap-4 ml-auto sm:ml-0">
                    <!-- Информация о пользователе (скрывается на малых экранах) -->
                    <div class="text-right text-sm hidden md:block whitespace-nowrap">
                        <p class="text-gray-400">{{ Auth::user()->name }}</p>
                        @php $currentShift = app(\App\Services\ShiftService::class)->getCurrentShift(); @endphp
                        @if(is_array($currentShift))
                            <p class="font-bold text-white">Смена {{ $currentShift['shift_id'] }} ({{ $currentShift['shift_type'] === 'day' ? 'День' : 'Ночь' }})</p>
                        @else
                            <p class="font-bold text-red-400">Смена не определена</p>
                        @endif
                    </div>

                    <!-- Кнопка выхода -->
                    <form action="{{ route('logout') }}" method="POST">
                        @csrf
                        <button type="submit" class="bg-red-500 hover:bg-red-600 text-white px-4 py-2 rounded-md text-xs font-semibold uppercase tracking-wider transition whitespace-nowrap">
                            Выйти
                        </button>
                    </form>
                </div>
            </div>
        </div>
    </header>
<div wire:loading.delay class="fixed top-0 left-0 right-0 z-[99999] h-1 bg-blue-600 animate-pulse"></div>
    @if($truck)
    <!-- Навигация (Tabs) - Только иконки на мобильных -->
    <nav class="bg-white border-b shadow-sm sticky top-0 z-10">
        <div class="max-w-7xl mx-auto px-2 sm:px-4 flex overflow-x-auto gap-1 sm:gap-2 py-2 justify-around sm:justify-start">
            <button @click="tab='route'" :class="tab === 'route' ? 'bg-emerald-600 text-white shadow-sm' : 'text-gray-600 hover:bg-gray-100'" class="px-3 sm:px-4 py-2 rounded-lg text-sm font-medium whitespace-nowrap transition-all flex items-center gap-1.5">
                <span>🚛</span> <span class="hidden sm:inline">Маршрут</span>
            </button>
            <button @click="tab='fuel'" :class="tab === 'fuel' ? 'bg-emerald-600 text-white shadow-sm' : 'text-gray-600 hover:bg-gray-100'" class="px-3 sm:px-4 py-2 rounded-lg text-sm font-medium whitespace-nowrap transition-all flex items-center gap-1.5">
                <span>⛽</span> <span class="hidden sm:inline">Топливо</span>
            </button>
            <button @click="tab='restrictions'" :class="tab === 'restrictions' ? 'bg-emerald-600 text-white shadow-sm' : 'text-gray-600 hover:bg-gray-100'" class="px-3 sm:px-4 py-2 rounded-lg text-sm font-medium whitespace-nowrap transition-all flex items-center gap-1.5">
                <span>🚫</span> <span class="hidden sm:inline">Ограничения</span>
            </button>
            <button @click="tab='service'" :class="tab === 'service' ? 'bg-emerald-600 text-white shadow-sm' : 'text-gray-600 hover:bg-gray-100'" class="px-3 sm:px-4 py-2 rounded-lg text-sm font-medium whitespace-nowrap transition-all flex items-center gap-1.5 relative">
                <span>🔧</span> <span class="hidden sm:inline">Обслуживание</span>
                @if(count($pendingServiceTasks) > 0)
                    <span class="absolute top-1 right-1 sm:static sm:ml-2 bg-red-500 text-white text-[10px] font-bold rounded-full min-w-[18px] h-[18px] sm:min-w-[20px] sm:h-5 flex items-center justify-center px-1">{{ count($pendingServiceTasks) }}</span>
                @endif
            </button>
            <button @click="tab='stats'" :class="tab === 'stats' ? 'bg-emerald-600 text-white shadow-sm' : 'text-gray-600 hover:bg-gray-100'" class="px-3 sm:px-4 py-2 rounded-lg text-sm font-medium whitespace-nowrap transition-all flex items-center gap-1.5">
                <span>📊</span> <span class="hidden sm:inline">Статистика</span>
            </button>
            <button @click="tab='requests'" :class="tab === 'requests' ? 'bg-emerald-600 text-white shadow-sm' : 'text-gray-600 hover:bg-gray-100'" class="px-3 sm:px-4 py-2 rounded-lg text-sm font-medium whitespace-nowrap transition-all flex items-center gap-1.5">
                <span>📝</span> <span class="hidden sm:inline">Заявки</span>
            </button>
        </div>
    </nav>

    <!-- Основной контент -->
    <main class="flex-1 max-w-7xl mx-auto w-full px-3 sm:px-4 py-4 sm:py-6">
        
        <!-- ВКЛАДКА: МАРШРУТ -->
        <div x-show="tab === 'route'" x-cloak class="space-y-4 sm:space-y-6">
            <!-- Заголовок и статус -->
            <div class="flex items-center gap-2 sm:gap-4">
                <h2 class="text-base sm:text-lg font-bold text-gray-800 uppercase tracking-wider">Маршрут</h2>
                <span class="px-2 sm:px-3 py-1 text-xs sm:text-sm font-semibold rounded-md bg-{{ $statusColor }}-100 text-{{ $statusColor }}-700 border border-{{ $statusColor }}-300 min-w-[140px] text-center inline-flex justify-center tabular-nums">{{ $statusLabel }}</span>
                @if($this->is_berm_assigned)
                    <span class="px-2 sm:px-3 py-1 text-xs sm:text-sm font-bold rounded-md bg-amber-500 text-white border border-amber-600 flex items-center gap-1.5">
                        <i class="fas fa-mountain"></i> Обваловка
                    </span>
                @endif
            </div>

            {{-- Баннер «Обваловка» — привлекает внимание, если рейс на обваловку --}}
            @if($this->is_berm_assigned && $currentTrip)
                <div class="bg-amber-50 border-l-4 border-amber-500 p-3 sm:p-4 rounded-md flex items-start gap-3">
                    <i class="fas fa-mountain text-amber-600 text-xl mt-0.5"></i>
                    <div class="flex-1">
                        <p class="font-bold text-amber-800 text-sm sm:text-base">Рейс на обваловку зоны</p>
                        <p class="text-amber-700 text-xs sm:text-sm mt-0.5">
                            Зона «{{ $currentTrip->zone?->name_zone ?? '—' }}» требует отсыпки предохранительного вала.
                            Выгружайте горную массу в указанную зону — это повышает безопасность ведения работ.
                        </p>
                    </div>
                </div>
            @endif

            {{-- Предупреждение по топливу --}}
            @php $fuelStats = $this->getFuelStatsProperty(); @endphp
            @if(($fuelStats['fuel_low_warning'] ?? false) && $truck->status !== 'fueling')
                <div class="bg-red-50 border-l-4 border-red-500 p-3 sm:p-4 rounded-md flex items-start gap-3">
                    <i class="fas fa-gas-pump text-red-600 text-xl mt-0.5 animate-pulse"></i>
                    <div class="flex-1">
                        <p class="font-bold text-red-800 text-sm sm:text-base">Низкий уровень топлива — {{ round($fuelStats['fuel_percent']) }}%</p>
                        <p class="text-red-700 text-xs sm:text-sm mt-0.5">
                            Осталось ≈ {{ $fuelStats['estimated_trips'] }} рейсов. После текущего рейса запросите заправку.
                        </p>
                    </div>
                </div>
            @endif

            <!-- Информация о маршруте -->
            <div class="bg-white rounded-xl border shadow-sm p-4 sm:p-6" wire:key="route-info-{{ $currentTrip?->id ?? 'none' }}">
                @if($currentTrip)
                <div class="flex items-center justify-center sm:justify-start flex-wrap gap-2 sm:gap-4 mb-6">
                    <div class="text-center p-2 sm:p-3 bg-slate-50 rounded-lg border border-slate-200 flex-1 min-w-[80px] sm:min-w-[120px]">
                        <p class="text-[10px] sm:text-xs text-gray-500 uppercase font-semibold mb-1">Забой</p>
                        <p class="text-sm sm:text-lg font-bold text-gray-800 truncate">{{ $currentTrip->miner->name_miner ?? '-' }}</p>
                    </div>
                    <div class="text-gray-400 text-lg sm:text-2xl">→</div>
                    <div class="text-center p-2 sm:p-3 bg-slate-50 rounded-lg border border-slate-200 flex-1 min-w-[80px] sm:min-w-[120px]">
                        <p class="text-[10px] sm:text-xs text-gray-500 uppercase font-semibold mb-1">Перегрузка</p>
                        <p class="text-sm sm:text-lg font-bold text-gray-800 truncate">{{ $currentTrip->dump->name_dump ?? '-' }}</p>
                    </div>
                    <div class="text-gray-400 text-lg sm:text-2xl">→</div>
                    <div class="text-center p-2 sm:p-3 bg-slate-50 rounded-lg border border-slate-200 flex-1 min-w-[80px] sm:min-w-[120px]">
                        <p class="text-[10px] sm:text-xs text-gray-500 uppercase font-semibold mb-1">Зона</p>
                        @if($currentTrip->zone)
                            <p class="text-sm sm:text-lg font-bold text-emerald-600 truncate">{{ $currentTrip->zone->name_zone }}</p>
                        @else
                            <p class="text-sm sm:text-lg font-bold text-amber-500">Не назначена</p>
                        @endif
                    </div>
                    <div class="text-gray-400 text-lg sm:text-2xl">→</div>
                    <div class="text-center p-2 sm:p-3 bg-slate-50 rounded-lg border border-slate-200 flex-1 min-w-[80px] sm:min-w-[120px]">
                        <p class="text-[10px] sm:text-xs text-gray-500 uppercase font-semibold mb-1">Порода</p>
                        @php
                            // Порода берётся из trip (rock_id устанавливается ВСЕГДА —
                            // и при обычном маршруте, и при обваловке).
                            // Раньше была проверка $isLoaded которая ломалась после enum cast
                            // (in_array с enum всегда false) → порода не показывалась при обваловке.
                            $rock = $currentTrip->rock_id ? $currentTrip->rock : $currentTrip->miningOrder?->rock;
                        @endphp
                        <p class="text-sm sm:text-lg font-bold text-gray-800 truncate">{{ $rock?->name_rock ?? '-' }}</p>
                    </div>
                </div>

                <div class="grid grid-cols-1 sm:grid-cols-3 gap-3 sm:gap-4 pt-4 border-t">
                    <div>
                        <p class="text-[10px] sm:text-xs text-gray-500 uppercase font-semibold">Расстояние (гружёное)</p>
                        <p class="text-base sm:text-xl font-bold text-gray-800">{{ $currentTrip->miningOrder?->distance_km ?? $currentTrip->distance_km ?? '-' }} км</p>
                    </div>
                    <div>
                        <p class="text-[10px] sm:text-xs text-gray-500 uppercase font-semibold">Холостой пробег</p>
                        @php
                            // empty_run_km может быть null (нет данных), числом > 0, или 0.
                            // - null = "нет данных" (отстой/нет записи в distances) — серый
                            // - 0 = почти невозможно (даже на том же отвалe нужно ехать до забоя)
                            // - > 0 = реальное расстояние — янтарный
                            $emptyRunNull = $emptyRunKm === null;
                            $emptyRunZero = $emptyRunKm === 0;
                            $emptyRunClass = $emptyRunNull ? 'text-slate-400'
                                : ($emptyRunZero ? 'text-emerald-600'
                                : 'text-amber-600');
                            $emptyRunText = $emptyRunNull
                                ? 'Нет данных'
                                : ($emptyRunZero ? '0 км' : $emptyRunKm . ' км');
                            $emptyRunNote = $emptyRunNull
                                ? 'отстой или нет записи'
                                : 'от пред. разгрузки до забоя';
                        @endphp
                        <p class="text-base sm:text-xl font-bold {{ $emptyRunClass }}">{{ $emptyRunText }}</p>
                        <p class="text-[10px] text-gray-400">{{ $emptyRunNote }}</p>
                    </div>
                    <div>
                        <p class="text-[10px] sm:text-xs text-gray-500 uppercase font-semibold">Время рейса</p>
                        <p class="text-base sm:text-xl font-bold text-gray-800 timer-display" id="trip-time"
                           data-started="{{ $tripStartedAt ?? '' }}"
                           data-pause-started="{{ $pauseStartedAt ?? '' }}"
                           data-pause-type="{{ $pauseType ?? '' }}"
                           data-total-pause="{{ $totalPauseSeconds }}"
                           data-truck-status="{{ $truck->status?->value }}">-</p>
                    </div>
                    <div>
                        <p class="text-[10px] sm:text-xs text-gray-500 uppercase font-semibold">Объём</p>
                        <p class="text-base sm:text-xl font-bold text-gray-800">{{ $currentTrip->load_volume ?? $truck->load_capacity ?? '-' }} т</p>
                    </div>
                </div>
                @else
                <div class="text-center py-8 text-gray-500">
                    <p class="text-base sm:text-lg">Нет активного маршрута</p>
                </div>
                @endif
            </div>

            <!-- Управление статусами -->
            <div class="bg-white rounded-xl border shadow-sm p-4 sm:p-6" data-truck-status="{{ $truck->status?->value }}">
                @php $status = $truck->status; @endphp

                {{-- Плашка автопоиска --}}
                @if($isSearchingRoute)
                    <div class="bg-amber-50 border-l-4 border-amber-500 text-amber-700 p-4 mb-4 rounded flex justify-between items-center">
                        <span class="text-sm font-medium">
                            <i class="fas fa-sync-alt fa-spin mr-2"></i>
                            Идет ожидание доступного маршрута...
                        </span>
                        <button wire:click="stopSearchingRoute" class="bg-red-500 hover:bg-red-600 text-white px-3 py-1 rounded text-xs font-bold uppercase">
                            Отменить
                        </button>
                    </div>
                @endif

                @if($status === TruckStatusEnum::Free)
                    <div wire:key="status-free" class="space-y-3">
                        @if(!$currentTrip)
                            <button wire:click="assignRoute" wire:target="assignRoute" wire:loading.attr="disabled" class="relative w-full inline-flex items-center justify-center px-4 sm:px-6 py-3 sm:py-4 bg-emerald-600 border border-transparent rounded-md font-semibold text-white uppercase tracking-widest hover:bg-emerald-700 transition text-sm sm:text-base whitespace-nowrap min-w-[110px]">
                                <span wire:target="assignRoute" wire:loading.class="invisible">Получить маршрут</span>
                                <div wire:target="assignRoute" wire:loading class="absolute top-1/2 left-1/2 -translate-x-1/2 -translate-y-1/2">
                                    <svg class="animate-spin h-5 w-5 text-white" xmlns="http://www.w3.org/2000/svg" fill="none" viewBox="0 0 24 24">
                                        <circle class="opacity-25" cx="12" cy="12" r="10" stroke="currentColor" stroke-width="4"></circle>
                                        <path class="opacity-75" fill="currentColor" d="M4 12a8 8 0 018-8V0C5.373 0 0 5.373 0 12h4zm2 5.291A7.962 7.962 0 014 12H0c0 3.042 1.135 5.824 3 7.938l3-2.647z"></path>
                                    </svg>
                                </div>
                            </button>
                        @endif
                        {{-- Кнопка запроса обслуживания (подкачка/обтяжка/заявка) --}}
                        <div class="flex flex-col sm:flex-row gap-3">
                            <button wire:click="requestTireInflation" wire:target="requestTireInflation" wire:loading.attr="disabled" class="relative w-full sm:flex-1 px-4 py-2 bg-amber-100 text-amber-700 border border-amber-300 rounded-md font-semibold uppercase hover:bg-amber-200 text-sm transition whitespace-nowrap min-w-[110px]">
                                <span wire:target="requestTireInflation" wire:loading.class="invisible">🔧 Подкачка шин</span>
                                <div wire:target="requestTireInflation" wire:loading class="absolute top-1/2 left-1/2 -translate-x-1/2 -translate-y-1/2">
                                    <svg class="animate-spin h-4 w-4 text-amber-700" xmlns="http://www.w3.org/2000/svg" fill="none" viewBox="0 0 24 24">
                                        <circle class="opacity-25" cx="12" cy="12" r="10" stroke="currentColor" stroke-width="4"></circle>
                                        <path class="opacity-75" fill="currentColor" d="M4 12a8 8 0 018-8V0C5.373 0 0 5.373 0 12h4zm2 5.291A7.962 7.962 0 014 12H0c0 3.042 1.135 5.824 3 7.938l3-2.647z"></path>
                                    </svg>
                                </div>
                            </button>
                            <button wire:click="requestWheelTightening" wire:target="requestWheelTightening" wire:loading.attr="disabled" class="relative w-full sm:flex-1 px-4 py-2 bg-amber-100 text-amber-700 border border-amber-300 rounded-md font-semibold uppercase hover:bg-amber-200 text-sm transition whitespace-nowrap min-w-[110px]">
                                <span wire:target="requestWheelTightening" wire:loading.class="invisible">🔩 Обтяжка колёс</span>
                                <div wire:target="requestWheelTightening" wire:loading class="absolute top-1/2 left-1/2 -translate-x-1/2 -translate-y-1/2">
                                    <svg class="animate-spin h-4 w-4 text-amber-700" xmlns="http://www.w3.org/2000/svg" fill="none" viewBox="0 0 24 24">
                                        <circle class="opacity-25" cx="12" cy="12" r="10" stroke="currentColor" stroke-width="4"></circle>
                                        <path class="opacity-75" fill="currentColor" d="M4 12a8 8 0 018-8V0C5.373 0 0 5.373 0 12h4zm2 5.291A7.962 7.962 0 014 12H0c0 3.042 1.135 5.824 3 7.938l3-2.647z"></path>
                                    </svg>
                                </div>
                            </button>
                        </div>
                    </div>
                @endif

                @if($status === TruckStatusEnum::Completed)
                    <div wire:key="status-completed" class="space-y-3">
                        <div class="p-3 sm:p-4 bg-green-50 border-l-4 border-green-500 text-green-700 rounded text-sm">Рейс завершён. Запросите новый маршрут, уйдите в отстой или запросите обслуживание.</div>
                        <button wire:click="assignRoute" class="w-full px-4 sm:px-6 py-3 bg-emerald-600 text-white rounded-md font-semibold uppercase hover:bg-emerald-700 text-sm sm:text-base">Запросить маршрут</button>
                        <div class="flex flex-col sm:flex-row gap-3">
                            <button wire:click="goToStandby" class="w-full sm:flex-1 px-4 py-2 bg-slate-200 text-slate-700 rounded-md font-semibold uppercase hover:bg-slate-300 text-sm">Отстой</button>
                            <button wire:click="requestTireInflation" wire:target="requestTireInflation" wire:loading.attr="disabled" class="relative w-full sm:flex-1 px-4 py-2 bg-amber-100 text-amber-700 border border-amber-300 rounded-md font-semibold uppercase hover:bg-amber-200 text-sm transition whitespace-nowrap min-w-[110px]">
                                <span wire:target="requestTireInflation" wire:loading.class="invisible">🔧 Подкачка</span>
                                <div wire:target="requestTireInflation" wire:loading class="absolute top-1/2 left-1/2 -translate-x-1/2 -translate-y-1/2">
                                    <svg class="animate-spin h-4 w-4 text-amber-700" xmlns="http://www.w3.org/2000/svg" fill="none" viewBox="0 0 24 24">
                                        <circle class="opacity-25" cx="12" cy="12" r="10" stroke="currentColor" stroke-width="4"></circle>
                                        <path class="opacity-75" fill="currentColor" d="M4 12a8 8 0 018-8V0C5.373 0 0 5.373 0 12h4zm2 5.291A7.962 7.962 0 014 12H0c0 3.042 1.135 5.824 3 7.938l3-2.647z"></path>
                                    </svg>
                                </div>
                            </button>
                            <button wire:click="requestWheelTightening" wire:target="requestWheelTightening" wire:loading.attr="disabled" class="relative w-full sm:flex-1 px-4 py-2 bg-amber-100 text-amber-700 border border-amber-300 rounded-md font-semibold uppercase hover:bg-amber-200 text-sm transition whitespace-nowrap min-w-[110px]">
                                <span wire:target="requestWheelTightening" wire:loading.class="invisible">🔩 Обтяжка</span>
                                <div wire:target="requestWheelTightening" wire:loading class="absolute top-1/2 left-1/2 -translate-x-1/2 -translate-y-1/2">
                                    <svg class="animate-spin h-4 w-4 text-amber-700" xmlns="http://www.w3.org/2000/svg" fill="none" viewBox="0 0 24 24">
                                        <circle class="opacity-25" cx="12" cy="12" r="10" stroke="currentColor" stroke-width="4"></circle>
                                        <path class="opacity-75" fill="currentColor" d="M4 12a8 8 0 018-8V0C5.373 0 0 5.373 0 12h4zm2 5.291A7.962 7.962 0 014 12H0c0 3.042 1.135 5.824 3 7.938l3-2.647z"></path>
                                    </svg>
                                </div>
                            </button>
                        </div>
                    </div>
                @endif

                @if($status === TruckStatusEnum::ToMiner)
                    <div wire:key="status-to_miner" class="space-y-3">
                        <button wire:click="startLoading" class="w-full px-4 sm:px-6 py-3 bg-emerald-600 text-white rounded-md font-semibold uppercase hover:bg-emerald-700 text-sm sm:text-base">Прибыл на погрузку</button>
                        <div class="flex flex-col sm:flex-row gap-3">
                            <button wire:click="openDelayModal" class="w-full sm:flex-1 px-4 py-2 bg-slate-200 text-slate-700 rounded-md font-semibold uppercase hover:bg-slate-300 text-sm">Задержка</button>
                            <button wire:click="reportBreakdown" wire:confirm="Сообщить о поломке?" class="w-full sm:flex-1 px-4 py-2 bg-red-100 text-red-700 border border-red-300 rounded-md font-semibold uppercase hover:bg-red-200 text-sm">Поломка</button>
                        </div>
                    </div>
                @endif

                @if($status === TruckStatusEnum::Loading)
                    <div wire:key="status-loading" class="space-y-3">
                        <div class="p-3 sm:p-4 bg-amber-50 border-l-4 border-amber-500 text-amber-700 rounded text-center font-semibold text-sm">Ожидание завершения погрузки...</div>
                        <div class="flex flex-col sm:flex-row gap-3">
                            <button wire:click="openDelayModal" class="w-full sm:flex-1 px-4 py-2 bg-slate-200 text-slate-700 rounded-md font-semibold uppercase hover:bg-slate-300 text-sm">Задержка</button>
                            <button wire:click="reportBreakdown" wire:confirm="Сообщить о поломке?" class="w-full sm:flex-1 px-4 py-2 bg-red-100 text-red-700 border border-red-300 rounded-md font-semibold uppercase hover:bg-red-200 text-sm">Поломка</button>
                        </div>
                    </div>
                @endif

                @if($status === TruckStatusEnum::WaitingUnloading)
                    <div wire:key="status-waiting_unloading" class="space-y-3">
                        <div class="p-3 sm:p-4 bg-amber-50 border-l-4 border-amber-500 text-amber-700 rounded text-center font-semibold text-sm">Ожидание назначения зоны разгрузки</div>
                        <button wire:click="reportBreakdown" wire:confirm="Сообщить о поломке?" class="w-full px-4 py-2 bg-red-100 text-red-700 border border-red-300 rounded-md font-semibold uppercase hover:bg-red-200 text-sm">Поломка</button>
                    </div>
                @endif

                @if($status === TruckStatusEnum::Transporting)
                    <div wire:key="status-transporting" class="space-y-3">
                        <button wire:click="startUnloading" class="w-full px-4 sm:px-6 py-3 bg-emerald-600 text-white rounded-md font-semibold uppercase hover:bg-emerald-700 text-sm sm:text-base">Прибыл на выгрузку</button>
                        <div class="flex flex-col sm:flex-row gap-3">
                            <button wire:click="openDelayModal" class="w-full sm:flex-1 px-4 py-2 bg-slate-200 text-slate-700 rounded-md font-semibold uppercase hover:bg-slate-300 text-sm">Задержка</button>
                            <button wire:click="reportBreakdown" wire:confirm="Сообщить о поломке?" class="w-full sm:flex-1 px-4 py-2 bg-red-100 text-red-700 border border-red-300 rounded-md font-semibold uppercase hover:bg-red-200 text-sm">Поломка</button>
                        </div>
                    </div>
                @endif

                @if($status === TruckStatusEnum::Unloading)
                    <div wire:key="status-unloading" class="space-y-3">
                        <button wire:click="completeTrip" class="w-full px-4 sm:px-6 py-3 bg-emerald-600 text-white rounded-md font-semibold uppercase hover:bg-emerald-700 text-sm sm:text-base">Завершить рейс</button>
                        <button wire:click="openZoneModal" class="w-full px-4 sm:px-6 py-3 bg-slate-200 text-slate-700 rounded-md font-semibold uppercase hover:bg-slate-300 text-sm sm:text-base">Сменить зону</button>
                    </div>
                @endif

                @if($status === TruckStatusEnum::Delayed)
                    <div wire:key="status-delayed" class="space-y-3">
                        <div class="p-3 sm:p-4 bg-amber-50 border-l-4 border-amber-500 text-amber-700 rounded text-sm">Маршрут приостановлен: {{ \App\Models\TripPause::typeLabel($pauseType ?? 'other') }}</div>
                        <button wire:click="resumeFromDelay" class="w-full px-4 sm:px-6 py-3 bg-emerald-600 text-white rounded-md font-semibold uppercase hover:bg-emerald-700 text-sm sm:text-base">Задержка окончена</button>
                        <button wire:click="reportBreakdown" wire:confirm="Сообщить о поломке?" class="w-full px-4 py-2 bg-red-100 text-red-700 border border-red-300 rounded-md font-semibold uppercase hover:bg-red-200 text-sm">Поломка</button>
                    </div>
                @endif

                @if($status === TruckStatusEnum::Breakdown)
                    <div wire:key="status-breakdown" class="space-y-3">
                        <div class="p-3 sm:p-4 bg-red-50 border-l-4 border-red-500 text-red-700 rounded text-sm">Поломка. После ремонта выберите действие.</div>
                        @if($currentTrip)
                            <button wire:click="resolveBreakdownContinue" class="w-full px-4 sm:px-6 py-3 bg-emerald-600 text-white rounded-md font-semibold uppercase hover:bg-emerald-700 text-sm sm:text-base">Продолжить рейс</button>
                            <button wire:click="resolveBreakdownCancel" wire:confirm="Отменить рейс?" class="w-full px-4 py-2 bg-red-100 text-red-700 border border-red-300 rounded-md font-semibold uppercase hover:bg-red-200 text-sm">Отменить рейс</button>
                        @else
                            <button wire:click="resolveBreakdownContinue" class="w-full px-4 sm:px-6 py-3 bg-emerald-600 text-white rounded-md font-semibold uppercase hover:bg-emerald-700 text-sm sm:text-base">Поломка устранена</button>
                        @endif
                    </div>
                @endif

                @if($status === TruckStatusEnum::Service)
                    <div wire:key="status-service" class="space-y-3">
                        <div class="p-3 sm:p-4 bg-amber-50 border-l-4 border-amber-500 text-amber-700 rounded text-center text-sm">
                            <strong>{{ $currentServiceTask['type'] ?? 'Обслуживание' }}</strong>
                            @if(!empty($currentServiceTask['post_name']))<div class="mt-1 text-xs">Пост: {{ $currentServiceTask['post_name'] }}</div>@endif
                            <div class="text-lg font-bold text-amber-600 mt-1" id="service-timer"
                                 data-service-started="{{ $currentServiceTask['started_at_raw'] ?? '' }}">-</div>
                        </div>
                        <button wire:click="completeService" class="w-full px-4 sm:px-6 py-3 bg-emerald-600 text-white rounded-md font-semibold uppercase hover:bg-emerald-700 text-sm sm:text-base">Завершить обслуживание</button>
                    </div>
                @endif

                @if($status === TruckStatusEnum::Fueling)
                    <div wire:key="status-fueling" class="space-y-3">
                        <div class="p-3 sm:p-4 bg-blue-50 border-l-4 border-blue-500 text-blue-700 rounded text-center text-sm">
                            <strong>Заправка</strong>
                            @if(!empty($currentServiceTask['post_name']))<div class="mt-1 text-xs">Пост: {{ $currentServiceTask['post_name'] }}</div>@endif
                            <div class="text-lg font-bold text-blue-600 mt-1" id="service-timer"
                                 data-service-started="{{ $currentServiceTask['started_at_raw'] ?? '' }}">-</div>
                        </div>
                        <button wire:click="completeService" class="w-full px-4 sm:px-6 py-3 bg-emerald-600 text-white rounded-md font-semibold uppercase hover:bg-emerald-700 text-sm sm:text-base">Завершить заправку</button>
                    </div>
                @endif

                @if($status === TruckStatusEnum::Maintenance)
                    <div wire:key="status-maintenance" class="space-y-3">
                        <div class="p-3 sm:p-4 bg-amber-50 border-l-4 border-amber-500 text-amber-700 rounded text-center text-sm">
                            <strong>{{ $currentServiceTask['type'] ?? 'Техническое обслуживание' }}</strong>
                            @if(!empty($currentServiceTask['post_name']))<div class="mt-1 text-xs">Пост: {{ $currentServiceTask['post_name'] }}</div>@endif
                            <div class="text-lg font-bold text-amber-600 mt-1" id="service-timer"
                                 data-service-started="{{ $currentServiceTask['started_at_raw'] ?? '' }}">-</div>
                            @if(!empty($currentServiceTask['duration']))<div class="text-xs text-gray-500 mt-1">Норма: {{ $currentServiceTask['duration'] }} мин</div>@endif
                        </div>
                        <button wire:click="completeService" class="w-full px-4 sm:px-6 py-3 bg-emerald-600 text-white rounded-md font-semibold uppercase hover:bg-emerald-700 text-sm sm:text-base">Завершить ТО</button>
                    </div>
                @endif
            </div>

            <!-- Запланированные ТО -->
            @if(count($plannedShiftServices) > 0)
            <div class="bg-white rounded-xl border border-amber-300 shadow-sm p-4 sm:p-6">
                <h3 class="font-bold text-gray-800 uppercase tracking-wider mb-4 flex items-center gap-2 text-sm sm:text-base">
                    <span class="w-3 h-3 bg-amber-500 rounded-full"></span> Запланировано ТО
                </h3>
                <div class="overflow-x-auto">
                    <table class="w-full text-sm">
                        <thead class="bg-slate-50 border-b">
                            <tr>
                                <th class="text-left p-2 font-semibold text-gray-600">Тип</th>
                                <th class="text-left p-2 font-semibold text-gray-600">Позиция</th>
                                <th class="text-left p-2 font-semibold text-gray-600">Время</th>
                                <th class="text-left p-2 font-semibold text-gray-600">Статус</th>
                            </tr>
                        </thead>
                        <tbody>
                            <tr class="border-b bg-green-50">
                                <td class="p-2 font-medium">Подкачка шин</td>
                                <td class="p-2"><span class="px-2 py-0.5 text-xs font-medium rounded-md bg-green-600 text-white">В работе</span></td>
                                <td class="p-2 text-gray-500">0 мин</td>
                                <td class="p-2 text-green-600 font-medium">Выполняется</td>
                            </tr>
                        </tbody>
                    </table>
                </div>
            </div>
            @endif
        </div> <!-- Конец вкладки Маршрут -->

        <!-- ВКЛАДКА: ТОПЛИВО -->
        <div x-show="tab === 'fuel'" x-cloak class="space-y-4 sm:space-y-6">
            <div class="bg-white rounded-xl border shadow-sm p-4 sm:p-6">
                <h3 class="font-bold text-gray-800 uppercase tracking-wider mb-4 text-sm sm:text-base">Топливо</h3>
                
                @if(isset($this->fuelStats['fuel_percent']) && is_numeric($this->fuelStats['fuel_percent'])) 
                    <div class="mb-6">
                        <div class="flex justify-between mb-1">
                            <span class="text-sm font-medium text-gray-700">Уровень топлива</span>
                            <span class="text-sm font-medium text-gray-700">{{ round($this->fuelStats['fuel_percent']) }}%</span>
                        </div>
                        <div class="w-full bg-gray-200 rounded-full h-4">
                            <div class="bg-emerald-500 h-4 rounded-full" style="width: {{ round($this->fuelStats['fuel_percent']) }}%"></div>
                        </div>
                    </div>
                @endif

                <div class="grid grid-cols-1 sm:grid-cols-2 gap-4 mb-6">
                    <div class="p-3 bg-slate-50 rounded-lg border border-slate-200">
                        <p class="text-[10px] sm:text-xs text-gray-500 uppercase font-semibold mb-1">Текущий остаток</p>
                        <p class="text-base sm:text-lg font-bold text-gray-800">{{ $truck->fuel_level }} л / {{ $truck->truckModel->fuel_capacity }} л</p>
                    </div>
                    <div class="p-3 bg-slate-50 rounded-lg border border-slate-200">
                        <p class="text-[10px] sm:text-xs text-gray-500 uppercase font-semibold mb-1">Примерно рейсов</p>
                        <p class="text-base sm:text-lg font-bold text-gray-800">{{ $this->fuelStats['estimated_trips'] ?? 0 }} <span class="text-sm font-normal text-gray-500">(ср. {{ isset($this->fuelStats['avg_distance']) ? round($this->fuelStats['avg_distance'], 1) : '-' }} км)</span></p>
                    </div>
                </div>

                @if($truck->status === TruckStatusEnum::Fueling)
                    <div class="p-3 sm:p-4 bg-blue-50 border-l-4 border-blue-500 text-blue-700 rounded mb-4 text-sm">Обслуживание: Заправка</div>
                    <div class="flex flex-col sm:flex-row items-center gap-3">
                        <input type="number" wire:model.defer="addedFuel" placeholder="Литры" min="1" max="{{ $truck->truckModel->fuel_capacity - $truck->fuel_level }}" class="flex-1 w-full border-gray-300 rounded-md shadow-sm py-2">
                        <button wire:click="updateFuelLevel" class="px-6 py-2 bg-emerald-600 text-white rounded-md font-semibold uppercase hover:bg-emerald-700 w-full sm:w-auto text-sm">Заправлено</button>
                    </div>
                    <p class="text-xs text-gray-500 mt-2">Доступно для заправки: {{ $truck->truckModel->fuel_capacity - $truck->fuel_level }} л</p>
                @else
                    <button wire:click="requestFueling" class="w-full px-4 sm:px-6 py-3 bg-slate-200 text-slate-700 rounded-md font-semibold uppercase hover:bg-slate-300 text-sm sm:text-base">Запросить заправку</button>
                @endif
            </div>
        </div>

        <!-- ВКЛАДКА: ОГРАНИЧЕНИЯ -->
        <div x-show="tab === 'restrictions'" x-cloak class="space-y-4 sm:space-y-6">
            <div class="bg-white rounded-xl border shadow-sm p-4 sm:p-6">
                <h3 class="font-bold text-gray-800 uppercase tracking-wider mb-4 text-sm sm:text-base">Текущая грузоподъемность</h3>
                <div class="flex flex-col sm:flex-row sm:items-center gap-4 mb-6">
                    <div class="flex-1">
                        <p class="text-[10px] sm:text-xs text-gray-500 uppercase font-semibold mb-1">Паспортная</p>
                        <p class="text-base sm:text-lg font-bold text-gray-800">{{ $truck->truckModel->load_capacity }} т</p>
                    </div>
                    <div class="flex-1 flex items-center gap-2">
                        <input type="number" wire:model.defer="newLoadCapacity" min="1" max="{{ $truck->truckModel->load_capacity }}" class="border-gray-300 rounded-md shadow-sm py-2 w-24">
                        <button wire:click="updateLoadCapacity" class="px-4 py-2 bg-emerald-600 text-white rounded-md font-semibold uppercase text-sm hover:bg-emerald-700">Сохранить</button>
                    </div>
                </div>
            </div>
            <div class="bg-white rounded-xl border shadow-sm p-4 sm:p-6">
                <h3 class="font-bold text-gray-800 uppercase tracking-wider mb-4 text-sm sm:text-base">Запрет на перевозку пород</h3>
                <div class="grid grid-cols-2 md:grid-cols-3 gap-3">
                    @foreach($rocks as $rock)
                        <label class="flex items-center gap-2 p-2 border rounded-md cursor-pointer hover:bg-slate-50">
                            <input type="checkbox" wire:click="toggleRockRestriction({{ $rock['id'] }})" @if($truck->restrictions->contains('rock_id', $rock['id'])) checked @endif class="rounded text-emerald-600 focus:ring-emerald-500">
                            <span class="text-sm">{{ $rock['name_rock'] }}</span>
                        </label>
                    @endforeach
                </div>
            </div>
        </div>

        <!-- ВКЛАДКА: ОБСЛУЖИВАНИЕ -->
        <div x-show="tab === 'service'" x-cloak class="space-y-4 sm:space-y-6">
            <div class="bg-white rounded-xl border shadow-sm p-4 sm:p-6">
                <h3 class="font-bold text-gray-800 uppercase tracking-wider mb-4 text-sm sm:text-base">Показатели</h3>
                <div class="grid grid-cols-1 sm:grid-cols-2 gap-4 mb-6">
                    <div class="p-3 bg-slate-50 rounded-lg border border-slate-200">
                        <p class="text-[10px] sm:text-xs text-gray-500 uppercase font-semibold mb-1">Пробег с заправки</p>
                        <p class="text-base sm:text-lg font-bold {{ $serviceStats['mileage_since_fuel'] >= $serviceStats['fueling_threshold'] ? 'text-red-600' : 'text-gray-800' }}">{{ $serviceStats['mileage_since_fuel'] }} / {{ $serviceStats['fueling_threshold'] }} км</p>
                    </div>
                    <div class="p-3 bg-slate-50 rounded-lg border border-slate-200">
                        <p class="text-[10px] sm:text-xs text-gray-500 uppercase font-semibold mb-1">Мото-часы с ТО</p>
                        <p class="text-base sm:text-lg font-bold text-gray-800">{{ $serviceStats['moto_hours_since_to'] }} ч <span class="text-sm font-normal text-gray-500">(след. {{ $serviceStats['next_to_type'] }})</span></p>
                    </div>
                </div>
            </div>

            @if(count($pendingServiceTasks) > 0)
            <div class="bg-white rounded-xl border shadow-sm p-4 sm:p-6">
                <h3 class="font-bold text-gray-800 uppercase tracking-wider mb-4 text-sm sm:text-base">Запланировано</h3>
                <div class="space-y-2">
                    @foreach($pendingServiceTasks as $task)
                        <div class="flex items-center justify-between p-2 border rounded-md">
                            <div class="text-sm">
                                <strong>{{ $task['type'] }}</strong>
                                @if($task['post_name'])<span class="ml-2 px-2 py-0.5 text-xs bg-blue-100 text-blue-700 rounded">{{ $task['post_name'] }}</span>@endif
                                @if($task['queue_position'])<span class="ml-2 px-2 py-0.5 text-xs bg-slate-200 text-slate-700 rounded">Очередь: {{ $task['queue_position'] }}</span>@endif
                            </div>
                            @if(!$task['started_at'])
                                <button wire:click="cancelServiceTask({{ $task['id'] }})" wire:confirm="Отменить заявку?" class="text-red-500 hover:text-red-700 text-xs font-semibold uppercase">Отменить</button>
                            @endif
                        </div>
                    @endforeach
                </div>
            </div>
            @endif
            <div class="bg-white rounded-xl border shadow-sm p-4 sm:p-6">
                <h3 class="font-bold text-gray-800 uppercase tracking-wider mb-4 text-sm sm:text-base">Запросить обслуживание</h3>
                <div class="grid grid-cols-1 sm:grid-cols-3 gap-3">
                    <button wire:click="requestTireInflation" class="px-4 py-3 bg-slate-200 text-slate-700 rounded-md font-semibold uppercase hover:bg-slate-300 text-sm">Подкачка шин</button>
                    <button wire:click="requestWheelTightening" class="px-4 py-3 bg-slate-200 text-slate-700 rounded-md font-semibold uppercase hover:bg-slate-300 text-sm">Обтяжка колёс</button>
                    <button @click="tab='requests'" class="px-4 py-3 bg-slate-200 text-slate-700 rounded-md font-semibold uppercase hover:bg-slate-300 text-center flex items-center justify-center text-sm">Заявки</button>
                </div>
            </div>
        </div>

        <!-- ВКЛАДКА: СТАТИСТИКА -->
        <div x-show="tab === 'stats'" x-cloak class="space-y-4 sm:space-y-6">
            <div class="bg-white rounded-xl border shadow-sm p-4 sm:p-6">
                <h3 class="font-bold text-gray-800 uppercase tracking-wider mb-4 text-sm sm:text-base">Статистика за смену ({{ $stats['shift_name'] ?? '-' }})</h3>
                <div class="grid grid-cols-3 gap-4">
                    <div class="p-3 sm:p-4 bg-emerald-50 rounded-lg border border-emerald-200 text-center">
                        <p class="text-[10px] sm:text-xs text-emerald-600 uppercase font-semibold mb-1">Рейсов</p>
                        <p class="text-xl sm:text-2xl font-bold text-emerald-700">{{ $stats['today_trips'] ?? 0 }}</p>
                    </div>
                    <div class="p-3 sm:p-4 bg-blue-50 rounded-lg border border-blue-200 text-center">
                        <p class="text-[10px] sm:text-xs text-blue-600 uppercase font-semibold mb-1">Объём</p>
                        <p class="text-xl sm:text-2xl font-bold text-blue-700">{{ number_format($stats['today_volume'] ?? 0, 1) }} т</p>
                    </div>
                    <div class="p-3 sm:p-4 bg-purple-50 rounded-lg border border-purple-200 text-center">
                        <p class="text-[10px] sm:text-xs text-purple-600 uppercase font-semibold mb-1">Ср. скорость</p>
                        <p class="text-xl sm:text-2xl font-bold text-purple-700">{{ $stats['avg_speed'] ?? '-' }} <span class="text-xs sm:text-sm">@if($stats['avg_speed']) км/ч @endif</span></p>
                    </div>
                </div>
            </div>

            {{-- Таблица: рейсы по экскаваторам и породам за смену --}}
            @php $tripsByMinerRock = $stats['trips_by_miner_rock'] ?? []; @endphp
            <div class="bg-white rounded-xl border shadow-sm overflow-hidden">
                <div class="p-4 border-b font-bold text-gray-800 uppercase text-sm flex items-center gap-2">
                    <i class="fas fa-route text-blue-500"></i> Рейсы за смену по экскаваторам
                </div>
                <div class="overflow-x-auto">
                    @if(!empty($tripsByMinerRock))
                    <table class="w-full text-sm">
                        <thead class="bg-slate-50 border-b">
                            <tr>
                                <th class="text-left p-3 font-semibold text-gray-600">Экскаватор</th>
                                <th class="text-left p-3 font-semibold text-gray-600">Отвал</th>
                                <th class="text-left p-3 font-semibold text-gray-600">Порода</th>
                                <th class="text-center p-3 font-semibold text-gray-600">Рейсов</th>
                                <th class="text-center p-3 font-semibold text-gray-600">Объём (т)</th>
                            </tr>
                        </thead>
                        <tbody>
                            @foreach($tripsByMinerRock as $row)
                            <tr class="border-b hover:bg-slate-50">
                                <td class="p-3 font-medium text-gray-800">{{ $row['miner'] }}</td>
                                <td class="p-3 text-gray-600">{{ $row['dump'] }}</td>
                                <td class="p-3">
                                    <span class="px-2 py-0.5 text-xs rounded bg-cyan-100 text-cyan-700">{{ $row['rock'] }}</span>
                                </td>
                                <td class="p-3 text-center font-bold text-gray-800">{{ $row['trips'] }}</td>
                                <td class="p-3 text-center text-gray-600">{{ number_format($row['volume'], 1) }}</td>
                            </tr>
                            @endforeach
                        </tbody>
                        <tfoot class="bg-slate-50 border-t-2 border-slate-300">
                            <tr>
                                <td colspan="3" class="p-3 font-bold text-gray-700 text-right">Итого:</td>
                                <td class="p-3 text-center font-bold text-emerald-700">{{ array_sum(array_column($tripsByMinerRock, 'trips')) }}</td>
                                <td class="p-3 text-center font-bold text-blue-700">{{ number_format(array_sum(array_column($tripsByMinerRock, 'volume')), 1) }}</td>
                            </tr>
                        </tfoot>
                    </table>
                    @else
                    <div class="p-8 text-center text-gray-400 text-sm">
                        <i class="fas fa-inbox text-3xl text-gray-300 mb-2"></i>
                        <p>Нет завершённых рейсов за смену</p>
                    </div>
                    @endif
                </div>
            </div>
        </div>

        {{-- Таблица: завершённое обслуживание за смену --}}
        @php $completedServices = $stats['completed_services'] ?? []; @endphp
        @if(!empty($completedServices))
        <div class="bg-white rounded-xl border shadow-sm overflow-hidden">
            <div class="p-4 border-b font-bold text-gray-800 uppercase text-sm flex items-center gap-2">
                <i class="fas fa-tools text-amber-500"></i> Обслуживание за смену
            </div>
            <div class="overflow-x-auto">
                <table class="w-full text-sm">
                    <thead class="bg-slate-50 border-b">
                        <tr>
                            <th class="text-left p-3 font-semibold text-gray-600">Тип</th>
                            <th class="text-center p-3 font-semibold text-gray-600">Начало</th>
                            <th class="text-center p-3 font-semibold text-gray-600">Завершено</th>
                            <th class="text-center p-3 font-semibold text-gray-600">Длительность</th>
                            <th class="text-left p-3 font-semibold text-gray-600">Пост</th>
                        </tr>
                    </thead>
                    <tbody>
                        @foreach($completedServices as $svc)
                        <tr class="border-b hover:bg-slate-50">
                            <td class="p-3 font-medium text-gray-800">{{ $svc['type'] }}</td>
                            <td class="p-3 text-center text-gray-600">{{ $svc['started_at'] }}</td>
                            <td class="p-3 text-center text-gray-600">{{ $svc['completed_at'] }}</td>
                            <td class="p-3 text-center font-bold text-amber-600">{{ $svc['duration_min'] }} мин</td>
                            <td class="p-3 text-gray-600">{{ $svc['post'] }}</td>
                        </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
        </div>
        @endif

        <!-- ВКЛАДКА: Заявки -->
        <div x-show="tab === 'requests'" x-cloak class="space-y-4 sm:space-y-6">
            <!-- Панель фильтрации -->
            <div class="bg-white rounded-xl border shadow-sm p-4 mb-6">
                <div class="grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-5 gap-4">
                    <div>
                        <label class="block text-xs uppercase font-semibold text-gray-500 mb-1">Категория</label>
                        <select wire:model.live="categoryId" class="w-full border-gray-300 rounded-md shadow-sm py-2 text-sm">
                            <option value="current">Текущие</option>
                            <option value="">Все</option>
                            @foreach($categories as $category)
                                <option value="{{ $category->id }}">{{ $category->title }}</option>
                            @endforeach
                        </select>
                    </div>
                    <div>
                        <label class="block text-xs uppercase font-semibold text-gray-500 mb-1">Автор</label>
                        <select wire:model.live="userId" class="w-full border-gray-300 rounded-md shadow-sm py-2 text-sm">
                            <option value="">Все</option>
                            @foreach($users as $user)
                                <option value="{{ $user->id }}">{{ $user->name }}</option>
                            @endforeach
                        </select>
                    </div>
                    <div>
                        <label class="block text-xs uppercase font-semibold text-gray-500 mb-1">Дата</label>
                        <input type="date" wire:model.live="createdAt" class="w-full border-gray-300 rounded-md shadow-sm py-2 text-sm">
                    </div>
                    <div>
                        <label class="block text-xs uppercase font-semibold text-gray-500 mb-1">Фрагмент заявки</label>
                        <input type="text" wire:model.live.debounce.300ms="contentSearch" placeholder="Поиск по тексту..." class="w-full border-gray-300 rounded-md shadow-sm py-2 text-sm">
                    </div>
                </div>
                <div class="flex justify-between items-center mt-4 pt-4 border-t">
                    <h3 class="font-bold text-gray-800 uppercase text-sm">Всего заявок: <span class="text-emerald-600">{{ $ordersCount }}</span></h3>
                    <button wire:click="openCreateOrderModal" class="px-4 py-2 bg-emerald-600 text-white rounded-md font-semibold uppercase text-xs hover:bg-emerald-700">
                        <i class="fas fa-plus mr-1"></i> Создать заявку
                    </button>
                </div>
            </div>

            <!-- Карточки техники с заявками -->
            <div class="grid grid-cols-1 lg:grid-cols-2 gap-4">
                @foreach($mashines as $mashine)
                    @if(count($mashine->sets) != 0 || count($mashine->orders) != 0)
                        <div class="bg-white rounded-xl border shadow-sm overflow-hidden flex flex-col sm:flex-row">
                            
                            <!-- Левая часть: Заявки -->
                            <div class="flex-1 p-4 border-b sm:border-b-0 sm:border-r">
                                <h5 class="font-bold text-gray-800 mb-3">{{ $mashine->label() }}</h5>
                                <div class="space-y-3">
                                    @foreach($mashine->orders as $order)
                                        <div class="bg-slate-50 p-3 rounded-md border border-slate-200">
                                            <small class="text-gray-500 block mb-1">
                                                {{ $order->created_at->translatedFormat('d F Y') }} ({{ $order->created_at->diffForHumans() }})
                                            </small>
                                            <p class="text-sm text-gray-700">{{ $order->content }}</p>
                                            <button wire:click="viewOrder({{ $order->id }})" class="text-xs text-emerald-600 hover:text-emerald-800 mt-2 inline-block font-semibold">
                                                Смотреть подробнее <i class="fas fa-arrow-right ml-1"></i>
                                            </button>
                                        </div>
                                    @endforeach
                                    @if(count($mashine->orders) == 0)
                                        <p class="text-gray-400 text-sm">Нет активных заявок</p>
                                    @endif
                                </div>
                            </div>

                            <!-- Правая часть: Комплектация -->
                            @if(count($mashine->sets) != 0)
                                <div class="sm:w-1/3 p-4 bg-slate-50">
                                    <h6 class="font-bold text-gray-600 uppercase text-xs mb-2">Необходимо укомплектовать:</h6>
                                    <ul class="space-y-1">
                                        @foreach($mashine->sets as $set)
                                            <li class="text-sm text-gray-700 flex items-center gap-2">
                                                <i class="fas fa-circle text-[6px] text-emerald-500"></i> {{ $set->name }}
                                            </li>
                                        @endforeach
                                    </ul>
                                </div>
                            @endif
                            
                        </div>
                    @endif
                @endforeach
            </div>
        </div>

    </main>

    @else
    <main class="flex-1 flex items-center justify-center p-4">
        <div class="text-center py-8 text-gray-500 bg-white rounded-xl border shadow-sm p-8">
            <p class="text-base sm:text-lg">Выберите грузовик для начала работы</p>
        </div>
    </main>
    @endif

    <!-- Модальные окна (Tailwind + JS overlay) -->
    @if($showZoneModal)
    <div wire:key="zone-modal" class="fixed inset-0 z-[9999] flex items-start sm:items-center justify-center bg-black/70 p-4 overflow-y-auto" style="display: flex;">
        <div class="bg-white rounded-xl shadow-2xl w-full max-w-lg max-h-[90vh] overflow-y-auto my-4">
            <div class="p-4 border-b flex justify-between items-center">
                <h5 class="font-bold text-gray-800 uppercase text-sm sm:text-base">Выбор зоны разгрузки</h5>
                <button wire:click="closeZoneModal" class="text-gray-500 hover:text-gray-700 text-2xl leading-none">&times;</button>
            </div>
            <div class="p-4 max-h-[60vh] overflow-y-auto">
                @forelse($availableZones as $zone)
                    <div wire:click="selectZone({{ $zone['id'] }})" class="p-3 mb-2 border rounded-md cursor-pointer hover:bg-slate-50">
                        <strong class="text-gray-800 text-sm">{{ $zone['name'] }}</strong>
                        <small class="block text-gray-500">{{ $zone['dump_name'] }} | Свободно: {{ $zone['available_capacity'] }} м³</small>
                    </div>
                @empty
                    <p class="text-gray-500">Нет доступных зон</p>
                @endforelse
            </div>
        </div>
    </div>
    @endif

    @if($showDelayModal)
    <div wire:key="delay-modal" class="fixed inset-0 z-[9999] flex items-start sm:items-center justify-center bg-black/70 p-4 overflow-y-auto" style="display: flex;">
        <div class="bg-white rounded-xl shadow-2xl w-full max-w-lg max-h-[90vh] overflow-y-auto my-4">
            <div class="p-4 border-b flex justify-between items-center">
                <h5 class="font-bold text-gray-800 uppercase text-sm sm:text-base">Задержка</h5>
                <button wire:click="closeDelayModal" class="text-gray-500 hover:text-gray-700 text-2xl leading-none">&times;</button>
            </div>
            <div class="p-4">
                <div class="mb-4">
                    <label class="block text-xs uppercase font-semibold text-gray-500 mb-1">Причина</label>
                    @php
                        // Опции задержки фильтруются по текущему статусу самосвала:
                        //  • to_miner (движение к забою за погрузкой) — «Очередь на выгрузку» неактуальна
                        //  • transporting (перевозка груза к выгрузке) — «Ожидание погрузки» неактуально
                        $delayOptions = [
                            'traffic'           => 'Пробки',
                            'road_works'        => 'Дорожные работы',
                            'waiting_loading'   => 'Ожидание погрузки',
                            'waiting_unloading' => 'Очередь на выгрузку',
                            'weather'           => 'Погодные условия',
                            'other'             => 'Другое',
                        ];
                        $curStatus  = $truck->status;
                        $statusVal  = $curStatus instanceof \App\Enums\Truck\TruckStatus ? $curStatus->value : $curStatus;
                        if ($statusVal === 'to_miner') {
                            unset($delayOptions['waiting_unloading']);
                        } elseif ($statusVal === 'transporting') {
                            unset($delayOptions['waiting_loading']);
                        }
                    @endphp
                    <select wire:model="delayReason" class="w-full border-gray-300 rounded-md shadow-sm py-2 text-sm">
                        @foreach($delayOptions as $delayValue => $delayLabel)
                            <option value="{{ $delayValue }}">{{ $delayLabel }}</option>
                        @endforeach
                    </select>
                </div>
                <div class="mb-4">
                    <label class="block text-xs uppercase font-semibold text-gray-500 mb-1">Ожидаемое время (мин)</label>
                    <input type="number" wire:model="delayMinutes" min="1" max="120" class="w-full border-gray-300 rounded-md shadow-sm py-2 text-sm">
                </div>
            </div>
            <div class="p-4 border-t flex flex-col sm:flex-row justify-end gap-2">
                <button wire:click="closeDelayModal" class="w-full sm:w-auto px-4 py-2 bg-slate-200 text-slate-700 rounded-md font-semibold uppercase hover:bg-slate-300 text-sm">Отмена</button>
                <button wire:click="confirmDelay" class="w-full sm:w-auto px-4 py-2 bg-emerald-600 text-white rounded-md font-semibold uppercase hover:bg-emerald-700 text-sm">Подтвердить</button>
            </div>
        </div>
    </div>
    @endif

    <script>
        @if($truck)
        window.truckId = {{ $truck->id }};
        window.currentTruckId = {{ $truck->id }};
        @else
        window.currentTruckId = null;
        @endif

        let timerInterval = null;

        function formatTime(seconds, prefix = '') {
            if (seconds === null || seconds < 0) return '-';
            const hours = Math.floor(seconds / 3600);
            const min = Math.floor((seconds % 3600) / 60);
            const sec = seconds % 60;
            if (hours > 0) {
                return prefix + hours + ':' + String(min).padStart(2, '0') + ':' + String(sec).padStart(2, '0');
            }
            return prefix + min + ':' + String(sec).padStart(2, '0');
        }

        function getCurrentStatus() {
            const el = document.querySelector('[data-truck-status]');
            return el ? el.getAttribute('data-truck-status') : 'free';
        }

        function calculateTripSeconds() {
            const el = document.getElementById('trip-time');
            if (!el) return null;
            const startedAtStr = el.getAttribute('data-started');
            if (!startedAtStr) return null;
            const startedAt = new Date(startedAtStr);
            if (isNaN(startedAt.getTime())) return null;
            const now = new Date();
            let totalSeconds = Math.floor((now - startedAt) / 1000);
            const totalPause = parseInt(el.getAttribute('data-total-pause') || '0', 10);
            totalSeconds -= totalPause;
            const pauseStartedStr = el.getAttribute('data-pause-started');
            if (pauseStartedStr) {
                const pauseStarted = new Date(pauseStartedStr);
                if (!isNaN(pauseStarted.getTime())) {
                    totalSeconds -= Math.floor((now - pauseStarted) / 1000);
                }
            }
            return totalSeconds;
        }

        function calculateFrozenSeconds() {
            const el = document.getElementById('trip-time');
            if (!el) return null;
            const startedAtStr = el.getAttribute('data-started');
            const pauseStartedStr = el.getAttribute('data-pause-started');
            if (!startedAtStr || !pauseStartedStr) return null;
            const startedAt = new Date(startedAtStr);
            const pauseStarted = new Date(pauseStartedStr);
            if (isNaN(startedAt.getTime()) || isNaN(pauseStarted.getTime())) return null;
            let frozenSeconds = Math.floor((pauseStarted - startedAt) / 1000);
            const totalPause = parseInt(el.getAttribute('data-total-pause') || '0', 10);
            frozenSeconds -= totalPause;
            return frozenSeconds;
        }

        function updateTimer() {
            const el = document.getElementById('trip-time');
            if (!el) return;
            const status = getCurrentStatus();
            const pauseType = el.getAttribute('data-pause-type');
            let seconds;
            let prefix = '';

            if (status === 'breakdown' || status === 'delayed') {
                seconds = calculateFrozenSeconds();
                prefix = '⏸ ';
            } else if (status === 'free') {
                el.innerText = '-';
                return;
            } else {
                seconds = calculateTripSeconds();
            }
            el.innerText = formatTime(seconds, prefix);
        }

        function startTimer() {
            const el = document.getElementById('trip-time');
            if (!el) return;
            if (timerInterval) {
                clearInterval(timerInterval);
                timerInterval = null;
            }
            const status = getCurrentStatus();
            const started = el.getAttribute('data-started');
            if (status === 'free' && !started) {
                el.innerText = '-';
                return;
            }
            updateTimer();
            timerInterval = setInterval(updateTimer, 1000);
        }

        // =========================================
        // Таймер обслуживания (живой отсчёт)
        // =========================================
        let serviceTimerInterval = null;

        function formatServiceTime(seconds) {
            if (seconds === null || seconds < 0) return '-';
            const min = Math.floor(seconds / 60);
            const sec = seconds % 60;
            return min + ':' + String(sec).padStart(2, '0');
        }

        function updateServiceTimer() {
            const el = document.getElementById('service-timer');
            if (!el) return;
            const startedStr = el.getAttribute('data-service-started');
            if (!startedStr) {
                el.innerText = '-';
                return;
            }
            const startedAt = new Date(startedStr);
            if (isNaN(startedAt.getTime())) {
                el.innerText = '-';
                return;
            }
            const now = new Date();
            const seconds = Math.floor((now - startedAt) / 1000);
            el.innerText = formatServiceTime(seconds);
        }

        function startServiceTimer() {
            const el = document.getElementById('service-timer');
            if (!el) return;
            if (serviceTimerInterval) {
                clearInterval(serviceTimerInterval);
                serviceTimerInterval = null;
            }
            const startedStr = el.getAttribute('data-service-started');
            if (!startedStr) {
                el.innerText = '-';
                return;
            }
            updateServiceTimer();
            serviceTimerInterval = setInterval(updateServiceTimer, 1000);
        }

        let echoChannels = [];

        function subscribeToTruckChannels(truckId) {
            echoChannels.forEach(ch => {
                if (window.Echo) window.Echo.leave(ch);
            });
            echoChannels = [];
            if (!truckId || !window.Echo) return;

            window.Echo.private(`driver.${truckId}`)
                .listen('.route.updated', (eventData) => {
                    Livewire.dispatch('route-updated', { data: { ...eventData, truck_id: truckId } });
                })
                .listen('.zone.changed', (eventData) => {
                    Livewire.dispatch('zone-changed');
                });
            // === EVENT-DRIVEN: подписка на .route.available УБРАНА ===
            // Раньше: TruckStatusService при завершении погрузки → RouteAvailable →
            // DriverPanel ловил через Echo → сам вызывал assignRoute() через HTTP.
            // Это была "частичная" event-driven — решения принимались в браузере.
            //
            // ТЕПЕРЬ: Process Manager на сервере (RouteAssignmentListener) через
            // queue worker сам вызывает assignForTruck() для всех ждущих драйверов.
            // DriverPanel получает только DriverRouteUpdated (broadcast) — стандартный
            // путь через .route.updated выше. JS не участвует в принятии решений.
            echoChannels.push(`driver.${truckId}`);

            window.Echo.private(`truck.${truckId}`)
                .listen('.loading.completed', (eventData) => {
                    Livewire.dispatch('loading-completed', { data: { ...eventData, truck_id: truckId } });
                })
                .listen('.truck-updated', (eventData) => {
                    // Любая смена статуса самосвала (штатная или принудительная
                    // диспетчером) — перечитываем самосвал из БД, чтобы панель
                    // водителя отобразила актуальный статус/таймер/паузы.
                    Livewire.dispatch('truck-status-changed', { data: { ...eventData, truck_id: truckId } });
                });
            echoChannels.push(`truck.${truckId}`);
        }

        document.addEventListener('livewire:init', () => {
            startTimer();
            startServiceTimer();
            @if($truck)
            subscribeToTruckChannels({{ $truck->id }});
            @endif

            // notify обрабатывается в layout (components/layouts/app.blade.php)
            // Здесь НЕ регистрируем — чтобы не было дублей

            Livewire.on('restart-timer', () => {
                setTimeout(startTimer, 50);
                setTimeout(startServiceTimer, 50);
            });
            Livewire.on('set-cookie', (data) => {
                const event = Array.isArray(data) ? data[0] : data;
                if (!event || !event.name) return;
                const date = new Date();
                date.setTime(date.getTime() + (event.days * 24 * 60 * 60 * 1000));
                document.cookie = `${event.name}=${event.value};expires=${date.toUTCString()};path=/`;
            });
            Livewire.on('truck-selected', (data) => {
                const event = Array.isArray(data) ? data[0] : data;
                if (event && event.truck_id) subscribeToTruckChannels(event.truck_id);
            });
        });
    </script>

    {{-- Модальное окно «Создать заявку» (Livewire-замена легаси-формы) --}}
    <div
        x-data="{ open: @entangle('showCreateOrderModal') }"
        x-show="open" x-cloak x-transition.opacity
        style="display: none;"
        class="fixed inset-0 z-[99999] flex items-start sm:items-center justify-center p-4 overflow-y-auto"
        x-on:keydown.escape.window="open = false"
    >
        <div x-show="open" x-transition.opacity class="absolute inset-0 bg-black/60 backdrop-blur-sm" x-on:click="open = false"></div>
        <div x-show="open" x-transition class="relative w-full max-w-lg bg-white rounded-2xl shadow-2xl overflow-hidden">
            <div class="px-6 py-4 bg-gradient-to-r from-emerald-500 to-teal-500 text-white">
                <div class="flex items-center gap-3">
                    <i class="fas fa-clipboard-list text-2xl"></i>
                    <div>
                        <h3 class="text-lg font-semibold">Новая заявка</h3>
                        <p class="text-sm text-white/90">Оборудование: {{ $truck?->mashine?->number ?? $truck?->number ?? '—' }}</p>
                    </div>
                </div>
            </div>
            <form wire:submit.prevent="createOrder" class="px-6 py-5 space-y-4 max-h-[70vh] overflow-y-auto">
                {{-- Комплектация раздельная: водитель самосвала видит только
                     автомобильные позиции, без каталога экскаваторщика. --}}
                @php
                    $panelMashine = $truck?->mashine;
                    $allSets = \App\Models\Set::ofType($panelMashine?->type ?: \App\Models\Mashine::TYPE_AUTOMOBILE)->orderBy('name')->get();
                @endphp
                @if($allSets->isNotEmpty())
                <div>
                    <label class="block text-sm font-medium text-gray-700 mb-2">Комплектация (расходники)</label>
                    <div class="grid grid-cols-2 gap-2 p-3 bg-slate-50 rounded-md border border-slate-200">
                        @foreach($allSets as $set)
                            <label class="flex items-center gap-2 text-sm text-gray-700 cursor-pointer">
                                <input type="checkbox" value="{{ $set->id }}" wire:model="newOrderSets" class="rounded text-emerald-600 border-gray-300 focus:ring-emerald-500">
                                {{ $set->name }}
                            </label>
                        @endforeach
                    </div>
                </div>
                @endif
                <div>
                    <label class="block text-sm font-medium text-gray-700 mb-1">Описание заявки *</label>
                    <textarea wire:model.live="newOrderContent" rows="4" placeholder="Опишите неисправность..." class="w-full px-3 py-2 border border-gray-300 rounded-md shadow-sm focus:outline-none focus:ring-2 focus:ring-emerald-500 @error('newOrderContent') border-red-500 @enderror" maxlength="2000"></textarea>
                    @error('newOrderContent') <p class="text-red-500 text-xs mt-1">{{ $message }}</p> @enderror
                </div>
                <div>
                    <label class="block text-sm font-medium text-gray-700 mb-1">Фото (необязательно)</label>
                    <div class="flex items-center gap-3">
                        <input type="file" wire:model="newOrderImage" accept="image/jpeg,image/png,image/webp" class="block w-full text-sm text-gray-500" />
                        @if($newOrderImage)
                            <img src="{{ $newOrderImage->temporaryUrl() }}" alt="preview" class="w-20 h-20 object-cover rounded-md border border-gray-300" />
                            <button type="button" wire:click="$set('newOrderImage', null)" class="text-red-500 hover:text-red-700 text-xs"><i class="fas fa-times"></i></button>
                        @endif
                    </div>
                    @error('newOrderImage') <p class="text-red-500 text-xs mt-1">{{ $message }}</p> @enderror
                    <p class="mt-1 text-xs text-gray-500">JPG, PNG, WebP — до 5 МБ</p>
                    <div wire:loading wire:target="newOrderImage" class="text-xs text-emerald-600 mt-1"><i class="fas fa-spinner fa-spin mr-1"></i> Загрузка фото...</div>
                </div>
                <div class="bg-blue-50 border border-blue-200 rounded-md p-2 text-xs text-blue-700">
                    <i class="fas fa-info-circle mr-1"></i> Заявка автоматически попадёт в категорию «текущие».
                </div>
                <div class="flex gap-2 pt-2">
                    <button type="submit" wire:target="createOrder" wire:loading.attr="disabled" class="relative flex-1 px-4 py-2 bg-emerald-600 hover:bg-emerald-700 disabled:bg-emerald-300 text-white rounded-md font-medium transition whitespace-nowrap min-w-[110px]">
                        <span wire:target="createOrder" wire:loading.class="invisible"><i class="fas fa-paper-plane mr-1"></i> Создать заявку</span>
                        <div wire:target="createOrder" wire:loading class="absolute top-1/2 left-1/2 -translate-x-1/2 -translate-y-1/2">
                            <svg class="animate-spin h-4 w-4 text-white" xmlns="http://www.w3.org/2000/svg" fill="none" viewBox="0 0 24 24">
                                <circle class="opacity-25" cx="12" cy="12" r="10" stroke="currentColor" stroke-width="4"></circle>
                                <path class="opacity-75" fill="currentColor" d="M4 12a8 8 0 018-8V0C5.373 0 0 5.373 0 12h4zm2 5.291A7.962 7.962 0 014 12H0c0 3.042 1.135 5.824 3 7.938l3-2.647z"></path>
                            </svg>
                        </div>
                    </button>
                    <button type="button" wire:click="closeCreateOrderModal" class="px-4 py-2 bg-gray-100 hover:bg-gray-200 text-gray-700 rounded-md font-medium transition">Отмена</button>
                </div>
            </form>
        </div>
    </div>

    {{-- Модальное окно «Детали заявки» --}}
    <div
        x-data="{ open: @entangle('showOrderDetailsModal') }"
        x-show="open" x-cloak x-transition.opacity
        style="display: none;"
        class="fixed inset-0 z-[99999] flex items-start sm:items-center justify-center p-4 overflow-y-auto"
        x-on:keydown.escape.window="open = false"
    >
        <div x-show="open" x-transition.opacity class="absolute inset-0 bg-black/60 backdrop-blur-sm" x-on:click="open = false"></div>
        <div x-show="open" x-transition class="relative w-full max-w-lg bg-white rounded-2xl shadow-2xl overflow-hidden">
            <div class="px-6 py-4 bg-gradient-to-r from-blue-500 to-indigo-500 text-white">
                <div class="flex items-center justify-between">
                    <div class="flex items-center gap-3">
                        <i class="fas fa-file-alt text-2xl"></i>
                        <div>
                            <h3 class="text-lg font-semibold">Заявка #{{ $viewingOrderId }}</h3>
                            <p class="text-sm text-white/90">Детали заявки</p>
                        </div>
                    </div>
                    <button type="button" x-on:click="open = false" class="text-white/80 hover:text-white text-2xl leading-none">&times;</button>
                </div>
            </div>
            @if($viewingOrder)
            <div class="p-6 space-y-4 max-h-[70vh] overflow-y-auto">
                <div class="grid grid-cols-2 gap-4">
                    <div>
                        <p class="text-xs text-gray-500 uppercase font-semibold mb-1">Оборудование</p>
                        <p class="text-sm font-medium text-gray-800">№{{ $viewingOrder->mashine?->number ?? '—' }}</p>
                    </div>
                    <div>
                        <p class="text-xs text-gray-500 uppercase font-semibold mb-1">Автор</p>
                        <p class="text-sm font-medium text-gray-800">{{ $viewingOrder->user?->name ?? '—' }}</p>
                    </div>
                    <div>
                        <p class="text-xs text-gray-500 uppercase font-semibold mb-1">Создана</p>
                        <p class="text-sm font-medium text-gray-800">{{ $viewingOrder->created_at?->translatedFormat('d F Y, H:i') }}</p>
                    </div>
                    <div>
                        <p class="text-xs text-gray-500 uppercase font-semibold mb-1">Исполнитель</p>
                        @if($viewingOrder->user_exec)
                            <p class="text-sm font-medium text-emerald-600">{{ $viewingOrder->userExec?->name ?? '—' }}</p>
                        @else
                            <p class="text-sm text-gray-400">Не назначен</p>
                        @endif
                    </div>
                </div>
                {{-- Позиции только типа техники этой заявки: у автомобиля —
                     автомобильный каталог, у экскаватора — экскаваторный. --}}
                @php
                    $allSets = $viewingOrder->mashine?->type
                        ? \App\Models\Set::ofType($viewingOrder->mashine->type)->orderBy('name')->get()
                        : collect();
                @endphp
                @if($allSets->isNotEmpty())
                <div>
                    <p class="text-xs text-gray-500 uppercase font-semibold mb-2">Комплектация</p>
                    <div class="grid grid-cols-2 gap-2 p-3 bg-slate-50 rounded-md border border-slate-200">
                        @php $equipmentSets = $viewingOrder->mashine?->sets?->pluck('id')?->toArray() ?? []; @endphp
                        @foreach($allSets as $set)
                            @php $isChecked = in_array($set->id, $equipmentSets); @endphp
                            <label class="flex items-center gap-2 text-sm text-gray-700 cursor-pointer rounded-md px-2 py-1 {{ $isChecked ? 'bg-emerald-50 border border-emerald-200' : 'border border-transparent' }} hover:bg-slate-100 transition">
                                <input type="checkbox"
                                    @if($viewingOrder->mashine_id) wire:click="toggleSet({{ $viewingOrder->mashine_id }}, {{ $set->id }})" @endif
                                    {{ $isChecked ? 'checked' : '' }}
                                    class="rounded text-emerald-600 border-gray-300 focus:ring-emerald-500 cursor-pointer"
                                />
                                <span class="{{ $isChecked ? 'text-emerald-700 font-medium' : 'text-gray-500' }}">{{ $set->name }}</span>
                            </label>
                        @endforeach
                    </div>
                    <p class="mt-1 text-xs text-gray-400">Отмечено = требуется завезти. Снять галочку = завезли / не требуется.</p>
                </div>
                @endif
                <div>
                    <p class="text-xs text-gray-500 uppercase font-semibold mb-2">Описание</p>
                    <div class="bg-slate-50 p-4 rounded-md border border-slate-200">
                        <p class="text-sm text-gray-700 whitespace-pre-wrap">{{ $viewingOrder->content }}</p>
                    </div>
                </div>
                @if($viewingOrder->image)
                <div x-data="{ zoomed: false }">
                    <p class="text-xs text-gray-500 uppercase font-semibold mb-2">Фото</p>
                    <div class="rounded-md border border-slate-200 overflow-hidden cursor-zoom-in hover:opacity-80 transition" x-on:click="zoomed = true">
                        <img src="{{ asset('storage/' . $viewingOrder->image) }}" alt="Фото заявки" class="w-full max-h-48 object-cover" />
                    </div>
                    <p class="mt-1 text-xs text-gray-400"><i class="fas fa-search-plus mr-1"></i>Кликните для увеличения</p>
                    <template x-if="zoomed">
                        <div class="fixed inset-0 z-[100000] flex items-center justify-center bg-black/80 backdrop-blur-sm p-4" x-on:click="zoomed = false" x-on:keydown.escape.window="zoomed = false" style="display: flex;">
                            <div class="relative max-w-4xl max-h-[90vh]" x-on:click.stop>
                                <img src="{{ asset('storage/' . $viewingOrder->image) }}" alt="Фото заявки" class="max-w-full max-h-[90vh] object-contain rounded-lg shadow-2xl" />
                                <button type="button" x-on:click="zoomed = false" class="absolute -top-3 -right-3 w-8 h-8 bg-white text-gray-800 rounded-full shadow-lg flex items-center justify-center hover:bg-gray-200 transition"><i class="fas fa-times text-sm"></i></button>
                            </div>
                        </div>
                    </template>
                </div>
                @endif
                <div class="flex gap-2 pt-2 border-t">
                    {{-- «Выполнено» — любой работник: легко устранимая заявка --}}
                    @if($viewingOrder->status !== \App\Models\Order::STATUS_COMPLETED)
                        <button wire:click="completeOrder({{ $viewingOrder->id }})" wire:target="completeOrder({{ $viewingOrder->id }})" wire:loading.attr="disabled" class="flex-1 px-4 py-2 bg-emerald-600 hover:bg-emerald-700 text-white rounded-md font-medium text-sm transition">
                            <i class="fas fa-check mr-1"></i> Выполнено
                        </button>
                    @endif
                    @if($viewingOrder->user_id_req === auth()->id() || auth()->user()?->role === 'admin')
                        <button wire:click="deleteOrder({{ $viewingOrder->id }})" wire:confirm="Удалить заявку?" class="px-4 py-2 bg-red-500 hover:bg-red-600 text-white rounded-md font-medium text-sm transition">
                            <i class="fas fa-trash mr-1"></i> Удалить
                        </button>
                    @else
                        <span class="px-4 py-2 bg-gray-100 text-gray-400 rounded-md font-medium text-sm cursor-not-allowed" title="Удалить может только автор заявки">
                            <i class="fas fa-lock mr-1"></i> Только автор
                        </span>
                    @endif
                    <button type="button" x-on:click="open = false" class="flex-1 px-4 py-2 bg-gray-100 hover:bg-gray-200 text-gray-700 rounded-md font-medium text-sm transition">Закрыть</button>
                </div>
            </div>
            @endif
        </div>
    </div>
</div>