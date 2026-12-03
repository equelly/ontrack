{{-- Вкладка «Хронометраж»: лента журнала process_events (кто? где? когда? что
     сделал). Данные ленивые — партиал включается через @if($activeTab === 'journalTab'),
     поэтому SQL по журналу не выполняется, пока вкладка не открыта. --}}
<div x-show="tab === 'journalTab'" x-cloak class="mt-4" id="journalTab">
    @php
        $journalStats = $this->journal_stats;
        $journalActions = $this->journal_actions;
        $journalLabels = $this->journal_labels;
        $journalEvents = $this->journal_events;
    @endphp

    {{-- Фильтры + выгрузка --}}
    <div class="bg-white rounded-xl border shadow-sm p-4">
        <div class="grid grid-cols-1 md:grid-cols-5 gap-4">
            <div>
                <label class="block text-xs uppercase font-semibold text-gray-500 mb-1"><i class="fas fa-clock mr-1"></i>Период:</label>
                <select wire:model.live="journalPeriod" class="w-full border-gray-300 rounded-md py-2 text-sm">
                    <option value="shift">За смену (с 07:30)</option>
                    <option value="today">За сегодня</option>
                    <option value="week">За 7 дней</option>
                    <option value="month">За 30 дней (весь онлайн)</option>
                </select>
            </div>
            <div>
                <label class="block text-xs uppercase font-semibold text-gray-500 mb-1"><i class="fas fa-user-cog mr-1"></i>Чьи действия:</label>
                <select wire:model.live="journalSource" class="w-full border-gray-300 rounded-md py-2 text-sm">
                    <option value="all">Все действия</option>
                    <option value="web">Пользователи (ручной ввод)</option>
                    <option value="system">Система (авто)</option>
                    <option value="demo">Симулятор демо</option>
                </select>
            </div>
            <div>
                <label class="block text-xs uppercase font-semibold text-gray-500 mb-1"><i class="fas fa-bolt mr-1"></i>Действие:</label>
                <select wire:model.live="journalAction" class="w-full border-gray-300 rounded-md py-2 text-sm">
                    <option value="all">Все действия</option>
                    @foreach($journalActions as $a)
                        <option value="{{ $a->action }}">
                            {{ ($journalLabels[$a->action] ?? $a->action) }} ({{ $a->cnt }})
                        </option>
                    @endforeach
                </select>
            </div>
            <div>
                <label class="block text-xs uppercase font-semibold text-gray-500 mb-1"><i class="fas fa-search mr-1"></i>Поиск:</label>
                <input type="text" wire:model.live.debounce.400ms="journalSearch" placeholder="самосвал, экскаватор, порода, погрузка…"
                       class="w-full border-gray-300 rounded-md py-2 text-sm">
            </div>
            <div class="flex items-end gap-2">
                <button wire:click="exportJournalCsv" class="flex-1 bg-emerald-600 hover:bg-emerald-700 text-white px-3 py-2 rounded-md text-sm font-medium transition-all">
                    <i class="fas fa-file-csv mr-1"></i>CSV
                </button>
                <button wire:click="journalReset" title="Сбросить фильтры" class="border border-gray-300 hover:bg-gray-100 text-gray-600 px-3 py-2 rounded-md text-sm transition-all">
                    <i class="fas fa-undo"></i>
                </button>
            </div>
        </div>

        {{-- Счётчики за период --}}
        <div class="mt-3 text-xs text-gray-500 flex flex-wrap gap-x-4 gap-y-1 items-center">
            <span>{{ $journalStats['label'] }} (с {{ $journalStats['start'] }}):</span>
            <strong class="text-gray-800">{{ $journalStats['total'] }}</strong> событий
            · от пользователей <strong class="text-emerald-700">{{ $journalStats['web'] }}</strong>
            @if(count($journalEvents) < $journalStats['total'])
                · показано {{ count($journalEvents) }} из {{ $journalStats['total'] }}
            @endif
            <span class="text-gray-400 ml-auto">онлайн 30 дней, старше — архив (process-events:archive)</span>
        </div>
    </div>

    {{-- Лента --}}
    <div class="bg-white rounded-xl border shadow-sm mt-4">
        <div class="overflow-x-auto">
            <table class="w-full text-sm">
                <thead class="bg-slate-50 border-b">
                <tr class="text-left text-xs uppercase font-semibold text-gray-500">
                    <th class="px-3 py-2 whitespace-nowrap">Время</th>
                    <th class="px-3 py-2">Кто</th>
                    <th class="px-3 py-2">Объект</th>
                    <th class="px-3 py-2">Действие</th>
                    <th class="px-3 py-2">Было → Стало</th>
                </tr>
                </thead>
                <tbody class="divide-y">
                @forelse($journalEvents as $e)
                    <tr class="hover:bg-slate-50">
                        <td class="px-3 py-2 whitespace-nowrap text-gray-500 tabular-nums" title="{{ $e->occurred_at?->format('Y-m-d H:i:s') }}">
                            {{ $e->occurred_at?->format('d.m H:i:s') }}
                        </td>
                        <td class="px-3 py-2 whitespace-nowrap">
                            @if($e->actor)
                                <span class="font-medium">{{ $e->actor->name }}</span>
                            @else
                                <span class="text-gray-400 italic">{{ $e->actor_role === 'system' || $e->actor_role === null ? 'система' : ($e->actor_role ?? 'система') }}</span>
                            @endif
                            @if($e->actor_role && $e->actor_role !== 'system')
                                <span class="ml-1 text-[10px] uppercase text-gray-400">{{ $e->actor_role }}</span>
                            @endif
                        </td>
                        <td class="px-3 py-2">
                            {{ $e->entity_label ?? ($e->entity_type . '#' . ($e->entity_id ?? '—')) }}
                        </td>
                        <td class="px-3 py-2 whitespace-nowrap" title="{{ $e->action }}">
                            {{ $journalLabels[$e->action] ?? $e->action }}
                        </td>
                        <td class="px-3 py-2 text-gray-600" title="{{ $e->old_value }} → {{ $e->new_value }}">
                            @if($e->old_value || $e->new_value)
                                <span class="text-gray-400">{{ $this->journalValueLabel($e->old_value) ?? '—' }}</span>
                                <i class="fas fa-long-arrow-alt-right mx-1 text-gray-300 text-xs"></i>
                                <span class="font-medium">{{ $this->journalValueLabel($e->new_value) ?? '—' }}</span>
                            @else
                                <span class="text-gray-300">—</span>
                            @endif
                        </td>
                    </tr>
                @empty
                    <tr>
                        <td colspan="5" class="px-3 py-10 text-center text-gray-400">
                            <i class="fas fa-scroll text-3xl mb-2 block text-gray-200"></i>
                            Журнал пуст за выбранный период.
                            <span class="block text-xs mt-1">События пишутся автоматически из действий в UI и симулятора; в начале демо (demo:reset) журнал очищается.</span>
                        </td>
                    </tr>
                @endforelse
                </tbody>
            </table>
        </div>

        @if(count($journalEvents) >= $journalLimit && count($journalEvents) < $journalStats['total'])
            <div class="p-3 border-t text-center">
                <button wire:click="journalLoadMore" class="border border-emerald-600 text-emerald-700 hover:bg-emerald-50 px-4 py-1.5 rounded-md text-sm font-medium transition-all">
                    Показать ещё 100 <i class="fas fa-chevron-down ml-1 text-xs"></i>
                </button>
            </div>
        @endif
    </div>
</div>
