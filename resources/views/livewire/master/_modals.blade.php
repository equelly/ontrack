{{-- Модальное окно «Запрос обваловки» — упрощённое --}}
<div
    x-data="{ open: @entangle('showBermModal') }"
    x-show="open"
    x-cloak
    x-transition.opacity
    style="display: none;"
    class="fixed inset-0 z-[99999] flex items-center justify-center"
    x-on:keydown.escape.window="open = false"
>
    <div x-show="open" x-transition.opacity class="absolute inset-0 bg-black/60 backdrop-blur-sm" x-on:click="open = false"></div>
    <div x-show="open" x-transition class="relative w-full max-w-sm mx-4 bg-white rounded-2xl shadow-2xl overflow-hidden">
        <div class="px-5 py-3 bg-gradient-to-r from-orange-500 to-amber-500 text-white">
            <div class="flex items-center gap-2">
                <i class="fas fa-mountain text-xl"></i>
                <h3 class="text-base font-semibold">Обваловать зону</h3>
            </div>
        </div>
        <form wire:submit.prevent="createBermRequest" class="px-5 py-4 space-y-3">
            <div class="text-sm text-gray-700 bg-gray-50 px-3 py-2 rounded-md border border-gray-100">
                Зона: <strong>{{ $bermZoneName ?? '—' }}</strong>
            </div>
            <div>
                <label class="block text-sm font-medium text-gray-700 mb-1">Количество самосвалов</label>
                <input type="number" wire:model.blur="bermTrucksNeeded" min="1" max="50" required class="w-full px-3 py-2 border border-gray-300 rounded-md shadow-sm focus:outline-none focus:ring-2 focus:ring-orange-500 focus:border-orange-500">
            </div>
            <div class="bg-amber-50 border border-amber-200 rounded-md p-2 text-xs text-amber-800">
                <i class="fas fa-info-circle mr-1"></i>
                Порода берётся из зоны автоматически. Пока обваловывается — обычные маршруты на зону блокируются.
            </div>
            <div class="flex gap-2 pt-1">
                <button type="submit" class="flex-1 px-4 py-2 bg-orange-500 hover:bg-orange-600 text-white rounded-md font-medium text-sm transition">
                    Обваловать
                </button>
                <button type="button" wire:click="closeBermModal" class="px-4 py-2 bg-gray-100 hover:bg-gray-200 text-gray-700 rounded-md font-medium text-sm transition">
                    Отмена
                </button>
            </div>
        </form>
    </div>
</div>

@include('livewire.shared._order-modals')


{{-- Модалка «Параметры качества забоя» (per-rock: поля только для метрик породы) --}}
<div
    x-data="{ open: @entangle('showMinerQualityModal') }"
    x-show="open"
    x-cloak
    x-transition.opacity
    style="display: none;"
    class="fixed inset-0 z-[99999] flex items-center justify-center p-4"
    x-on:keydown.escape.window="open = false"
>
    <div x-show="open" x-transition.opacity class="absolute inset-0 bg-black/60 backdrop-blur-sm" x-on:click="open = false"></div>
    <div x-show="open" x-transition class="relative w-full max-w-lg bg-white rounded-2xl shadow-2xl max-h-[90vh] overflow-y-auto">
        <div class="px-5 py-3 bg-gradient-to-r from-emerald-500 to-teal-600 text-white">
            <div class="flex items-center gap-2">
                <i class="fas fa-flask text-xl"></i>
                <div>
                    <h3 class="text-base font-semibold">Параметры качества забоя</h3>
                    <p class="text-xs text-white/90">{{ $qualityMinerName }}</p>
                </div>
            </div>
        </div>
        <form wire:submit.prevent="saveMinerQuality" class="px-5 py-4 space-y-4">
            <div>
                <label class="block text-sm font-medium text-gray-700 mb-1">Порода забоя</label>
                @php
                    $qualityMinerRocks = \App\Models\Rock::where('quality_controlled', true)
                        ->orderBy('name_rock')->get()
                        ->filter(fn($r) => \App\Domain\QualityMetrics::metricsForRock($r->id)->isNotEmpty());
                @endphp
                <select wire:model.live="qualityMinerRockId" class="w-full px-3 py-2 border border-gray-300 rounded-md shadow-sm text-sm focus:outline-none focus:ring-2 focus:ring-emerald-500">
                    <option value="">— выберите породу —</option>
                    @foreach($qualityMinerRocks as $rock)
                        <option wire:key="qr-{{ $rock->id }}" value="{{ $rock->id }}">{{ $rock->name_rock }}</option>
                    @endforeach
                </select>
                <p class="mt-1 text-xs text-gray-500">В списке только породы с показателями качества. Селективная выемка: задайте F_c для каждой породы забоя отдельно — экскаваторщик переключает текущую породу в своей панели.</p>
            </div>

            @if($qualityMinerRockId)
                @php $minerMetrics = \App\Domain\QualityMetrics::metricsForRock((int) $qualityMinerRockId); @endphp
                @if($minerMetrics->isEmpty())
                    <div class="bg-amber-50 border border-amber-200 rounded-md p-3 text-sm text-amber-800">
                        <i class="fas fa-info-circle mr-1"></i>
                        У породы нет показателей (контроль качества выключен). K_q = 1 — забой маршрутизируется как обычно. Породу всё равно нужно указать.
                    </div>
                @else
                    <div class="space-y-3">
                        <p class="text-xs font-semibold text-gray-600 uppercase">Фактическое содержание в забое (F_c)</p>
                        @foreach($minerMetrics as $m)
                            <div class="grid grid-cols-3 gap-2 items-center">
                                <div class="col-span-2">
                                    <label class="block text-sm text-gray-700">{{ $m->label }} <span class="text-gray-400">({{ $m->key }}, {{ $m->unit }})</span></label>
                                    <span class="text-xs {{ $m->direction === 'maximize' ? 'text-emerald-600' : 'text-rose-600' }}">{{ $m->direction === 'maximize' ? '↑ больше = лучше' : '↓ меньше = лучше' }}</span>
                                </div>
                                <input type="number" step="0.001" wire:model="qualityParams.{{ $m->key }}"
                                       value="{{ $qualityParams[$m->key] ?? '' }}"
                                       class="border-gray-300 rounded-md shadow-sm py-2 px-2 text-sm text-right">
                            </div>
                        @endforeach
                    </div>
                @endif
            @else
                <div class="bg-slate-50 border border-slate-200 rounded-md p-3 text-sm text-gray-500">
                    Выберите породу забоя, чтобы ввести значения.
                </div>
            @endif

            <div class="flex gap-2 pt-2 border-t">
                <button type="submit" class="flex-1 px-4 py-2 bg-emerald-600 hover:bg-emerald-700 text-white rounded-md font-medium text-sm transition">
                    <i class="fas fa-save mr-1"></i> Сохранить
                </button>
                <button type="button" wire:click="closeMinerQualityModal" class="px-4 py-2 bg-gray-100 hover:bg-gray-200 text-gray-700 rounded-md font-medium text-sm transition">
                    Отмена
                </button>
            </div>
        </form>
    </div>
</div>

{{-- Модалка «Целевое качество зоны» (per-rock: target для maximize / max для minimize; коридор под капотом) --}}
<div
    x-data="{ open: @entangle('showZoneQualityModal') }"
    x-show="open"
    x-cloak
    x-transition.opacity
    style="display: none;"
    class="fixed inset-0 z-[99999] flex items-center justify-center p-4"
    x-on:keydown.escape.window="open = false"
>
    <div x-show="open" x-transition.opacity class="absolute inset-0 bg-black/60 backdrop-blur-sm" x-on:click="open = false"></div>
    <div x-show="open" x-transition class="relative w-full max-w-lg bg-white rounded-2xl shadow-2xl max-h-[90vh] overflow-y-auto">
        <div class="px-5 py-3 bg-gradient-to-r from-sky-500 to-blue-600 text-white">
            <div class="flex items-center gap-2">
                <i class="fas fa-bullseye text-xl"></i>
                <div>
                    <h3 class="text-base font-semibold">Целевое качество зоны</h3>
                    <p class="text-xs text-white/90">{{ $qualityZoneName }}</p>
                </div>
            </div>
        </div>
        <form wire:submit.prevent="saveZoneQuality" class="px-5 py-4 space-y-4">
            <div>
                <label class="block text-sm font-medium text-gray-700 mb-1">Порода зоны</label>
                @php
                    $qualityRocks = \App\Models\Rock::where('quality_controlled', true)
                        ->orderBy('name_rock')->get()
                        ->filter(fn($r) => \App\Domain\QualityMetrics::metricsForRock($r->id)->isNotEmpty());
                @endphp
                <select wire:model.live="qualityZoneRockId" class="w-full px-3 py-2 border border-gray-300 rounded-md shadow-sm text-sm focus:outline-none focus:ring-2 focus:ring-sky-500">
                    <option value="">— выберите породу —</option>
                    @foreach($qualityRocks as $rock)
                        <option wire:key="zqr-{{ $rock->id }}" value="{{ $rock->id }}">{{ $rock->name_rock }}</option>
                    @endforeach
                </select>
                <p class="mt-1 text-xs text-gray-500">В списке только породы с показателями качества. Текущая порода зоны подтягивается автоматически; сохранение установит выбранную для зоны (одна порода на зону).</p>
            </div>

            @if($qualityZoneRockId)
                @php $zoneMetrics = \App\Domain\QualityMetrics::metricsForRock((int) $qualityZoneRockId); @endphp
                @if($zoneMetrics->isEmpty())
                    <div class="bg-amber-50 border border-amber-200 rounded-md p-3 text-sm text-amber-800">
                        <i class="fas fa-info-circle mr-1"></i>
                        У этой породы нет показателей (контроль качества выключен). K_q = 1 — зона маршрутизируется как обычно. Породу всё равно нужно указать.
                    </div>
                @else
                    <div class="space-y-4">
                        <p class="text-xs font-semibold text-gray-600 uppercase">Целевое содержание по показателям</p>
                        <p class="text-xs text-gray-500 -mt-2">
                            Задайте целевое значение — к нему система будет подтягивать бленд зоны.
                            Допуск (коридор ±) берётся из справочника показателей; мастер его не видит.
                        </p>
                        @foreach($zoneMetrics as $m)
                            @php $zf = $zoneQualityFields[$m->key] ?? []; @endphp
                            <div class="border border-slate-200 rounded-md p-3">
                                <div class="flex justify-between items-center mb-2">
                                    <span class="text-sm font-medium text-gray-800">{{ $m->label }} <span class="text-gray-400">({{ $m->key }}, {{ $m->unit }})</span></span>
                                    <span class="text-xs {{ $m->direction === 'maximize' ? 'text-emerald-600' : 'text-rose-600' }}">{{ $m->direction === 'maximize' ? '↑ полезный' : '↓ примесь' }}</span>
                                </div>
                                @if($m->direction === 'maximize')
                                    <label class="block text-xs text-gray-500 mb-0.5">Целевое содержание, {{ $m->unit }}</label>
                                    <input type="number" step="0.001" wire:model="zoneQualityFields.{{ $m->key }}.target" value="{{ $zf['target'] ?? '' }}" placeholder="напр. 34.5" class="w-full border-gray-300 rounded-md py-1.5 px-2 text-sm text-right">
                                    <p class="text-[11px] text-gray-400 mt-1">
                                        Не хватает {{ $m->key }} в зоне → приоритет забоям с превышением; в избытке → забоям с меньшим содержанием.
                                    </p>
                                @else
                                    <label class="block text-xs text-gray-500 mb-0.5">Верхний предел, {{ $m->unit }}</label>
                                    <input type="number" step="0.001" wire:model="zoneQualityFields.{{ $m->key }}.max" value="{{ $zf['max'] ?? '' }}" placeholder="напр. 0.5" class="w-full border-gray-300 rounded-md py-1.5 px-2 text-sm text-right">
                                    <p class="text-[11px] text-gray-400 mt-1">
                                        {{ $m->key }} приближается к пределу → приоритет забоям с меньшим его содержанием.
                                    </p>
                                @endif
                            </div>
                        @endforeach
                        <div class="bg-blue-50 border border-blue-200 rounded-md p-2 text-xs text-blue-700">
                            <i class="fas fa-info-circle mr-1"></i>
                            Накопленное среднее по зоне считается автоматически при разгрузках — вводить его не нужно.
                        </div>
                    </div>
                @endif
            @else
                <div class="bg-slate-50 border border-slate-200 rounded-md p-3 text-sm text-gray-500">
                    Выберите породу зоны, чтобы задать целевые значения.
                </div>
            @endif

            <div class="flex gap-2 pt-2 border-t">
                <button type="submit" class="flex-1 px-4 py-2 bg-sky-600 hover:bg-sky-700 text-white rounded-md font-medium text-sm transition">
                    <i class="fas fa-save mr-1"></i> Сохранить
                </button>
                <button type="button" wire:click="closeZoneQualityModal" class="px-4 py-2 bg-gray-100 hover:bg-gray-200 text-gray-700 rounded-md font-medium text-sm transition">
                    Отмена
                </button>
            </div>
        </form>
    </div>
</div>

<!-- Модальное окно интерактивной карты -->
    <div x-data="{ showMap: false, initMap() {
        // Инициализируем карту только один раз
        if (!window.leafletMapInstance) {
            // MVP/демо: координаты в системе НЕ обязательны (расстояния вводятся вручную).
            // На этапе внедрения заменяется интеграцией с GEOMIX-подобными сервисами.
            const QUARRY_CENTER = [51.280247, 37.633032];
            // Bbox кешированных тайлов: ±0.05° (~11км) вокруг карьера, zoom 12-16.
            const TILE_BBOX = [[51.230247, 37.583032], [51.330247, 37.683032]];

            // Добавлен параметр { attributionControl: false } для отключения логотипов
            window.leafletMapInstance = L.map('leafletMap', {
                attributionControl: false,
                maxBounds: TILE_BBOX,        // не давать панорамировать за пределы кеша
                maxBoundsViscosity: 1.0,
                minZoom: 14,                 // ниже z14 кеш у́же вьюпорта → пустые края
                maxZoom: 16                  // выше z16 тайлов нет (выход за кеш)
            }).setView(QUARRY_CENTER, 14);;

            // Спутниковый слой — ЛОКАЛЬНО (кеш Esri World_Imagery для закрытого контура / Минцифры)
            L.tileLayer('/tiles/{z}/{y}/{x}.jpg', {
                attribution: '© Esri, Maxar, Earthstar Geographics',
                maxZoom: 16
            }).addTo(window.leafletMapInstance);

            // Обработчик клика
            window.leafletMapInstance.on('click', function(e) {
                L.popup()
                    .setLatLng(e.latlng)
                    .setContent(`<b>Координаты:</b><br>Широта: ${e.latlng.lat.toFixed(6)}<br>Долгота: ${e.latlng.lng.toFixed(6)}`)
                    .openOn(window.leafletMapInstance);
            });
        }
        // Лекарство от скрытого окна: заставляем карту перерисоваться через 100мс после открытия
        setTimeout(() => window.leafletMapInstance.invalidateSize(), 100);
    }
    }">
    <!-- Кнопка открытия карты -->
    <button @click="showMap = true; initMap()" class="fixed bottom-4 right-4 bg-blue-600 text-white px-4 py-2 rounded-md text-xs font-semibold uppercase shadow-lg z-30">
        🗺️ Открыть карту
    </button>

    <!-- Само окно карты -->
    <div x-show="showMap" x-cloak class="fixed inset-0 z-[9999] bg-black/70 flex items-center justify-center p-4" style="display: none;">
        <div class="bg-white rounded-xl shadow-2xl w-full max-w-5xl h-[85vh] flex flex-col">
            <div class="p-4 border-b flex justify-between items-center">
                <h5 class="font-bold text-gray-800 uppercase">Интерактивная карта карьера</h5>
                <button @click="showMap = false" class="text-gray-500 hover:text-gray-700 text-2xl">&times;</button>
            </div>

            <!-- Контейнер карты. Добавлен h-full -->
            <div id="leafletMap" class="flex-1 w-full h-full bg-slate-200 rounded-b-xl overflow-hidden"></div>

            <div class="p-3 bg-slate-50 border-t text-xs text-gray-500 space-y-1">
                <div><i class="fas fa-info-circle"></i> Кликните по карте, чтобы поставить точку.</div>
                <div class="text-amber-600"><i class="fas fa-tools"></i> Демонстрационный режим: спутниковая подложка кеширована локально. Интеграция с GEOMIX-подобными сервисами — на этапе внедрения системы.</div>
                <div class="text-gray-400"><i class="fas fa-route"></i> Координаты необязательны: система работает на расстояниях, вводимых вручную.</div>
            </div>
        </div>
    </div>
</div>