<?php

namespace App\Http\Controllers\User\Rock;

use App\Http\Controllers\Controller;
use App\Models\Rock;
use Illuminate\Http\Request;

class UpdateController extends Controller
{
    /**
     * Inline-обновление плотности породы (т/м³) из админ-таблицы пород.
     */
    public function __invoke(Request $request, Rock $rock)
    {
        $data = $request->validate([
            'density' => 'required|numeric|min:0.1|max:10',
        ]);

        $rock->update(['density' => $data['density']]);

        return redirect()->route('rocks.index')
            ->with('success', "Плотность породы «{$rock->name_rock}» обновлена: {$data['density']} т/м³");
    }
}