<div class="min-h-screen bg-slate-100">

    {{-- Sidebar — фиксированный на всю высоту экрана --}}
    <aside class="w-64 bg-slate-900 text-white fixed top-0 left-0 h-screen z-50 flex flex-col overflow-hidden">
        <div class="p-4 border-b border-slate-700">
            <h1 class="text-lg font-bold uppercase tracking-wider">Администрирование</h1>
            <p class="text-xs text-slate-400 mt-1">SiMqa — управление системой</p>
        </div>

        <nav class="p-2 space-y-1">
            <button wire:click="setTab('users')"
                class="w-full text-left px-4 py-2 rounded-md font-semibold uppercase text-sm transition @if($activeTab === 'users') bg-emerald-600 text-white @else text-slate-300 hover:bg-slate-800 @endif">
                Пользователи
            </button>
            <button wire:click="setTab('models')"
                class="w-full text-left px-4 py-2 rounded-md font-semibold uppercase text-sm transition @if($activeTab === 'models') bg-emerald-600 text-white @else text-slate-300 hover:bg-slate-800 @endif">
                Модели оборудования
            </button>
            <button wire:click="setTab('statuses')"
                class="w-full text-left px-4 py-2 rounded-md font-semibold uppercase text-sm transition @if($activeTab === 'statuses') bg-emerald-600 text-white @else text-slate-300 hover:bg-slate-800 @endif">
                Статусы
            </button>
            <button wire:click="setTab('settings')"
                class="w-full text-left px-4 py-2 rounded-md font-semibold uppercase text-sm transition @if($activeTab === 'settings') bg-emerald-600 text-white @else text-slate-300 hover:bg-slate-800 @endif">
                Настройки
            </button>
            <button wire:click="setTab('references')"
                class="w-full text-left px-4 py-2 rounded-md font-semibold uppercase text-sm transition @if($activeTab === 'references') bg-emerald-600 text-white @else text-slate-300 hover:bg-slate-800 @endif">
                Справочники
            </button>
        </nav>

        <div class="sticky bottom-0 w-full p-4 border-t border-slate-700 bg-slate-900">
            <form action="{{ route('logout') }}" method="POST">
                @csrf
                <button type="submit" class="block w-full text-center text-xs text-slate-300 hover:text-white font-semibold uppercase tracking-wider transition py-2 rounded-md hover:bg-slate-700">
                    ← Выход
                </button>
            </form>
        </div>
    </aside>

    {{-- Main content — смещён вправо на ширину sidebar (310px) --}}
    <main style="margin-left: 310px;" class="min-h-screen p-6">

        {{-- === ВКЛАДКА: ПОЛЬЗОВАТЕЛИ === --}}
        @if($activeTab === 'users')
            <div class="space-y-6">
                <div class="flex justify-between items-center">
                    <h2 class="text-2xl font-bold text-gray-800">Пользователи системы</h2>
                    <button wire:click="openCreateUserModal"
                        class="px-4 py-2 bg-emerald-600 text-white rounded-md font-semibold uppercase text-sm hover:bg-emerald-700 transition whitespace-nowrap">
                        + Добавить пользователя
                    </button>
                </div>

                <div class="bg-white rounded-xl border shadow-sm overflow-hidden">
                    <div class="overflow-x-auto">
                        <table class="w-full text-sm">
                            <thead class="bg-slate-50 border-b">
                                <tr>
                                    <th class="text-left p-3 font-semibold text-gray-600">Имя</th>
                                    <th class="text-left p-3 font-semibold text-gray-600">Email</th>
                                    <th class="text-left p-3 font-semibold text-gray-600">Роль</th>
                                    <th class="text-left p-3 font-semibold text-gray-600">Должность</th>
                                    <th class="text-right p-3 font-semibold text-gray-600">Действия</th>
                                </tr>
                            </thead>
                            <tbody>
                                @foreach($users as $user)
                                    <tr class="border-b hover:bg-slate-50">
                                        <td class="p-3 font-medium text-gray-800">{{ $user->name }}</td>
                                        <td class="p-3 text-gray-600">{{ $user->email }}</td>
                                        <td class="p-3">
                                            <span class="px-2 py-0.5 text-xs rounded-full
                                                @if($user->role === 'admin') bg-red-100 text-red-700
                                                @elseif($user->role === 'maintenance') bg-amber-100 text-amber-700
                                                @else bg-emerald-100 text-emerald-700 @endif">
                                                {{ $roles[$user->role] ?? $user->role }}
                                            </span>
                                        </td>
                                        <td class="p-3 text-gray-600">{{ $positions[$user->position] ?? $user->position }}</td>
                                        <td class="p-3 text-right whitespace-nowrap">
                                            <button wire:click="openEditUserModal({{ $user->id }})"
                                                class="text-blue-600 hover:text-blue-800 text-xs font-semibold uppercase mr-2">
                                                Изменить
                                            </button>
                                            <button wire:click="deleteUser({{ $user->id }})"
                                                wire:confirm="Удалить пользователя {{ $user->name }}?"
                                                class="text-red-600 hover:text-red-800 text-xs font-semibold uppercase">
                                                Удалить
                                            </button>
                                        </td>
                                    </tr>
                                @endforeach
                            </tbody>
                        </table>
                    </div>
                </div>
            </div>
        @endif

        {{-- === ВКЛАДКА: МОДЕЛИ ОБОРУДОВАНИЯ === --}}
        @if($activeTab === 'models')
            <div class="space-y-6">
                <div class="flex justify-between items-center">
                    <h2 class="text-2xl font-bold text-gray-800">Модели самосвалов</h2>
                    <button wire:click="openCreateModelModal"
                        class="px-4 py-2 bg-emerald-600 text-white rounded-md font-semibold uppercase text-sm hover:bg-emerald-700 transition whitespace-nowrap">
                        + Добавить модель
                    </button>
                </div>

                <div class="bg-white rounded-xl border shadow-sm overflow-hidden">
                    <div class="overflow-x-auto">
                        <table class="w-full text-sm">
                            <thead class="bg-slate-50 border-b">
                                <tr>
                                    <th class="text-left p-3 font-semibold text-gray-600">Бренд</th>
                                    <th class="text-left p-3 font-semibold text-gray-600">Модель</th>
                                    <th class="text-left p-3 font-semibold text-gray-600">Полное название</th>
                                    <th class="text-left p-3 font-semibold text-gray-600">Грузоподъём.</th>
                                    <th class="text-left p-3 font-semibold text-gray-600">Объём бака</th>
                                    <th class="text-left p-3 font-semibold text-gray-600">Расход</th>
                                    <th class="text-right p-3 font-semibold text-gray-600">Действия</th>
                                </tr>
                            </thead>
                            <tbody>
                                @foreach($truckModels as $model)
                                    <tr class="border-b hover:bg-slate-50">
                                        <td class="p-3 font-medium text-gray-800">{{ $model->brand }}</td>
                                        <td class="p-3 text-gray-600">{{ $model->model }}</td>
                                        <td class="p-3 text-gray-600">{{ $model->full_name }}</td>
                                        <td class="p-3 text-gray-600">{{ $model->load_capacity }} т</td>
                                        <td class="p-3 text-gray-600">{{ $model->fuel_capacity }} л</td>
                                        <td class="p-3 text-gray-600">{{ $model->fuel_consumption }} л/100км</td>
                                        <td class="p-3 text-right whitespace-nowrap">
                                            <button wire:click="openEditModelModal({{ $model->id }})"
                                                class="text-blue-600 hover:text-blue-800 text-xs font-semibold uppercase mr-2">
                                                Изменить
                                            </button>
                                            <button wire:click="deleteModel({{ $model->id }})"
                                                wire:confirm="Удалить модель {{ $model->full_name }}?"
                                                class="text-red-600 hover:text-red-800 text-xs font-semibold uppercase">
                                                Удалить
                                            </button>
                                        </td>
                                    </tr>
                                @endforeach
                            </tbody>
                        </table>
                    </div>
                </div>
            </div>
        @endif

        {{-- === ВКЛАДКА: СТАТУСЫ === --}}
        @if($activeTab === 'statuses')
            <div class="space-y-6">
                <h2 class="text-2xl font-bold text-gray-800">Статусы и типы</h2>
                <p class="text-sm text-gray-500">Статусы забоя — полное управление (добавить, изменить, деактивировать).</p>

                @if(empty($minerStatusesReady))
                <div class="bg-amber-50 border-l-4 border-amber-500 p-4 rounded text-sm text-amber-800">
                    <p class="font-semibold">Таблица <code>miner_statuses</code> ещё не создана.</p>
                    <p class="mt-1">Статусы показываются встроенными (только просмотр). Чтобы включить добавление, изменение и скрытие — выполните в консоли проекта:</p>
                    <pre class="mt-2 bg-amber-100 rounded px-3 py-2 text-xs font-mono">php artisan migrate</pre>
                </div>
                @endif

                {{-- === СТАТУСЫ ЗАБОЯ (полный CRUD) === --}}
                <div class="bg-white rounded-xl border-2 border-emerald-300 shadow-sm overflow-hidden">
                    <div class="p-4 border-b bg-emerald-50 flex flex-wrap items-center justify-between gap-2">
                        <div>
                            <h3 class="font-bold text-gray-800 uppercase text-sm">Статусы забоя ({{ $minerStatuses->count() }})</h3>
                            <p class="text-xs text-gray-500 mt-0.5">Хранятся в БД. Новые статусы создаются категории «Плановая остановка» и наследуют поведение.</p>
                        </div>
                        <button wire:click="openCreateStatusModal"
                            @if(empty($minerStatusesReady)) disabled @endif
                            class="px-3 py-2 bg-emerald-600 text-white rounded-md font-semibold uppercase text-xs hover:bg-emerald-700 whitespace-nowrap @if(empty($minerStatusesReady)) opacity-50 cursor-not-allowed @endif">
                            + Добавить статус
                        </button>
                    </div>
                    <div class="overflow-x-auto">
                        <table class="w-full text-sm">
                            <thead class="bg-slate-50 border-b">
                                <tr>
                                    <th class="text-left p-3 font-semibold text-gray-600">Название</th>
                                    <th class="text-left p-3 font-semibold text-gray-600">Категория</th>
                                    <th class="text-left p-3 font-semibold text-gray-600">Цвет</th>
                                    <th class="text-left p-3 font-semibold text-gray-600">Пор.</th>
                                    <th class="text-left p-3 font-semibold text-gray-600">Забоев</th>
                                    <th class="text-left p-3 font-semibold text-gray-600">Активен</th>
                                    <th class="text-right p-3 font-semibold text-gray-600">Действия</th>
                                </tr>
                            </thead>
                            <tbody>
                                @foreach($minerStatuses as $row)
                                    <tr class="border-b hover:bg-slate-50 {{ !$row->is_active ? 'opacity-50' : '' }}">
                                        <td class="p-3 font-medium text-gray-800">
                                            {{ $row->label }}
                                            @if($row->is_system)<span class="ml-1 text-[10px]" title="Системный — защищён от деактивации">🔒</span>@endif
                                        </td>
                                        <td class="p-3"><span class="text-xs text-gray-600">{{ $statusCategories[$row->category] ?? $row->category }}</span></td>
                                        <td class="p-3"><span class="inline-block px-2 py-0.5 text-xs rounded text-white {{ \App\Models\MinerStatus::BADGE_COLORS[$row->badge_color] ?? 'bg-slate-500' }}">{{ $row->label }}</span></td>
                                        <td class="p-3 text-gray-500">{{ $row->sort_order }}</td>
                                        <td class="p-3 text-gray-700">{{ $row->miners_count }}</td>
                                        <td class="p-3">
                                            @if($row->is_active)
                                                <span class="text-emerald-600 font-semibold text-xs">✓ Активен</span>
                                            @else
                                                <span class="text-red-500 font-semibold text-xs">✗ Скрыт</span>
                                            @endif
                                        </td>
                                        <td class="p-3 text-right whitespace-nowrap">
                                            @if(!empty($minerStatusesReady))
                                                <button wire:click="openEditStatusModal({{ $row->id }})" class="text-blue-600 hover:text-blue-800 text-xs font-semibold mr-2">Изменить</button>
                                                @if(!$row->is_system)
                                                    <button wire:click="toggleMinerStatusActive({{ $row->id }})" wire:target="toggleMinerStatusActive({{ $row->id }})" wire:loading.attr="disabled"
                                                        class="text-xs font-semibold {{ $row->is_active ? 'text-amber-600 hover:text-amber-800' : 'text-emerald-600 hover:text-emerald-800' }}">
                                                        {{ $row->is_active ? 'Скрыть' : 'Показать' }}
                                                    </button>
                                                @else
                                                    <span class="text-xs text-gray-400">—</span>
                                                @endif
                                            @else
                                                <span class="text-xs text-gray-400">только просмотр</span>
                                            @endif
                                        </td>
                                    </tr>
                                @endforeach
                            </tbody>
                        </table>
                    </div>
                </div>

                {{-- Информация --}}
                <div class="bg-blue-50 border-l-4 border-blue-500 p-4 rounded text-sm text-blue-700">
                    <p class="font-semibold mb-1">Статусы забоя настраиваются прямо здесь</p>
                    <p>Статусы забоя хранятся в БД ({{ $minerStatuses->count() }} шт.): название, цвет, порядок, активность. Новые статусы создаются категории «Плановая остановка» — самосвалы в пути доезжают до забоя, новые не назначаются, водитель получает уведомление. 🔒 — системные статусы (active, breakdown), их нельзя деактивировать: на их кодах завязано поведение.</p>
                </div>
            </div>
        @endif

        {{-- === ВКЛАДКА: НАСТРОЙКИ === --}}
        @if($activeTab === 'settings')
            <div class="space-y-6">
                <div class="flex items-center justify-between">
                    <h2 class="text-2xl font-bold text-gray-800">Системные настройки</h2>
                    <button wire:click="saveSettings" wire:target="saveSettings" wire:loading.attr="disabled"
                        class="inline-flex items-center px-5 py-2.5 bg-emerald-600 hover:bg-emerald-700 disabled:opacity-50 text-white rounded-lg font-semibold text-sm uppercase tracking-wider transition">
                        <span wire:target="saveSettings" wire:loading.remove>Сохранить настройки</span>
                        <span wire:target="saveSettings" wire:loading>Сохранение…</span>
                    </button>
                </div>

                {{-- Перегрузка --}}
                <section class="bg-white rounded-xl border shadow-sm p-6">
                    <h3 class="text-lg font-semibold text-gray-800">Пороги перегруженности</h3>
                    <p class="text-sm text-gray-500 mb-4">Сколько самосвалов в ожидании считается перегрузкой забоя/зоны.</p>
                    <div class="grid grid-cols-1 md:grid-cols-2 gap-4">
                        <label class="block">
                            <span class="text-sm font-medium text-gray-700">Ожидоние погрузки, самосвалов</span>
                            <input type="number" wire:model="settings.miner_overload_threshold" min="1" class="mt-1 block w-full rounded-md border-gray-300 shadow-sm focus:border-emerald-500 focus:ring-emerald-500">
                        </label>
                        <label class="block">
                            <span class="text-sm font-medium text-gray-700">Ожидание разгрузки, самосвалов</span>
                            <input type="number" wire:model="settings.zone_overload_threshold" min="1" class="mt-1 block w-full rounded-md border-gray-300 shadow-sm focus:border-emerald-500 focus:ring-emerald-500">
                        </label>
                    </div>
                </section>

                {{-- Сервисные посты и ТО --}}
                <section class="bg-white rounded-xl border shadow-sm p-6">
                    <h3 class="text-lg font-semibold text-gray-800">Сервисные посты и ТО</h3>
                    <p class="text-sm text-gray-500 mb-4">Количество постов и интервалы техобслуживания.</p>
                    <div class="grid grid-cols-1 md:grid-cols-3 gap-4">
                        <label class="block">
                            <span class="text-sm font-medium text-gray-700">Постов заправки</span>
                            <input type="number" wire:model="settings.fueling_posts_count" min="0" class="mt-1 block w-full rounded-md border-gray-300 shadow-sm focus:border-emerald-500 focus:ring-emerald-500">
                        </label>
                        <label class="block">
                            <span class="text-sm font-medium text-gray-700">Постов ТО</span>
                            <input type="number" wire:model="settings.maintenance_posts_count" min="0" class="mt-1 block w-full rounded-md border-gray-300 shadow-sm focus:border-emerald-500 focus:ring-emerald-500">
                        </label>
                        <label class="block">
                            <span class="text-sm font-medium text-gray-700">Постов шиномонтажа</span>
                            <input type="number" wire:model="settings.tire_service_posts_count" min="0" class="mt-1 block w-full rounded-md border-gray-300 shadow-sm focus:border-emerald-500 focus:ring-emerald-500">
                        </label>
                        <label class="block">
                            <span class="text-sm font-medium text-gray-700">Интервал ТО-1, мото-часы</span>
                            <input type="number" wire:model="settings.to1_interval_hours" min="1" class="mt-1 block w-full rounded-md border-gray-300 shadow-sm focus:border-emerald-500 focus:ring-emerald-500">
                        </label>
                        <label class="block">
                            <span class="text-sm font-medium text-gray-700">Интервал ТО-2, мото-часы</span>
                            <input type="number" wire:model="settings.to2_interval_hours" min="1" class="mt-1 block w-full rounded-md border-gray-300 shadow-sm focus:border-emerald-500 focus:ring-emerald-500">
                        </label>
                        <label class="block">
                            <span class="text-sm font-medium text-gray-700">Коэффициент пустых пробегов</span>
                            <input type="number" step="0.1" wire:model="settings.empty_run_coefficient" min="0" class="mt-1 block w-full rounded-md border-gray-300 shadow-sm focus:border-emerald-500 focus:ring-emerald-500">
                        </label>
                    </div>
                </section>

                {{-- Буферы обслуживания --}}
                <section class="bg-white rounded-xl border shadow-sm p-6">
                    <h3 class="text-lg font-semibold text-gray-800">Буферы обслуживания</h3>
                    <p class="text-sm text-gray-500 mb-4">Когда отправлять самосвал на обслуживание заранее.</p>
                    <div class="grid grid-cols-1 md:grid-cols-2 gap-4">
                        <label class="block">
                            <span class="text-sm font-medium text-gray-700">Буфер ТО, мото-часы до наступления срока</span>
                            <input type="number" wire:model="settings.service_to_buffer_hours" min="0" class="mt-1 block w-full rounded-md border-gray-300 shadow-sm focus:border-emerald-500 focus:ring-emerald-500">
                        </label>
                        <label class="block">
                            <span class="text-sm font-medium text-gray-700">Буфер заправки, % остатка топлива</span>
                            <input type="number" wire:model="settings.service_fueling_buffer_percent" min="0" max="100" class="mt-1 block w-full rounded-md border-gray-300 shadow-sm focus:border-emerald-500 focus:ring-emerald-500">
                        </label>
                    </div>
                </section>

                {{-- Аналитика --}}
                <section class="bg-white rounded-xl border shadow-sm p-6">
                    <h3 class="text-lg font-semibold text-gray-800">Аналитика</h3>
                    <p class="text-sm text-gray-500 mb-4">Порог срабатывания алерта по среднему расстоянию перевозки за смену.</p>
                    <div class="grid grid-cols-1 md:grid-cols-2 gap-4">
                        <label class="block">
                            <span class="text-sm font-medium text-gray-700">Среднее расстояние за смену, км (1–50)</span>
                            <input type="number" step="0.1" wire:model="settings.avg_distance_threshold" min="1" max="50" class="mt-1 block w-full rounded-md border-gray-300 shadow-sm focus:border-emerald-500 focus:ring-emerald-500">
                        </label>
                    </div>
                </section>

                {{-- Объёмы сосудов и плотность (конверсия единиц) --}}
                <section class="bg-white rounded-xl border shadow-sm p-6">
                    <h3 class="text-lg font-semibold text-gray-800">Объёмы сосудов и плотность</h3>
                    <p class="text-sm text-gray-500 mb-4">
                        Параметры конверсии для VolumeConverter: вертушки/рейсы — единица отображения (в БД объёмы в м³);
                        плотность — для пересчёта массы рейса (тонны) в объём хранения (м³) при завершении рейса.
                        Меняются без правки кода; для vessels миграция данных не нужна.
                    </p>
                    <div class="grid grid-cols-1 md:grid-cols-3 gap-4">
                        <label class="block">
                            <span class="text-sm font-medium text-gray-700">Объём вертушки, м³ (10–5000)</span>
                            <input type="number" step="0.1" wire:model="settings.vertushka_volume_m3" min="10" max="5000" class="mt-1 block w-full rounded-md border-gray-300 shadow-sm focus:border-emerald-500 focus:ring-emerald-500">
                            <span class="text-xs text-gray-400 mt-1">Дефолт 380. Колонки «Текущ. (верт.)» / «Вмест. (верт.)» у мастера и в отвалax.</span>
                        </label>
                        <label class="block">
                            <span class="text-sm font-medium text-gray-700">Объём рейса грузовика, м³ (1–500)</span>
                            <input type="number" step="0.1" wire:model="settings.truck_trip_volume_m3" min="1" max="500" class="mt-1 block w-full rounded-md border-gray-300 shadow-sm focus:border-emerald-500 focus:ring-emerald-500">
                            <span class="text-xs text-gray-400 mt-1">Дефолт 33 (≈ БелАЗ-75131 рудой). Зарезервировано для «рейсов».</span>
                        </label>
                        <label class="block">
                            <span class="text-sm font-medium text-gray-700">Плотность породы по умолчанию, т/м³ (0.5–8)</span>
                            <input type="number" step="0.1" wire:model="settings.default_rock_density" min="0.5" max="8" class="mt-1 block w-full rounded-md border-gray-300 shadow-sm focus:border-emerald-500 focus:ring-emerald-500">
                            <span class="text-xs text-gray-400 mt-1">Дефолт 2.7. Fallback для tons→м³ если у породы не задана density (основная — в разделе «Породы»).</span>
                        </label>
                    </div>
                </section>

                {{-- Нижняя панель сохранения — кнопка под рукой после прокрутки всех настроек --}}
                <div class="flex flex-col sm:flex-row sm:items-center justify-end gap-3 bg-white rounded-xl border shadow-sm p-4 sticky bottom-2">
                    <span class="text-xs text-gray-400">Применяется при следующем расчёте маршрутов; открытые панели диспетчера обновятся после перезагрузки страницы.</span>
                    <button wire:click="saveSettings" wire:target="saveSettings" wire:loading.attr="disabled"
                        class="inline-flex items-center px-5 py-2.5 bg-emerald-600 hover:bg-emerald-700 disabled:opacity-60 text-white rounded-lg font-semibold text-sm uppercase tracking-wider shadow-sm transition whitespace-nowrap">
                        <span wire:target="saveSettings" wire:loading.remove>Сохранить и применить</span>
                        <span wire:target="saveSettings" wire:loading>Сохранение…</span>
                    </button>
                </div>
            </div>
        @endif

        {{-- === ВКЛАДКА: СПРАВОЧНИКИ === --}}
        @if($activeTab === 'references')
            <div class="space-y-6">
                <h2 class="text-2xl font-bold text-gray-800">Справочники</h2>

                {{-- Сводные счётчики по каталогам --}}
                <div class="grid grid-cols-2 md:grid-cols-4 lg:grid-cols-8 gap-3">
                    @foreach([
                        ['rocks','Породы'],
                        ['categories','Категории'],
                        ['sets','Расходники'],
                        ['dumps','Отвалы'],
                        ['truckModels','Модели самосвалов'],
                        ['miners','Забои'],
                        ['trucks','Самосвалы'],
                        ['servicePosts','Сервисные посты'],
                    ] as [$ckey,$clabel])
                        <div class="bg-white rounded-xl border shadow-sm p-4 text-center">
                            <div class="text-2xl font-bold text-emerald-600">{{ $refCounts[$ckey] ?? 0 }}</div>
                            <div class="text-xs text-gray-500 mt-1">{{ $clabel }}</div>
                        </div>
                    @endforeach
                </div>

                {{-- Породы --}}
                <section class="bg-white rounded-xl border shadow-sm overflow-hidden">
                    <div class="px-5 py-3 border-b bg-slate-50 flex flex-wrap items-center justify-between gap-3">
                        <h3 class="font-semibold text-gray-800">Породы <span class="text-xs font-normal text-gray-500">· {{ $refCounts['rocks'] ?? 0 }}</span></h3>
                        <div class="flex items-center gap-2">
                            <input type="text" wire:model="newRockName" placeholder="Новая порода" class="border-gray-300 rounded-md shadow-sm py-1.5 text-sm w-48 @error('newRockName') border-red-500 @enderror">
                            <button wire:click="addRock" class="px-3 py-1.5 bg-emerald-600 hover:bg-emerald-700 text-white rounded-md text-xs font-semibold uppercase">Добавить</button>
                        </div>
                    </div>
                    @error('newRockName') <p class="px-5 py-1 text-red-500 text-xs">{{ $message }}</p> @enderror
                    <table class="w-full text-sm">
                        <thead class="bg-slate-100 text-gray-600 text-left">
                            <tr><th class="px-5 py-2 w-20">ID</th><th class="px-5 py-2">Название</th><th class="px-5 py-2 w-24 text-center">Действия</th></tr>
                        </thead>
                        <tbody class="divide-y divide-slate-100">
                            @forelse($rocks as $rock)
                                <tr class="hover:bg-slate-50">
                                    <td class="px-5 py-2 text-gray-500">{{ $rock->id }}</td>
                                    <td class="px-5 py-2"><input type="text" wire:change="updateRock({{ $rock->id }}, $event.target.value)" value="{{ $rock->name_rock }}" class="w-full border-transparent hover:border-gray-300 focus:border-emerald-500 rounded-md py-1 text-sm font-medium text-gray-800"></td>
                                    <td class="px-5 py-2 text-center">
                                        <button wire:click="deleteRock({{ $rock->id }})" wire:confirm="Удалить породу?" class="text-red-400 hover:text-red-600" title="Удалить"><i class="fas fa-trash-alt"></i></button>
                                    </td>
                                </tr>
                            @empty
                                <tr><td colspan="3" class="px-5 py-6 text-center text-gray-400">Нет записей</td></tr>
                            @endforelse
                        </tbody>
                    </table>
                </section>

                {{-- Цепочки fallback по породам (полный CRUD, таблица rock_fallback_chains) --}}
                <section class="bg-white rounded-xl border-2 border-emerald-300 shadow-sm overflow-hidden">
                    <div class="px-5 py-3 border-b bg-emerald-50 flex flex-wrap items-center justify-between gap-3">
                        <div>
                            <h3 class="font-semibold text-gray-800 uppercase text-sm">Цепочки fallback по породам <span class="text-xs font-normal text-gray-500 normal-case">· {{ $rockFallbackChains->count() }}</span></h3>
                            <p class="text-xs text-gray-500 mt-0.5">При недоступности зоны с нужной породой самосвал перенаправляется на зону с породой худшего качества («в худшее можно добавить лучшее»). Хранятся в БД, управляются здесь. Применяются и при первичном назначении, и при перегрузке зоны.</p>
                        </div>
                        <button wire:click="openCreateFallbackModal"
                            @if(empty($rockFallbackChainsReady)) disabled @endif
                            class="px-3 py-2 bg-emerald-600 text-white rounded-md font-semibold uppercase text-xs hover:bg-emerald-700 whitespace-nowrap @if(empty($rockFallbackChainsReady)) opacity-50 cursor-not-allowed @endif">
                            + Добавить цепочку
                        </button>
                    </div>

                    @if(empty($rockFallbackChainsReady))
                    <div class="bg-amber-50 border-l-4 border-amber-500 p-3 text-sm text-amber-800">
                        Таблица <code>rock_fallback_chains</code> ещё не создана. Выполните <code class="bg-amber-100 px-1 rounded">php artisan migrate</code> — до этого цепочки показываются встроенными (только просмотр).
                    </div>
                    @endif

                    <div class="overflow-x-auto">
                        <table class="w-full text-sm">
                            <thead class="bg-slate-50 border-b">
                                <tr>
                                    <th class="text-left p-3 font-semibold text-gray-600">Исходная порода</th>
                                    <th class="text-left p-3 font-semibold text-gray-600">Цепочка допустимых (по приоритету)</th>
                                    <th class="text-left p-3 font-semibold text-gray-600">Активна</th>
                                    <th class="text-right p-3 font-semibold text-gray-600">Действия</th>
                                </tr>
                            </thead>
                            <tbody>
                                @forelse($rockFallbackChains as $row)
                                    <tr class="border-b hover:bg-slate-50 {{ !$row->is_active ? 'opacity-50' : '' }}">
                                        <td class="p-3"><span class="px-2 py-0.5 bg-emerald-100 text-emerald-700 rounded font-semibold">{{ $row->primary_rock }}</span></td>
                                        <td class="p-3">
                                            @foreach(($row->fallback_rocks ?? []) as $i => $rockName)
                                                @if($i > 0)<i class="fas fa-arrow-right text-gray-400 text-xs mx-1"></i>@endif
                                                <span class="px-2 py-0.5 {{ $i === 0 ? 'bg-slate-200 text-slate-800 font-semibold' : 'bg-slate-100 text-slate-600' }} rounded">{{ $rockName }}</span>
                                            @endforeach
                                        </td>
                                        <td class="p-3">
                                            @if($row->is_active)<span class="text-emerald-600 font-semibold text-xs">✓ Активна</span>@else<span class="text-red-500 font-semibold text-xs">✗ Скрыта</span>@endif
                                        </td>
                                        <td class="p-3 text-right whitespace-nowrap">
                                            @if(!empty($rockFallbackChainsReady))
                                                <button wire:click="openEditFallbackModal({{ $row->id }})" class="text-blue-600 hover:text-blue-800 text-xs font-semibold mr-2">Изменить</button>
                                                <button wire:click="toggleRockFallbackChainActive({{ $row->id }})" class="text-xs font-semibold mr-2 {{ $row->is_active ? 'text-amber-600 hover:text-amber-800' : 'text-emerald-600 hover:text-emerald-800' }}">{{ $row->is_active ? 'Скрыть' : 'Показать' }}</button>
                                                <button wire:click="deleteRockFallbackChain({{ $row->id }})" wire:confirm="Удалить цепочку для «{{ $row->primary_rock }}»?" class="text-red-500 hover:text-red-700 text-xs font-semibold">Удалить</button>
                                            @else
                                                <span class="text-xs text-gray-400">только просмотр</span>
                                            @endif
                                        </td>
                                    </tr>
                                @empty
                                    <tr><td colspan="4" class="p-6 text-center text-gray-400">Цепочки не настроены. Нажмите «Добавить цепочку».</td></tr>
                                @endforelse
                            </tbody>
                        </table>
                    </div>
                </section>

                {{-- Показатели качества руды (per-rock CRUD, таблица quality_metrics) --}}
                <section class="bg-white rounded-xl border-2 border-sky-300 shadow-sm overflow-hidden">
                    <div class="px-5 py-3 border-b bg-sky-50">
                        <h3 class="font-semibold text-gray-800 uppercase text-sm">Показатели качества руды <span class="text-xs font-normal text-gray-500 normal-case">· per-rock</span></h3>
                        <p class="text-xs text-gray-500 mt-0.5">У каждой породы — свой набор показателей. Выберите породу, включите контроль качества, затем добавляйте/изменяйте/отключайте показатели. Вскрыша без показателей → качество не учитывается (маршрутизация как обычно). «Направление»: полезный компонент (больше = лучше) или вредная примесь (меньше = лучше). «Важность» — вес показателя в общем коэффициенте (Fe=3, S=1 → Fe весомее втрое). «Чувствительность» — сила реакции на отклонение (0.1 = вялая, 1.0 = резкая). «Мёртвая зона» — меньшие отклонения игнорируются, чтобы не «дёргать» приоритет на мелких колебаниях.</p>
                    </div>

                    {{-- Селектор породы + мастер-переключатель quality_controlled --}}
                    <div class="px-5 py-3 border-b bg-white flex flex-wrap items-center gap-3">
                        <label class="text-sm font-semibold text-gray-700">Порода:</label>
                        <select wire:model.live="qmRockId" class="border-gray-300 rounded-md shadow-sm py-2 px-3 text-sm min-w-[220px]">
                            <option value="">— выберите породу —</option>
                            @foreach($qualityControlRocks as $rock)
                                <option value="{{ $rock->id }}">{{ $rock->name_rock }}{{ $rock->quality_controlled ? ' ✓' : '' }}</option>
                            @endforeach
                        </select>
                        @if($selectedQualityRock)
                            <button wire:click="toggleRockQualityControlled({{ $selectedQualityRock->id }})"
                                class="px-3 py-2 rounded-md font-semibold uppercase text-xs whitespace-nowrap {{ $selectedQualityRock->quality_controlled ? 'bg-amber-100 text-amber-700 hover:bg-amber-200' : 'bg-emerald-600 text-white hover:bg-emerald-700' }}">
                                {{ $selectedQualityRock->quality_controlled ? 'Выключить контроль' : 'Включить контроль качества' }}
                            </button>
                            @if($selectedQualityRock->quality_controlled)
                                <span class="text-xs text-emerald-600 font-semibold">✓ Контроль включён — K_q применяется</span>
                            @else
                                <span class="text-xs text-gray-400">Контроль выключен — K_q = 1 для этой породы</span>
                            @endif
                        @endif
                    </div>

                    @if(empty($qualityMetricsReady))
                    <div class="bg-amber-50 border-l-4 border-amber-500 p-3 text-sm text-amber-800">
                        Таблица <code>quality_metrics</code> ещё не создана. Выполните <code class="bg-amber-100 px-1 rounded">php artisan migrate</code>.
                    </div>
                    @endif

                    @if($selectedQualityRock && $selectedQualityRock->quality_controlled && !empty($qualityMetricsReady))
                        <div class="px-5 py-3 border-b bg-sky-50 flex justify-end">
                            <button wire:click="openCreateQualityMetricModal"
                                class="px-3 py-2 bg-sky-600 text-white rounded-md font-semibold uppercase text-xs hover:bg-sky-700 whitespace-nowrap">
                                + Добавить показатель для «{{ $selectedQualityRock->name_rock }}»
                            </button>
                        </div>
                        <div class="overflow-x-auto">
                            <table class="w-full text-sm">
                                <thead class="bg-slate-50 border-b">
                                    <tr>
                                        <th class="text-left p-3 font-semibold text-gray-600">Ключ</th>
                                        <th class="text-left p-3 font-semibold text-gray-600">Подпись</th>
                                        <th class="text-left p-3 font-semibold text-gray-600">Направление</th>
                                        <th class="text-left p-3 font-semibold text-gray-600">Ед.</th>
                                        <th class="text-left p-3 font-semibold text-gray-600">Цель (дефолт)</th>
                                        <th class="text-left p-3 font-semibold text-gray-600">Коридор ±</th>
                                        <th class="text-left p-3 font-semibold text-gray-600" title="Вес показателя в общем коэффициенте (1 = равный с другими, 3 = втрое важнее)">Важность</th>
                                        <th class="text-left p-3 font-semibold text-gray-600" title="Сила реакции на отклонение (0.1 = вялая, 1.0 = резкая)">Чувствит.</th>
                                        <th class="text-left p-3 font-semibold text-gray-600" title="Меньшие отклонения игнорируются (доля коридора, 0.3 = 30%)">Мёртвая зона</th>
                                        <th class="text-left p-3 font-semibold text-gray-600">Активен</th>
                                        <th class="text-right p-3 font-semibold text-gray-600">Действия</th>
                                    </tr>
                                </thead>
                                <tbody>
                                    @forelse($qualityMetrics as $row)
                                        <tr class="border-b hover:bg-slate-50 {{ !$row->is_active ? 'opacity-50' : '' }}">
                                            <td class="p-3"><code class="px-2 py-0.5 bg-sky-100 text-sky-700 rounded font-semibold">{{ $row->key }}</code></td>
                                            <td class="p-3 text-gray-800">{{ $row->label }}</td>
                                            <td class="p-3">
                                                @if($row->direction === 'maximize')
                                                    <span class="px-2 py-0.5 bg-emerald-100 text-emerald-700 rounded text-xs">↑ больше = лучше</span>
                                                @else
                                                    <span class="px-2 py-0.5 bg-rose-100 text-rose-700 rounded text-xs">↓ меньше = лучше</span>
                                                @endif
                                            </td>
                                            <td class="p-3 text-gray-600">{{ $row->unit }}</td>
                                            <td class="p-3 text-gray-700">{{ $row->default_target !== null ? $row->default_target : '—' }}</td>
                                            <td class="p-3 text-gray-700">{{ $row->default_tolerance }}</td>
                                            <td class="p-3 text-gray-700" title="Вес показателя в общем коэффициенте (1 = равный, 3 = втрое важнее)">{{ $row->weight ?? 1 }}</td>
                                            <td class="p-3 text-gray-700" title="Сила реакции на отклонение (0.1 = вялая, 1.0 = резкая)">{{ $row->sensitivity ?? 0.5 }}</td>
                                            <td class="p-3 text-gray-700" title="Меньшие отклонения игнорируются (доля коридора)">{{ round(($row->dead_zone_pct ?? 0.3) * 100) }}%</td>
                                            <td class="p-3">
                                                @if($row->is_active)<span class="text-emerald-600 font-semibold text-xs">✓ Активен</span>@else<span class="text-red-500 font-semibold text-xs">✗ Скрыт</span>@endif
                                            </td>
                                            <td class="p-3 text-right whitespace-nowrap">
                                                <button wire:click="openEditQualityMetricModal({{ $row->id }})" class="text-blue-600 hover:text-blue-800 text-xs font-semibold mr-2">Изменить</button>
                                                <button wire:click="toggleQualityMetricActive({{ $row->id }})" class="text-xs font-semibold mr-2 {{ $row->is_active ? 'text-amber-600 hover:text-amber-800' : 'text-emerald-600 hover:text-emerald-800' }}">{{ $row->is_active ? 'Скрыть' : 'Показать' }}</button>
                                                <button wire:click="deleteQualityMetric({{ $row->id }})" wire:confirm="Удалить показатель «{{ $row->label }}»?" class="text-red-500 hover:text-red-700 text-xs font-semibold">Удалить</button>
                                            </td>
                                        </tr>
                                    @empty
                                        <tr><td colspan="11" class="p-6 text-center text-gray-400">У породы «{{ $selectedQualityRock->name_rock }}» нет показателей. Нажмите «Добавить показатель».</td></tr>
                                    @endforelse
                                </tbody>
                            </table>
                        </div>
                    @elseif($selectedQualityRock)
                        <div class="p-6 text-center text-sm text-gray-500">
                            Контроль качества выключен для породы «{{ $selectedQualityRock->name_rock }}». Включите его кнопкой выше, чтобы настраивать показатели.
                        </div>
                    @else
                        <div class="p-6 text-center text-sm text-gray-400">Выберите породу выше, чтобы управлять её показателями качества.</div>
                    @endif
                </section>

                {{-- Категории заявок --}}
                <section class="bg-white rounded-xl border shadow-sm overflow-hidden">
                    <div class="px-5 py-3 border-b bg-slate-50 flex flex-wrap items-center justify-between gap-3">
                        <h3 class="font-semibold text-gray-800">Категории заявок <span class="text-xs font-normal text-gray-500">· {{ $refCounts['categories'] ?? 0 }}</span></h3>
                        <div class="flex items-center gap-2">
                            <input type="text" wire:model="newCategoryTitle" placeholder="Новая категория" class="border-gray-300 rounded-md shadow-sm py-1.5 text-sm w-48 @error('newCategoryTitle') border-red-500 @enderror">
                            <button wire:click="addCategory" class="px-3 py-1.5 bg-emerald-600 hover:bg-emerald-700 text-white rounded-md text-xs font-semibold uppercase">Добавить</button>
                        </div>
                    </div>
                    @error('newCategoryTitle') <p class="px-5 py-1 text-red-500 text-xs">{{ $message }}</p> @enderror
                    <table class="w-full text-sm">
                        <thead class="bg-slate-100 text-gray-600 text-left">
                            <tr><th class="px-5 py-2 w-20">ID</th><th class="px-5 py-2">Название</th><th class="px-5 py-2 w-24 text-center">Действия</th></tr>
                        </thead>
                        <tbody class="divide-y divide-slate-100">
                            @forelse($categories as $category)
                                <tr class="hover:bg-slate-50">
                                    <td class="px-5 py-2 text-gray-500">{{ $category->id }}</td>
                                    <td class="px-5 py-2"><input type="text" wire:change="updateCategory({{ $category->id }}, $event.target.value)" value="{{ $category->title }}" class="w-full border-transparent hover:border-gray-300 focus:border-emerald-500 rounded-md py-1 text-sm font-medium text-gray-800"></td>
                                    <td class="px-5 py-2 text-center">
                                        <button wire:click="deleteCategory({{ $category->id }})" wire:confirm="Удалить категорию?" class="text-red-400 hover:text-red-600" title="Удалить"><i class="fas fa-trash-alt"></i></button>
                                    </td>
                                </tr>
                            @empty
                                <tr><td colspan="3" class="px-5 py-6 text-center text-gray-400">Нет записей</td></tr>
                            @endforelse
                        </tbody>
                    </table>
                </section>

                {{-- Расходники / комплектация (CRUD sets).
                     Каталоги РАЗДЕЛЬНЫЕ: вкладки «Экскаваторы» и «Автомобили»
                     переключают тип позиции (set.type) для добавления,
                     редактирования и удаления. --}}
                <section class="bg-white rounded-xl border shadow-sm overflow-hidden">
                    <div class="px-5 py-3 border-b bg-slate-50 flex flex-wrap items-center justify-between gap-3">
                        <h3 class="font-semibold text-gray-800">Расходники / комплектация <span class="text-xs font-normal text-gray-500">· {{ $refCounts['sets'] ?? 0 }}</span></h3>
                        <div class="flex items-center gap-2">
                            <input type="text" wire:model="newSetName" placeholder="Новая позиция ({{ \App\Models\Set::TYPE_LABELS[$newSetType] ?? '' }})" class="border-gray-300 rounded-md shadow-sm py-1.5 text-sm w-56 @error('newSetName') border-red-500 @enderror">
                            <button wire:click="addSet" class="px-3 py-1.5 bg-emerald-600 hover:bg-emerald-700 text-white rounded-md text-xs font-semibold uppercase">Добавить</button>
                        </div>
                    </div>
                    @error('newSetName') <p class="px-5 py-1 text-red-500 text-xs">{{ $message }}</p> @enderror
                    {{-- Вкладки типа: список и новая позиция относятся к выбранному типу --}}
                    <div class="flex gap-1 px-5 pt-3">
                        @foreach([\App\Models\Set::TYPE_EXCAVATOR => 'Экскаваторы', \App\Models\Set::TYPE_AUTOMOBILE => 'Автомобили'] as $setTypeKey => $setTypeTitle)
                            <button wire:click="setSetType('{{ $setTypeKey }}')"
                                class="px-4 py-1.5 rounded-t-md text-xs font-semibold uppercase transition {{ $newSetType === $setTypeKey ? 'bg-emerald-600 text-white' : 'bg-slate-100 text-gray-600 hover:bg-slate-200' }}">
                                {{ $setTypeTitle }}
                            </button>
                        @endforeach
                    </div>
                    <table class="w-full text-sm">
                        <thead class="bg-slate-100 text-gray-600 text-left">
                            <tr><th class="px-5 py-2 w-20">ID</th><th class="px-5 py-2">Наименование ({{ \App\Models\Set::TYPE_LABELS[$newSetType] ?? '' }})</th><th class="px-5 py-2 w-24 text-center">Действия</th></tr>
                        </thead>
                        <tbody class="divide-y divide-slate-100">
                            @forelse($sets as $set)
                                <tr class="hover:bg-slate-50">
                                    <td class="px-5 py-2 text-gray-500">{{ $set->id }}</td>
                                    <td class="px-5 py-2"><input type="text" wire:change="updateSet({{ $set->id }}, $event.target.value)" value="{{ $set->name }}" class="w-full border-transparent hover:border-gray-300 focus:border-emerald-500 rounded-md py-1 text-sm font-medium text-gray-800"></td>
                                    <td class="px-5 py-2 text-center">
                                        <button wire:click="deleteSet({{ $set->id }})" wire:confirm="Удалить расходник?" class="text-red-400 hover:text-red-600" title="Удалить"><i class="fas fa-trash-alt"></i></button>
                                    </td>
                                </tr>
                            @empty
                                <tr><td colspan="3" class="px-5 py-6 text-center text-gray-400">Нет позиций комплектации для «{{ \App\Models\Set::TYPE_LABELS[$newSetType] ?? '' }}» — добавьте первую выше</td></tr>
                            @endforelse
                        </tbody>
                    </table>
                </section>

                {{-- Отвалы --}}
                <section class="bg-white rounded-xl border shadow-sm overflow-hidden">
                    <div class="px-5 py-3 border-b bg-slate-50 flex items-center justify-between">
                        <h3 class="font-semibold text-gray-800">Отвалы <span class="text-xs font-normal text-gray-500">· {{ $refCounts['dumps'] ?? 0 }}</span></h3>
                        <span class="text-xs text-gray-400">Сервисная точка — стартовая для самосвалов без истории рейсов</span>
                    </div>
                    <table class="w-full text-sm">
                        <thead class="bg-slate-100 text-gray-600 text-left">
                            <tr>
                                <th class="px-5 py-2 w-20">ID</th>
                                <th class="px-5 py-2">Название</th>
                                <th class="px-5 py-2 text-center">Сервисная точка</th>
                            </tr>
                        </thead>
                        <tbody class="divide-y divide-slate-100">
                            @forelse($dumps as $dump)
                                <tr class="hover:bg-slate-50 {{ $dump->is_service_point ? 'bg-amber-50' : '' }}">
                                    <td class="px-5 py-2 text-gray-500">{{ $dump->id }}</td>
                                    <td class="px-5 py-2 font-medium text-gray-800">{{ $dump->name_dump }}</td>
                                    <td class="px-5 py-2 text-center">
                                        <button wire:click="toggleDumpServicePoint({{ $dump->id }})" wire:target="toggleDumpServicePoint({{ $dump->id }})" wire:loading.attr="disabled"
                                            class="text-xs px-2.5 py-1 rounded font-semibold transition {{ $dump->is_service_point ? 'bg-amber-500 text-white hover:bg-amber-600' : 'bg-slate-200 text-slate-700 hover:bg-slate-300' }}"
                                            title="{{ $dump->is_service_point ? 'Снять статус сервисной точки' : 'Назначить сервисной точкой' }}">
                                            {{ $dump->is_service_point ? 'Сервисная' : 'Сделать сервисной' }}
                                        </button>
                                    </td>
                                </tr>
                            @empty
                                <tr><td colspan="3" class="px-5 py-6 text-center text-gray-400">Нет записей</td></tr>
                            @endforelse
                        </tbody>
                    </table>
                </section>

                <p class="text-xs text-gray-400">
                    Породы и категории редактируются прямо в таблицах — изменение сохраняется при потере фокуса поля. Сервисная точка назначается одному отвалу и используется как стартовая для самосвалов без истории рейсов. Создание и удаление отвалов с зонами — в панели мастера.
                </p>
            </div>
        @endif

    </main>

    {{-- === МОДАЛКА СОЗДАНИЯ/РЕДАКТИРОВАНИЯ ПОЛЬЗОВАТЕЛЯ === --}}
    @if($showUserModal)
    <div class="fixed inset-0 z-[99999] flex items-center justify-center bg-black/60 backdrop-blur-sm"
         x-data="{ open: true }" x-show="open"
         x-on:keydown.escape.window="$wire.closeUserModal()">
        <div class="bg-white rounded-2xl shadow-2xl w-full max-w-md mx-4 overflow-hidden">
            <div class="px-5 py-3 bg-gradient-to-r from-emerald-600 to-teal-600 text-white">
                <h3 class="font-bold text-lg">
                    {{ $editUserId ? 'Редактировать пользователя' : 'Новый пользователь' }}
                </h3>
            </div>

            <div class="p-5 space-y-4">
                {{-- Имя --}}
                <div>
                    <label class="block text-sm font-semibold text-gray-700 mb-1">Имя</label>
                    <input type="text" wire:model="newUserName"
                        class="w-full border-gray-300 rounded-md shadow-sm py-2 px-3 text-sm"
                        placeholder="Иван Иванов">
                    @error('newUserName') <p class="text-red-500 text-xs mt-1">{{ $message }}</p> @enderror
                </div>

                {{-- Email --}}
                <div>
                    <label class="block text-sm font-semibold text-gray-700 mb-1">Email</label>
                    <input type="email" wire:model="newUserEmail"
                        class="w-full border-gray-300 rounded-md shadow-sm py-2 px-3 text-sm"
                        placeholder="user@simqa.ru">
                    @error('newUserEmail') <p class="text-red-500 text-xs mt-1">{{ $message }}</p> @enderror
                </div>

                {{-- Пароль --}}
                <div>
                    <label class="block text-sm font-semibold text-gray-700 mb-1">
                        Пароль
                        @if($editUserId)
                            <span class="text-xs text-gray-400 font-normal">(оставьте пустым чтобы не менять)</span>
                        @endif
                    </label>
                    <input type="password" wire:model="newUserPassword"
                        class="w-full border-gray-300 rounded-md shadow-sm py-2 px-3 text-sm"
                        placeholder="••••••••">
                    @error('newUserPassword') <p class="text-red-500 text-xs mt-1">{{ $message }}</p> @enderror
                </div>

                {{-- Роль --}}
                <div>
                    <label class="block text-sm font-semibold text-gray-700 mb-1">Роль</label>
                    <select wire:model="newUserRole"
                        class="w-full border-gray-300 rounded-md shadow-sm py-2 px-3 text-sm">
                        @foreach($roles as $value => $label)
                            <option value="{{ $value }}">{{ $label }}</option>
                        @endforeach
                    </select>
                </div>

                {{-- Должность --}}
                <div>
                    <label class="block text-sm font-semibold text-gray-700 mb-1">Должность</label>
                    <select wire:model="newUserPosition"
                        class="w-full border-gray-300 rounded-md shadow-sm py-2 px-3 text-sm">
                        @foreach($positions as $value => $label)
                            <option value="{{ $value }}">{{ $label }}</option>
                        @endforeach
                    </select>
                </div>
            </div>

            <div class="px-5 py-3 bg-slate-50 flex justify-end gap-3">
                <button wire:click="closeUserModal"
                    class="px-4 py-2 text-sm font-semibold uppercase text-gray-600 hover:bg-slate-200 rounded-md transition whitespace-nowrap">
                    Отмена
                </button>
                <button wire:click="saveUser" wire:target="saveUser" wire:loading.attr="disabled"
                    class="relative inline-flex items-center justify-center px-4 py-2 bg-emerald-600 text-white rounded-md font-semibold uppercase text-sm hover:bg-emerald-700 transition whitespace-nowrap min-w-[110px]">
                    <span wire:target="saveUser" wire:loading.class="invisible">{{ $editUserId ? 'Сохранить' : 'Создать' }}</span>
                    <div wire:target="saveUser" wire:loading class="absolute top-1/2 left-1/2 -translate-x-1/2 -translate-y-1/2">
                        <svg class="animate-spin h-4 w-4 text-white" xmlns="http://www.w3.org/2000/svg" fill="none" viewBox="0 0 24 24">
                            <circle class="opacity-25" cx="12" cy="12" r="10" stroke="currentColor" stroke-width="4"></circle>
                            <path class="opacity-75" fill="currentColor" d="M4 12a8 8 0 018-8V0C5.373 0 0 5.373 0 12h4zm2 5.291A7.962 7.962 0 014 12H0c0 3.042 1.135 5.824 3 7.938l3-2.647z"></path>
                        </svg>
                    </div>
                </button>
            </div>
        </div>
    </div>
    @endif

    {{-- === МОДАЛКА МОДЕЛИ ОБОРУДОВАНИЯ === --}}
    @if($showModelModal)
    <div class="fixed inset-0 z-[99999] flex items-center justify-center bg-black/60 backdrop-blur-sm"
         x-data="{ open: true }" x-show="open"
         x-on:keydown.escape.window="$wire.closeModelModal()">
        <div class="bg-white rounded-2xl shadow-2xl w-full max-w-md mx-4 overflow-hidden">
            <div class="px-5 py-3 bg-gradient-to-r from-emerald-600 to-teal-600 text-white">
                <h3 class="font-bold text-lg">
                    {{ $editModelId ? 'Редактировать модель' : 'Новая модель' }}
                </h3>
            </div>

            <div class="p-5 space-y-4">
                <div>
                    <label class="block text-sm font-semibold text-gray-700 mb-1">Бренд</label>
                    <input type="text" wire:model="newModelBrand"
                        class="w-full border-gray-300 rounded-md shadow-sm py-2 px-3 text-sm"
                        placeholder="БелАЗ">
                    @error('newModelBrand') <p class="text-red-500 text-xs mt-1">{{ $message }}</p> @enderror
                </div>

                <div>
                    <label class="block text-sm font-semibold text-gray-700 mb-1">Модель</label>
                    <input type="text" wire:model="newModelModel"
                        class="w-full border-gray-300 rounded-md shadow-sm py-2 px-3 text-sm"
                        placeholder="75131">
                    @error('newModelModel') <p class="text-red-500 text-xs mt-1">{{ $message }}</p> @enderror
                </div>

                <div>
                    <label class="block text-sm font-semibold text-gray-700 mb-1">Полное название</label>
                    <input type="text" wire:model="newModelFullName"
                        class="w-full border-gray-300 rounded-md shadow-sm py-2 px-3 text-sm"
                        placeholder="БелАЗ-75131">
                    @error('newModelFullName') <p class="text-red-500 text-xs mt-1">{{ $message }}</p> @enderror
                </div>

                <div class="grid grid-cols-3 gap-3">
                    <div>
                        <label class="block text-sm font-semibold text-gray-700 mb-1">Грузоподъём. (т)</label>
                        <input type="number" step="0.1" wire:model="newModelLoadCapacity"
                            class="w-full border-gray-300 rounded-md shadow-sm py-2 px-3 text-sm"
                            placeholder="90">
                        @error('newModelLoadCapacity') <p class="text-red-500 text-xs mt-1">{{ $message }}</p> @enderror
                    </div>

                    <div>
                        <label class="block text-sm font-semibold text-gray-700 mb-1">Объём бака (л)</label>
                        <input type="number" wire:model="newModelFuelCapacity"
                            class="w-full border-gray-300 rounded-md shadow-sm py-2 px-3 text-sm"
                            placeholder="600">
                        @error('newModelFuelCapacity') <p class="text-red-500 text-xs mt-1">{{ $message }}</p> @enderror
                    </div>

                    <div>
                        <label class="block text-sm font-semibold text-gray-700 mb-1">Расход (л/100км)</label>
                        <input type="number" step="0.1" wire:model="newModelFuelConsumption"
                            class="w-full border-gray-300 rounded-md shadow-sm py-2 px-3 text-sm"
                            placeholder="40">
                        @error('newModelFuelConsumption') <p class="text-red-500 text-xs mt-1">{{ $message }}</p> @enderror
                    </div>
                </div>
            </div>

            <div class="px-5 py-3 bg-slate-50 flex justify-end gap-3">
                <button wire:click="closeModelModal"
                    class="px-4 py-2 text-sm font-semibold uppercase text-gray-600 hover:bg-slate-200 rounded-md transition whitespace-nowrap">
                    Отмена
                </button>
                <button wire:click="saveModel" wire:target="saveModel" wire:loading.attr="disabled"
                    class="relative inline-flex items-center justify-center px-4 py-2 bg-emerald-600 text-white rounded-md font-semibold uppercase text-sm hover:bg-emerald-700 transition whitespace-nowrap min-w-[110px]">
                    <span wire:target="saveModel" wire:loading.class="invisible">{{ $editModelId ? 'Сохранить' : 'Создать' }}</span>
                    <div wire:target="saveModel" wire:loading class="absolute top-1/2 left-1/2 -translate-x-1/2 -translate-y-1/2">
                        <svg class="animate-spin h-4 w-4 text-white" xmlns="http://www.w3.org/2000/svg" fill="none" viewBox="0 0 24 24">
                            <circle class="opacity-25" cx="12" cy="12" r="10" stroke="currentColor" stroke-width="4"></circle>
                            <path class="opacity-75" fill="currentColor" d="M4 12a8 8 0 018-8V0C5.373 0 0 5.373 0 12h4zm2 5.291A7.962 7.962 0 014 12H0c0 3.042 1.135 5.824 3 7.938l3-2.647z"></path>
                        </svg>
                    </div>
                </button>
            </div>
        </div>
    </div>
    @endif

    {{-- === МОДАЛКА СТАТУСА ЗАБОЯ === --}}
    @if($showStatusModal)
    <div class="fixed inset-0 z-[99999] flex items-center justify-center bg-black/60 backdrop-blur-sm"
         x-data="{ open: true }" x-show="open"
         x-on:keydown.escape.window="$wire.closeStatusModal()">
        <div class="bg-white rounded-2xl shadow-2xl w-full max-w-md mx-4 overflow-hidden">
            <div class="px-5 py-3 bg-gradient-to-r from-emerald-600 to-teal-600 text-white">
                <h3 class="font-bold text-lg">
                    {{ $editStatusId ? 'Редактировать статус забоя' : 'Новый статус забоя' }}
                </h3>
            </div>

            <div class="p-5 space-y-4">
                <div>
                    <label class="block text-sm font-semibold text-gray-700 mb-1">Название</label>
                    <input type="text" wire:model="statusLabel"
                        class="w-full border-gray-300 rounded-md shadow-sm py-2 px-3 text-sm"
                        placeholder="Пересменка">
                    @error('statusLabel') <p class="text-red-500 text-xs mt-1">{{ $message }}</p> @enderror
                </div>

                <div class="grid grid-cols-2 gap-3">
                    <div>
                        <label class="block text-sm font-semibold text-gray-700 mb-1">Категория</label>
                        <select wire:model="statusCategory" disabled
                            class="w-full border-gray-300 rounded-md shadow-sm py-2 px-3 text-sm bg-slate-100">
                            <option value="{{ $statusCategory }}">{{ $statusCategories[$statusCategory] ?? $statusCategory }}</option>
                        </select>
                        <p class="text-xs text-gray-400 mt-1">{{ $editStatusId ? 'Не меняется' : 'Только «Плановая остановка»' }}</p>
                    </div>
                    <div>
                        <label class="block text-sm font-semibold text-gray-700 mb-1">Цвет</label>
                        <select wire:model="statusBadgeColor" class="w-full border-gray-300 rounded-md shadow-sm py-2 px-3 text-sm">
                            @foreach(\App\Models\MinerStatus::BADGE_COLORS as $badge => $bg)
                                <option value="{{ $badge }}">{{ \App\Models\MinerStatus::BADGE_COLOR_LABELS[$badge] ?? $badge }}</option>
                            @endforeach
                        </select>
                        <div class="mt-1"><span class="inline-block px-2 py-0.5 text-xs rounded text-white {{ \App\Models\MinerStatus::BADGE_COLORS[$statusBadgeColor] ?? 'bg-slate-500' }}">{{ $statusLabel ?: 'Превью' }}</span></div>
                    </div>
                </div>

                <div>
                    <label class="block text-sm font-semibold text-gray-700 mb-1">Порядок</label>
                    <input type="number" wire:model="statusSortOrder"
                        class="w-full border-gray-300 rounded-md shadow-sm py-2 px-3 text-sm" min="0">
                    @error('statusSortOrder') <p class="text-red-500 text-xs mt-1">{{ $message }}</p> @enderror
                </div>

                <label class="flex items-center gap-2 text-sm text-gray-700">
                    <input type="checkbox" wire:model="statusIsProblem" class="rounded border-gray-300 text-emerald-600">
                    Требует внимания (подсветка как проблема)
                </label>
            </div>

            <div class="px-5 py-3 bg-slate-50 flex justify-end gap-3">
                <button wire:click="closeStatusModal"
                    class="px-4 py-2 text-sm font-semibold uppercase text-gray-600 hover:bg-slate-200 rounded-md transition whitespace-nowrap">
                    Отмена
                </button>
                <button wire:click="saveMinerStatus" wire:target="saveMinerStatus" wire:loading.attr="disabled"
                    class="relative inline-flex items-center justify-center px-4 py-2 bg-emerald-600 text-white rounded-md font-semibold uppercase text-sm hover:bg-emerald-700 transition whitespace-nowrap min-w-[110px]">
                    <span wire:target="saveMinerStatus" wire:loading.class="invisible">{{ $editStatusId ? 'Сохранить' : 'Создать' }}</span>
                    <div wire:target="saveMinerStatus" wire:loading class="absolute top-1/2 left-1/2 -translate-x-1/2 -translate-y-1/2">
                        <svg class="animate-spin h-4 w-4 text-white" xmlns="http://www.w3.org/2000/svg" fill="none" viewBox="0 0 24 24">
                            <circle class="opacity-25" cx="12" cy="12" r="10" stroke="currentColor" stroke-width="4"></circle>
                            <path class="opacity-75" fill="currentColor" d="M4 12a8 8 0 018-8V0C5.373 0 0 5.373 0 12h4zm2 5.291A7.962 7.962 0 014 12H0c0 3.042 1.135 5.824 3 7.938l3-2.647z"></path>
                        </svg>
                    </div>
                </button>
            </div>
        </div>
    </div>
    @endif

    {{-- === МОДАЛКА ЦЕПОЧКИ FALLBACK === --}}
    @if($showFallbackModal)
    <div class="fixed inset-0 z-[99999] flex items-center justify-center bg-black/60 backdrop-blur-sm p-4"
         x-data="{ open: true }" x-show="open"
         x-on:keydown.escape.window="$wire.closeFallbackModal()">
        <div class="bg-white rounded-2xl shadow-2xl w-full max-w-lg flex flex-col max-h-[90vh] overflow-hidden">
            <div class="px-5 py-3 bg-gradient-to-r from-emerald-600 to-teal-600 text-white shrink-0">
                <h3 class="font-bold text-lg">{{ $editFallbackId ? 'Редактировать цепочку fallback' : 'Новая цепочка fallback' }}</h3>
            </div>

            <div class="p-5 space-y-4 overflow-y-auto min-h-0">
                <div>
                    <label class="block text-sm font-semibold text-gray-700 mb-1">Исходная порода (primary)</label>
                    <select wire:model="fallbackPrimaryRock" class="w-full border-gray-300 rounded-md shadow-sm py-2 px-3 text-sm">
                        <option value="">— выберите породу —</option>
                        @foreach($rocks as $rock)
                            <option value="{{ $rock->name_rock }}">{{ $rock->name_rock }}</option>
                        @endforeach
                    </select>
                    <p class="text-xs text-gray-400 mt-1">Порода забоя, для которой подбирается зона выгрузки. Должна совпадать с первой породой цепочки ниже.</p>
                    @error('fallbackPrimaryRock') <p class="text-red-500 text-xs mt-1">{{ $message }}</p> @enderror
                </div>

                <div>
                    <label class="block text-sm font-semibold text-gray-700 mb-1">Допустимые породы (по убыванию приоритета)</label>
                    <p class="text-xs text-gray-500 mb-2">Одна порода на строку, в порядке убывания приоритета. Первая строка должна совпадать с исходной породой. Используйте названия из справочника пород.</p>
                    <textarea wire:model="fallbackRocksInput" rows="4"
                        class="w-full border-gray-300 rounded-md shadow-sm py-2 px-3 text-sm font-mono"
                        placeholder="руда_ЦПТ&#10;руда&#10;руда_S">{{ $fallbackRocksInput }}</textarea>
                    @php($availableRockNames = collect($rocks ?? [])->pluck('name_rock')->join(', '))
                    <p class="text-xs text-gray-400 mt-1">Доступные породы: {{ $availableRockNames ?: '— нет в справочнике —' }}</p>
                    @error('fallbackRocksInput') <p class="text-red-500 text-xs mt-1">{{ $message }}</p> @enderror
                </div>

                @php($previewChain = collect(preg_split('/\r\n|\r|\n/', $fallbackRocksInput ?? ''))->map(fn($l) => trim($l))->filter()->values())
                <div class="bg-slate-50 rounded-md p-3">
                    <p class="text-xs text-gray-500 mb-1">Превью цепочки:</p>
                    <div class="flex items-center gap-1 flex-wrap">
                        @if($previewChain->isEmpty())
                            <span class="text-xs text-gray-400">— ничего не введено —</span>
                        @else
                            @foreach($previewChain as $i => $rn)
                                @if($i > 0)<i class="fas fa-arrow-right text-gray-400 text-xs"></i>@endif
                                <span class="px-2 py-0.5 {{ $i === 0 ? 'bg-emerald-100 text-emerald-700 font-semibold' : 'bg-slate-100 text-slate-600' }} rounded text-xs">{{ $rn }}</span>
                            @endforeach
                        @endif
                    </div>
                </div>
            </div>

            <div class="px-5 py-3 bg-slate-50 flex justify-end gap-3 shrink-0">
                <button wire:click="closeFallbackModal"
                    class="px-4 py-2 text-sm font-semibold uppercase text-gray-600 hover:bg-slate-200 rounded-md transition whitespace-nowrap">
                    Отмена
                </button>
                <button wire:click="saveRockFallbackChain" wire:target="saveRockFallbackChain" wire:loading.attr="disabled"
                    class="relative inline-flex items-center justify-center px-4 py-2 bg-emerald-600 text-white rounded-md font-semibold uppercase text-sm hover:bg-emerald-700 transition whitespace-nowrap min-w-[110px]">
                    <span wire:target="saveRockFallbackChain" wire:loading.class="invisible">{{ $editFallbackId ? 'Сохранить' : 'Создать' }}</span>
                    <div wire:target="saveRockFallbackChain" wire:loading class="absolute top-1/2 left-1/2 -translate-x-1/2 -translate-y-1/2">
                        <svg class="animate-spin h-4 w-4 text-white" xmlns="http://www.w3.org/2000/svg" fill="none" viewBox="0 0 24 24">
                            <circle class="opacity-25" cx="12" cy="12" r="10" stroke="currentColor" stroke-width="4"></circle>
                            <path class="opacity-75" fill="currentColor" d="M4 12a8 8 0 018-8V0C5.373 0 0 5.373 0 12h4zm2 5.291A7.962 7.962 0 014 12H0c0 3.042 1.135 5.824 3 7.938l3-2.647z"></path>
                        </svg>
                    </div>
                </button>
            </div>
        </div>
    </div>
    @endif

    {{-- === МОДАЛКА ПОКАЗАТЕЛЯ КАЧЕСТВА === --}}
    @if($showQualityMetricModal)
    <div class="fixed inset-0 z-[99999] flex items-center justify-center bg-black/60 backdrop-blur-sm p-4"
         x-data="{ open: true }" x-show="open"
         x-on:keydown.escape.window="$wire.closeQualityMetricModal()">
        <div class="bg-white rounded-2xl shadow-2xl w-full max-w-lg flex flex-col max-h-[90vh] overflow-hidden">
            <div class="px-5 py-3 bg-gradient-to-r from-sky-600 to-blue-600 text-white shrink-0">
                <h3 class="font-bold text-lg">{{ $editQualityMetricId ? 'Редактировать показатель качества' : 'Новый показатель качества' }}</h3>
            </div>

            <div class="p-5 space-y-4 overflow-y-auto min-h-0">
                @if($selectedQualityRock)
                <div class="bg-sky-50 border border-sky-200 rounded-md px-3 py-2 text-sm">
                    <span class="text-gray-500">Порода показателя:</span>
                    <span class="font-semibold text-sky-700">{{ $selectedQualityRock->name_rock }}</span>
                    <span class="text-xs text-gray-400 ml-2">(показатель привязан к этой породе — per-rock)</span>
                </div>
                @endif
                <div class="grid grid-cols-2 gap-4">
                    <div>
                        <label class="block text-sm font-semibold text-gray-700 mb-1">Ключ (машинный)</label>
                        <input type="text" wire:model="qmKey" placeholder="fe, s, fe_mag, au"
                               class="w-full border-gray-300 rounded-md shadow-sm py-2 px-3 text-sm font-mono">
                        <p class="text-xs text-gray-400 mt-1">Только [a-z][a-z0-9_]*. Совпадает с ключами в miner.quality_params / zone.target_quality.</p>
                        @error('qmKey') <p class="text-red-500 text-xs mt-1">{{ $message }}</p> @enderror
                    </div>
                    <div>
                        <label class="block text-sm font-semibold text-gray-700 mb-1">Подпись</label>
                        <input type="text" wire:model="qmLabel" placeholder="Железо общее (Fe)"
                               class="w-full border-gray-300 rounded-md shadow-sm py-2 px-3 text-sm">
                        @error('qmLabel') <p class="text-red-500 text-xs mt-1">{{ $message }}</p> @enderror
                    </div>
                </div>

                <div class="grid grid-cols-3 gap-4">
                    <div>
                        <label class="block text-sm font-semibold text-gray-700 mb-1">Направление</label>
                        <select wire:model="qmDirection" class="w-full border-gray-300 rounded-md shadow-sm py-2 px-3 text-sm">
                            <option value="maximize">↑ Полезный компонент (больше = лучше)</option>
                            <option value="minimize">↓ Вредная примесь (меньше = лучше)</option>
                        </select>
                        <p class="text-xs text-gray-400 mt-1">Железо (Fe), магнетит — полезные; сера (S), влажность — примеси.</p>
                        @error('qmDirection') <p class="text-red-500 text-xs mt-1">{{ $message }}</p> @enderror
                    </div>
                    <div>
                        <label class="block text-sm font-semibold text-gray-700 mb-1">Ед.</label>
                        <input type="text" wire:model="qmUnit" placeholder="%, г/т"
                               class="w-full border-gray-300 rounded-md shadow-sm py-2 px-3 text-sm">
                        @error('qmUnit') <p class="text-red-500 text-xs mt-1">{{ $message }}</p> @enderror
                    </div>
                    <div>
                        <label class="block text-sm font-semibold text-gray-700 mb-1">Цель (дефолт)</label>
                        <input type="text" inputmode="decimal" wire:model="qmDefaultTarget" placeholder="34.5"
                               class="w-full border-gray-300 rounded-md shadow-sm py-2 px-3 text-sm">
                        <p class="text-xs text-gray-400 mt-1">Подсказка для новых зон.</p>
                        @error('qmDefaultTarget') <p class="text-red-500 text-xs mt-1">{{ $message }}</p> @enderror
                    </div>
                </div>

                <div>
                    <label class="block text-sm font-semibold text-gray-700 mb-1">Допуск ± (от цели)</label>
                    <input type="text" inputmode="decimal" wire:model="qmDefaultTolerance" placeholder="1.0"
                           class="w-full border-gray-300 rounded-md shadow-sm py-2 px-3 text-sm">
                    <p class="text-xs text-gray-400 mt-1">Полуширина коридора в единицах показателя (Fe ±1%, S ±0.1%). Под капотом: мастер задаёт только цель, а коридор берётся отсюда.</p>
                    @error('qmDefaultTolerance') <p class="text-red-500 text-xs mt-1">{{ $message }}</p> @enderror
                </div>

                {{-- Per-component настройка реакции на отклонение качества --}}
                <div class="bg-slate-50 border border-slate-200 rounded-md p-3 space-y-2">
                    <p class="text-xs font-semibold text-gray-600 uppercase">Реакция на отклонение качества</p>
                    <p class="text-xs text-gray-500">Задаёт администратор; мастер не видит. Определяет, как сильно меняется приоритет забоя при отклонении накопленного в зоне от цели.</p>
                    <div class="grid grid-cols-3 gap-4">
                        <div>
                            <label class="block text-sm font-semibold text-gray-700 mb-1">Важность показателя</label>
                            <input type="text" inputmode="decimal" wire:model="qmWeight" placeholder="1.0"
                                   class="w-full border-gray-300 rounded-md shadow-sm py-2 px-3 text-sm">
                            <p class="text-xs text-gray-400 mt-1">Вес в общем коэффициенте. 1 = равный с другими, 3 = втрое важнее (Fe=3, S=1).</p>
                            @error('qmWeight') <p class="text-red-500 text-xs mt-1">{{ $message }}</p> @enderror
                        </div>
                        <div>
                            <label class="block text-sm font-semibold text-gray-700 mb-1">Чувствительность</label>
                            <input type="text" inputmode="decimal" wire:model="qmSensitivity" placeholder="0.5"
                                   class="w-full border-gray-300 rounded-md shadow-sm py-2 px-3 text-sm">
                            <p class="text-xs text-gray-400 mt-1">Сила реакции на отклонение. 0.1 = вялая, 1.0 = резкая. Больше — сильнее буст/штраф.</p>
                            @error('qmSensitivity') <p class="text-red-500 text-xs mt-1">{{ $message }}</p> @enderror
                        </div>
                        <div>
                            <label class="block text-sm font-semibold text-gray-700 mb-1">Мёртвая зона, % от коридора</label>
                            <input type="text" inputmode="decimal" wire:model="qmDeadZone" placeholder="0.3"
                                   class="w-full border-gray-300 rounded-md shadow-sm py-2 px-3 text-sm">
                            <p class="text-xs text-gray-400 mt-1">Доля коридора (0.3 = 30%). Меньшие отклонения игнорируются — приоритет не меняется.</p>
                            @error('qmDeadZone') <p class="text-red-500 text-xs mt-1">{{ $message }}</p> @enderror
                        </div>
                    </div>
                </div>
            </div>

            <div class="px-5 py-3 bg-slate-50 flex justify-end gap-3 shrink-0">
                <button wire:click="closeQualityMetricModal"
                    class="px-4 py-2 text-sm font-semibold uppercase text-gray-600 hover:bg-slate-200 rounded-md transition whitespace-nowrap">
                    Отмена
                </button>
                <button wire:click="saveQualityMetric" wire:target="saveQualityMetric" wire:loading.attr="disabled"
                    class="relative inline-flex items-center justify-center px-4 py-2 bg-sky-600 text-white rounded-md font-semibold uppercase text-sm hover:bg-sky-700 transition whitespace-nowrap min-w-[110px]">
                    <span wire:target="saveQualityMetric" wire:loading.class="invisible">{{ $editQualityMetricId ? 'Сохранить' : 'Создать' }}</span>
                    <div wire:target="saveQualityMetric" wire:loading class="absolute top-1/2 left-1/2 -translate-x-1/2 -translate-y-1/2">
                        <svg class="animate-spin h-4 w-4 text-white" xmlns="http://www.w3.org/2000/svg" fill="none" viewBox="0 0 24 24">
                            <circle class="opacity-25" cx="12" cy="12" r="10" stroke="currentColor" stroke-width="4"></circle>
                            <path class="opacity-75" fill="currentColor" d="M4 12a8 8 0 018-8V0C5.373 0 0 5.373 0 12h4zm2 5.291A7.962 7.962 0 014 12H0c0 3.042 1.135 5.824 3 7.938l3-2.647z"></path>
                        </svg>
                    </div>
                </button>
            </div>
        </div>
    </div>
    @endif

</div>