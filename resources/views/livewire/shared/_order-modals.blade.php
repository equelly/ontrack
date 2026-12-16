<div>
    {{-- Модальное окно «Создать заявку» --}}
    <div
        x-data="{ open: @entangle('showCreateOrderModal') }"
        x-show="open"
        x-cloak
        x-transition.opacity
        style="display: none;"
        class="fixed inset-0 z-[99999] flex items-center justify-center p-4"
        x-on:keydown.escape.window="open = false"
    >
        <div x-show="open" x-transition.opacity class="absolute inset-0 bg-black/60 backdrop-blur-sm" x-on:click="open = false"></div>
        <div x-show="open" x-transition class="relative w-full max-w-lg bg-white rounded-2xl shadow-2xl max-h-[90vh] overflow-y-auto">
            <div class="px-6 py-4 bg-gradient-to-r from-emerald-500 to-teal-500 text-white">
                <div class="flex items-center gap-3">
                    <i class="fas fa-clipboard-list text-2xl"></i>
                    <div>
                        <h3 class="text-lg font-semibold">{{ $editingOrderId ? 'Редактировать заявку #' . $editingOrderId : 'Новая заявка' }}</h3>
                        <p class="text-sm text-white/90">Заявка на обслуживание / ремонт</p>
                    </div>
                </div>
            </div>
            <form wire:submit.prevent="saveOrder" class="px-6 py-5 space-y-4">
                <div>
                    <label class="block text-sm font-medium text-gray-700 mb-1">Оборудование *</label>
                    <select wire:model.live="newOrderMashineId" class="w-full px-3 py-2 border border-gray-300 rounded-md shadow-sm focus:outline-none focus:ring-2 focus:ring-emerald-500 focus:border-emerald-500 @error('newOrderMashineId') border-red-500 @enderror">
                        <option value="">— Выберите оборудование —</option>
                        {{-- Техника двух типов из одной таблицы mashines: экскаваторы
                             (ЭКГ-…) и автомобили (А001АА… из trucks). Группируем,
                             чтобы в заявке было видно, для чего она оформляется. --}}
                        @php
                            $allMashines = \App\Models\Mashine::orderBy('type')->orderBy('number')->get();
                            $mashinesByType = $allMashines->groupBy('type');
                        @endphp
                        @foreach([\App\Models\Mashine::TYPE_EXCAVATOR => 'Экскаваторы', \App\Models\Mashine::TYPE_AUTOMOBILE => 'Автомобили'] as $typeKey => $typeTitle)
                            @isset($mashinesByType[$typeKey])
                                <optgroup label="{{ $typeTitle }}">
                                    @foreach($mashinesByType[$typeKey] as $mashine)
                                        <option wire:key="mashine-{{ $mashine->id }}" value="{{ $mashine->id }}">{{ $mashine->label() }}</option>
                                    @endforeach
                                </optgroup>
                            @endisset
                        @endforeach
                    </select>
                    @error('newOrderMashineId') <p class="text-red-500 text-xs mt-1">{{ $message }}</p> @enderror
                </div>
                {{-- Чекбоксы расходников — только по типу выбранной техники:
                     у экскаваторов и автомобилей комплектация РАЗДЕЛЬНАЯ.
                     До выбора оборудования список не показываем. --}}
                @php
                    $selectedMashine = $newOrderMashineId ? \App\Models\Mashine::find($newOrderMashineId) : null;
                    $allSets = $selectedMashine
                        ? \App\Models\Set::ofType($selectedMashine->type)->orderBy('name')->get()
                        : collect();
                @endphp
                @if($selectedMashine)
                <div>
                    <label class="block text-sm font-medium text-gray-700 mb-2">
                        Комплектация ({{ $selectedMashine->type === \App\Models\Mashine::TYPE_AUTOMOBILE ? 'автомобиль' : 'экскаватор' }})</label>
                    @if($allSets->isNotEmpty())
                    <div class="grid grid-cols-2 gap-2 p-3 bg-slate-50 rounded-md border border-slate-200">
                        @foreach($allSets as $set)
                            <label wire:key="set-{{ $loop->iteration }}" class="flex items-center gap-2 text-sm text-gray-700 cursor-pointer">
                                <input type="checkbox" value="{{ $set->id }}" wire:model="newOrderSets" class="rounded text-emerald-600 border-gray-300 focus:ring-emerald-500">
                                {{ $set->name }}
                            </label>
                        @endforeach
                    </div>
                    <p class="mt-1 text-xs text-gray-500">Отметьте нужные позиции — они сохранятся в комплектации оборудования ({{ $selectedMashine->label() }})</p>
                    @else
                    <p class="text-xs text-gray-400 bg-slate-50 border border-slate-200 rounded-md p-3">Для этого типа техники пока нет позиций комплектации — добавьте их в админ-панели (Расходники)</p>
                    @endif
                </div>
                @else
                <p class="text-xs text-gray-400">Сначала выберите оборудование — позиции комплектации подстраиваются под его тип</p>
                @endif
                <div>
                    <label class="block text-sm font-medium text-gray-700 mb-1">Описание заявки *</label>
                    <textarea wire:model.live="newOrderContent" rows="4" placeholder="Опишите неисправность или потребность..." class="w-full px-3 py-2 border border-gray-300 rounded-md shadow-sm focus:outline-none focus:ring-2 focus:ring-emerald-500 focus:border-emerald-500 @error('newOrderContent') border-red-500 @enderror" maxlength="2000"></textarea>
                    @error('newOrderContent') <p class="text-red-500 text-xs mt-1">{{ $message }}</p> @enderror
                </div>
                {{-- Загрузка фото --}}
                <div>
                    <label class="block text-sm font-medium text-gray-700 mb-1">Фото (необязательно)</label>
                    <div class="flex items-center gap-3">
                        {{-- ВАЖНО: атрибуты в одну строку с корректными кавычками.
                            Раньше id="order-image-upload" попадал внутрь незакрытого
                            class="..." (атрибутный суп), из-за чего превью и onclick
                            ломались, а парсеры HTML по-разному восстанавливали тег. --}}
                        <input type="file" wire:model="newOrderImage" accept="image/jpeg,image/png,image/webp" id="order-image-upload" class="block w-full text-sm text-gray-500"
                            onchange="document.getElementById('order-image-preview').src = window.URL.createObjectURL(this.files[0])" >
                        @if($newOrderImage)
                            <img id="order-image-preview" src="{{ $newOrderImage->temporaryUrl() }}" alt="preview" class="w-20 h-20 object-cover rounded-md border border-gray-300" >
                            <button type="button" wire:click="$set('newOrderImage', null)" class="text-red-500 hover:text-red-700 text-xs" title="Убрать фото">
                                <i class="fas fa-times"></i>
                            </button>
                        @else
                            <img id="order-image-preview" src="" alt="" class="w-20 h-20 object-cover rounded-md border border-gray-200 bg-slate-50" style="display:none;" >
                        @endif
                    </div>
                    @error('newOrderImage') <p class="text-red-500 text-xs mt-1">{{ $message }}</p> @enderror
                    <p class="mt-1 text-xs text-gray-500">JPG, PNG, WebP — до 5 МБ</p>
                    <div wire:loading wire:target="newOrderImage" class="text-xs text-emerald-600 mt-1">
                        <i class="fas fa-spinner fa-spin mr-1"></i> Загрузка фото...
                    </div>
                </div>
                <div class="bg-blue-50 border border-blue-200 rounded-md p-2 text-xs text-blue-700">
                    <i class="fas fa-info-circle mr-1"></i>
                    Заявка автоматически попадёт в категорию «текущие». Категорию можно сменить в деталях заявки.
                </div>
                <div class="flex gap-2 pt-2">
                    <button type="submit" wire:target="saveOrder" wire:loading.attr="disabled" class="flex-1 px-4 py-2 bg-emerald-600 hover:bg-emerald-700 disabled:bg-emerald-300 text-white rounded-md font-medium transition">
                        <span wire:target="saveOrder" wire:loading.remove><i class="fas {{ $editingOrderId ? 'fa-save' : 'fa-paper-plane' }} mr-1"></i> {{ $editingOrderId ? 'Сохранить' : 'Создать заявку' }}</span>
                        <span wire:target="saveOrder" wire:loading><i class="fas fa-spinner fa-spin mr-1"></i> {{ $editingOrderId ? 'Сохранение...' : 'Создание...' }}</span>
                    </button>
                    <button type="button" wire:click="closeCreateOrderModal" class="px-4 py-2 bg-gray-100 hover:bg-gray-200 text-gray-700 rounded-md font-medium transition">
                        Отмена
                    </button>
                </div>
            </form>
        </div>
    </div>

    {{-- Модальное окно «Детали заявки» --}}
    <div
        x-data="{ open: @entangle('showOrderDetailsModal') }"
        x-show="open"
        x-cloak
        x-transition.opacity
        style="display: none;"
        class="fixed inset-0 z-[99999] flex items-center justify-center p-4"
        x-on:keydown.escape.window="open = false"
    >
        <div x-show="open" x-transition.opacity class="absolute inset-0 bg-black/60 backdrop-blur-sm" x-on:click="open = false"></div>
        <div x-show="open" x-transition class="relative w-full max-w-lg bg-white rounded-2xl shadow-2xl max-h-[90vh] overflow-y-auto">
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
            <div class="p-6 space-y-4">
                <div class="grid grid-cols-2 gap-4">
                    <div>
                        <p class="text-xs text-gray-500 uppercase font-semibold mb-1">Оборудование</p>
                        <p class="text-sm font-medium text-gray-800">{{ $viewingOrder->mashine?->label() ?? '—' }}</p>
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
                    {{-- Осмотр сервисной службой: критичность, кто/когда
                         осмотрел, оценка времени восстановления, выполнение --}}
                    <div>
                        <p class="text-xs text-gray-500 uppercase font-semibold mb-1">Критичность</p>
                        <span class="inline-block px-2 py-0.5 text-xs font-semibold rounded bg-{{ $viewingOrder->priorityColor() }}-100 text-{{ $viewingOrder->priorityColor() }}-700">
                            {{ $viewingOrder->priorityLabel() }}
                        </span>
                    </div>
                    <div>
                        <p class="text-xs text-gray-500 uppercase font-semibold mb-1">Осмотрел</p>
                        @if($viewingOrder->isInspected())
                            <p class="text-sm font-medium text-gray-800">
                                {{ $viewingOrder->inspector?->name ?? '—' }}
                                <span class="text-xs text-gray-400">({{ $viewingOrder->inspected_at->translatedFormat('d F Y, H:i') }})</span>
                            </p>
                        @else
                            <p class="text-sm text-gray-400">Не осмотрена</p>
                        @endif
                    </div>
                    <div>
                        <p class="text-xs text-gray-500 uppercase font-semibold mb-1">Время восстановления</p>
                        <p class="text-sm font-medium text-gray-800">{{ $viewingOrder->estimatedTimeFormatted() }}</p>
                    </div>
                    <div>
                        <p class="text-xs text-gray-500 uppercase font-semibold mb-1">Выполнена</p>
                        @if($viewingOrder->completed_at)
                            <p class="text-sm font-medium text-emerald-600">{{ $viewingOrder->completed_at->translatedFormat('d F Y, H:i') }}</p>
                        @else
                            <p class="text-sm text-gray-400">—</p>
                        @endif
                    </div>
                </div>

                {{-- Комплектация (расходники оборудования) — с чекбоксами.
                     Только позиции типа техники этой заявки: у экскаваторов
                     и автомобилей комплектация раздельная. --}}
                @php
                    $allSets = $viewingOrder->mashine
                        ? \App\Models\Set::ofType($viewingOrder->mashine->type)->orderBy('name')->get()
                        : collect();
                @endphp
                @if($allSets->isNotEmpty())
                <div>
                    <p class="text-xs text-gray-500 uppercase font-semibold mb-2">Комплектация</p>
                    <div class="grid grid-cols-2 gap-2 p-3 bg-slate-50 rounded-md border border-slate-200">
                        @php
                            $equipmentSets = $viewingOrder->mashine?->sets?->pluck('id')?->toArray() ?? [];
                        @endphp
                        @foreach($allSets as $set)
                            @php $isChecked = in_array($set->id, $equipmentSets); @endphp
                            <label class="flex items-center gap-2 text-sm text-gray-700 cursor-pointer rounded-md px-2 py-1 {{ $isChecked ? 'bg-emerald-50 border border-emerald-200' : 'border border-transparent' }} hover:bg-slate-100 transition">
                                <input type="checkbox"
                                    @if($viewingOrder->mashine_id) wire:click="toggleSet({{ $viewingOrder->mashine_id }}, {{ $set->id }})" @endif
                                    @checked($isChecked)
                                    @disabled(!$viewingOrder->mashine_id)
                                    class="rounded text-emerald-600 border-gray-300 focus:ring-emerald-500 cursor-pointer"
                                >
                                <span class="{{ $isChecked ? 'text-emerald-700 font-medium' : 'text-gray-500' }}">
                                    {{ $set->name }}
                                </span>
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

                {{-- Фото заявки --}}
                @if($viewingOrder->image)
                <div x-data="{ zoomed: false }">
                    <p class="text-xs text-gray-500 uppercase font-semibold mb-2">Фото</p>
                    {{-- Превью — кликабельное --}}
                    <div class="rounded-md border border-slate-200 overflow-hidden cursor-zoom-in hover:opacity-80 transition" x-on:click="zoomed = true">
                        <img src="{{ asset('storage/' . $viewingOrder->image) }}" alt="Фото заявки" class="w-full max-h-48 object-cover" >
                    </div>
                    <p class="mt-1 text-xs text-gray-400"><i class="fas fa-search-plus mr-1"></i>Кликните для увеличения</p>

                    {{-- Полноэкранный просмотр при клике --}}
                    <div x-if="zoomed">
                        <div class="fixed inset-0 z-[100000] flex items-center justify-center bg-black/80 backdrop-blur-sm p-4"
                            x-on:click="zoomed = false"
                            x-on:keydown.escape.window="zoomed = false"
                            style="display: flex;">
                            <div class="relative max-w-4xl max-h-[90vh]" x-on:click.stop>
                                <img src="{{ asset('storage/' . $viewingOrder->image) }}" alt="Фото заявки" class="max-w-full max-h-[90vh] object-contain rounded-lg shadow-2xl" >
                                <button type="button" x-on:click="zoomed = false" class="absolute -top-3 -right-3 w-8 h-8 bg-white text-gray-800 rounded-full shadow-lg flex items-center justify-center hover:bg-gray-200 transition">
                                    <i class="fas fa-times text-sm"></i>
                                </button>
                            </div>
                        </div>
                    </div>
                </div>
                @endif

                {{-- Смена категории (мастер) --}}
                <div>
                    <p class="text-xs text-gray-500 uppercase font-semibold mb-2">Категория</p>
                    <div class="flex gap-2">
                        <select wire:model.live="editOrderCategoryId" class="flex-1 px-3 py-2 border border-gray-300 rounded-md shadow-sm text-sm focus:outline-none focus:ring-2 focus:ring-blue-500">
                            <option value="">Без категории</option>
                            @foreach(\App\Models\Category::orderBy('title')->get() as $cat)
                                <option wire:key="cat-{{ $loop->iteration }}" value="{{ $cat->id }}" @selected($viewingOrder->category_id === $cat->id)>{{ $cat->title }}</option>
                            @endforeach
                        </select>
                        <button wire:click="changeOrderCategory({{ $viewingOrder->id }})" class="px-4 py-2 bg-blue-600 hover:bg-blue-700 text-white rounded-md font-medium text-sm transition">
                            <i class="fas fa-edit mr-1"></i> Сменить
                        </button>
                    </div>
                </div>

                <div class="flex gap-2 pt-2 border-t">
                    @if(!$viewingOrder->user_exec)
                        <button wire:click="completeOrder({{ $viewingOrder->id }})" wire:target="completeOrder({{ $viewingOrder->id }})" wire:loading.attr="disabled" class="flex-1 px-4 py-2 bg-emerald-600 hover:bg-emerald-700 text-white rounded-md font-medium text-sm transition">
                            <i class="fas fa-check mr-1"></i> Отметить выполненной
                        </button>
                    @else
                        <div class="flex-1 px-4 py-2 bg-emerald-50 text-emerald-700 rounded-md font-medium text-sm text-center">
                            <i class="fas fa-check-circle mr-1"></i> Выполнена: {{ $viewingOrder->userExec?->name ?? '—' }}{{ $viewingOrder->completed_at ? ' (' . $viewingOrder->completed_at->translatedFormat('d.m.Y H:i') . ')' : '' }}
                        </div>
                    @endif
                    {{-- Редактировать — только автору --}}
                    @if($viewingOrder->user_id_req === auth()->id() || auth()->user()?->role === 'admin')
                        <button wire:click="editOrder({{ $viewingOrder->id }})" class="px-4 py-2 bg-blue-600 hover:bg-blue-700 text-white rounded-md font-medium text-sm transition">
                            <i class="fas fa-edit mr-1"></i> Редактировать
                        </button>
                        <button wire:click="deleteOrder({{ $viewingOrder->id }})" wire:confirm="Удалить заявку?" class="px-4 py-2 bg-red-500 hover:bg-red-600 text-white rounded-md font-medium text-sm transition">
                            <i class="fas fa-trash mr-1"></i> Удалить
                        </button>
                    @else
                        <span class="px-4 py-2 bg-gray-100 text-gray-400 rounded-md font-medium text-sm cursor-not-allowed" title="Редактировать/удалить может только автор заявки">
                            <i class="fas fa-lock mr-1"></i> Только автор
                        </span>
                    @endif
                </div>
            </div>
            @endif
        </div>
    </div>
</div>