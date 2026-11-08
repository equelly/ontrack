<?php

namespace App\Livewire\Traits\Master;




trait WithRocks
{
    public $newRockName;

    public function addRock()
    {
        $this->validate(['newRockName' => 'required|string|max:255']);
        \App\Models\Rock::create(['name_rock' => $this->newRockName]);
        $this->reset('newRockName');
        // Сброс кеша пород
        $this->invalidateCache(['rocks']);
        $this->dispatch('notify', ['type' => 'success', 'message' => 'Порода добавлена']);
    }

    public function deleteRock($id)
    {
        try { \App\Models\Rock::find($id)->delete(); } catch (\Exception $e) {}
        $this->invalidateCache(['rocks']);
        $this->dispatch('notify', ['type' => 'info', 'message' => 'Порода удалена']);
    }

}
