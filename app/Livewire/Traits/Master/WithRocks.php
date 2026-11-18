<?php

namespace App\Livewire\Traits\Master;

trait WithRocks
{
    public $newRockName;
    public $newRockDensity;

    public function addRock()
    {
        $this->validate([
            'newRockName'    => 'required|string|max:255',
            'newRockDensity' => 'required|numeric|min:0.1|max:10',
        ]);

        \App\Models\Rock::create([
            'name_rock' => $this->newRockName,
            'density'   => (float) $this->newRockDensity,
        ]);

        $this->reset(['newRockName', 'newRockDensity']);
        // Сброс кеша пород (серверный Cache::remember + Livewire-свойство)
        $this->invalidateCache(['rocks']);
        $this->dispatch('notify', ['type' => 'success', 'message' => 'Порода добавлена']);
    }

    /**
     * Inline-правка плотности существующей породы (т/м³) из мастер-таба.
     */
    public function updateRockDensity($id, $value)
    {
        $rock = \App\Models\Rock::find($id);
        if (!$rock) {
            $this->dispatch('notify', ['type' => 'error', 'message' => 'Порода не найдена']);
            return;
        }

        if ($value === '' || $value === null || !is_numeric($value) || (float) $value < 0.1 || (float) $value > 10) {
            $this->dispatch('notify', ['type' => 'error', 'message' => 'Плотность должна быть числом 0.1–10 т/м³']);
            $this->invalidateCache(['rocks']);
            return;
        }

        $rock->update(['density' => (float) $value]);
        $this->invalidateCache(['rocks']);
        $this->dispatch('notify', ['type' => 'success', 'message' => "Плотность «{$rock->name_rock}» → {$value} т/м³"]);
    }

    public function deleteRock($id)
    {
        try { \App\Models\Rock::find($id)->delete(); } catch (\Exception $e) {}
        $this->invalidateCache(['rocks']);
        $this->dispatch('notify', ['type' => 'info', 'message' => 'Порода удалена']);
    }
}