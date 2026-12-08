<?php

namespace App\Http\Controllers;

use Illuminate\Http\Request;

class HomeController extends Controller
{
    /**
     * Create a new controller instance.
     *
     * @return void
     */
    public function __construct()
    {
        $this->middleware('auth');
    }

    /**
     * Show the application dashboard.
     *
     * @return \Illuminate\Contracts\Support\Renderable
     */
    public function index()
    {
        if (!auth()->check()) {
            return redirect()->route('login');
        }

        // Единый источник истины для позиции → АРМ: LoginController::homeFor().
        // Раньше отдельный switch с default → route('dump.index') (мёртвый
        // /user/dump): admin/mechanic/electric/maintenance_dispatcher не попадали
        // в case и сбрасывались на /user/dump. Теперь делегируем в homeFor().
        return redirect(\App\Http\Controllers\Auth\LoginController::homeFor(auth()->user()));
    }
}