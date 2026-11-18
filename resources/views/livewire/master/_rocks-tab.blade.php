
        <div wire:key="tab-rocks" class="mt-4 space-y-4">
            <div class="bg-white p-4 rounded-xl border shadow-sm">
                <div class="flex flex-wrap gap-2 items-end">
                    <div class="flex-1 min-w-[180px]">
                        <label class="block text-xs font-medium text-gray-500 mb-1">Название породы *</label>
                        <input type="text" wire:model="newRockName" placeholder="Например: Песчаник" class="w-full border-gray-300 rounded-md shadow-sm py-2">
                        @error('newRockName')
                            <p class="text-red-500 text-xs mt-1">{{ $message }}</p>
                        @enderror
                    </div>
                    <div class="w-32">
                        <label class="block text-xs font-medium text-gray-500 mb-1">Плотность, т/м³ *</label>
                        <input type="number" step="0.001" min="0.1" max="10" wire:model="newRockDensity" placeholder="2.70" class="w-full border-gray-300 rounded-md shadow-sm py-2 text-right">
                        @error('newRockDensity')
                            <p class="text-red-500 text-xs mt-1">{{ $message }}</p>
                        @enderror
                    </div>
                    <button wire:click="addRock" class="px-4 py-2 bg-emerald-600 text-white rounded-md font-semibold uppercase text-sm hover:bg-emerald-700">Добавить</button>
                </div>
                <p class="mt-2 text-xs text-gray-400">Плотность (объёмная, т/м³) нужна для пересчёта объёма пород в массу. Руда ≈ 3.3–3.8, вскрыша ≈ 2.0–2.5.</p>
            </div>
            <div class="bg-white rounded-xl border shadow-sm overflow-hidden">
                <div class="p-4 border-b font-bold text-gray-800 uppercase text-sm">Список пород</div>
                <ul class="divide-y divide-gray-100">
                    @foreach($rocks as $rock)
                        <li wire:key="rock-{{ $rock->id }}" class="p-3 flex justify-between items-center gap-3 hover:bg-slate-50">
                            <span class="font-medium text-gray-800 flex-1">{{ $rock->name_rock }}</span>
                            <div class="flex items-center gap-1">
                                <input type="number" step="0.001" min="0.1" max="10"
                                       wire:key="rd-{{ $rock->id }}"
                                       wire:change="updateRockDensity({{ $rock->id }}, $event.target.value)"
                                       value="{{ $rock->density ?? '' }}"
                                       placeholder="т/м³"
                                       class="w-24 border-gray-300 rounded-md py-1 text-sm text-right" title="Плотность, т/м³">
                                <span class="text-xs text-gray-400">т/м³</span>
                            </div>
                            <button wire:click="deleteRock({{ $rock->id }})" wire:confirm="Удалить породу?" class="text-red-400 hover:text-red-600 text-sm"><i class="fas fa-trash"></i></button>
                        </li>
                    @endforeach
                </ul>
            </div>
        </div>