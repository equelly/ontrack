<?php

namespace App\Livewire\Traits\Master;


use App\Models\TruckPlannedTask;

trait WithMaintenance
{
    public function getActiveServiceTasksProperty()
    {
        return TruckPlannedTask::where('completed', false)
            ->whereNotNull('started_at')
            ->with(['truck', 'servicePost'])
            ->get();
    }

    public function getPendingServiceTasksProperty()
    {
        return TruckPlannedTask::where('completed', false)
            ->whereNull('started_at')
            ->with('truck')
            ->orderBy('queue_position')
            ->get();
    }

}
