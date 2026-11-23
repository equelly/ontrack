<?php

namespace App\Http\Controllers;

use Illuminate\Http\Request;

/**
 * Gate доступа к демо-стенду SiMqa (/stand/access).
 *
 * Форма ввода пароля эксперта. Пароль хранится в .env (EXPERT_GATE_PASSWORD),
 * читается через config('app.expert_gate_password'). Сравнение через hash_equals
 * (timing-safe). После успеха — session('stand_access')=true + редирект на
 * лендинг (/#stand), где блок 5 (демо-аккаунты) раскрывается.
 *
 * Defence in depth: если пароль в .env не задан (пусто) — доступ всегда закрыт.
 *
 * Почему контроллер, а не Livewire: gate — простая форма пароля без
 * интерактивности (как /login). Полностраничный Livewire-компонент требует
 * layout с {{ $slot }}, а layouts.landing — классический Blade (@yield).
 * Обычный контроллер + Blade унифицирован с остальными публичными страницами.
 */
class StandAccessController extends Controller
{
    /** GET /stand/access — форма ввода пароля. */
    public function show()
    {
        return view('stand-access');
    }

    /** POST /stand/access — проверка пароля эксперта. */
    public function access(Request $request)
    {
        $request->validate(
            ['password' => ['required', 'string']],
            ['password.required' => 'Введите пароль доступа к стенду.']
        );

        $expected = (string) config('app.expert_gate_password');

        // Пароль не настроен в .env — доступ всегда закрыт (defence in depth).
        // hash_equals — timing-safe сравнение (защита от timing-атак).
        if ($expected === '' || !hash_equals($expected, (string) $request->input('password'))) {
            return back()
                ->withErrors(['password' => 'Неверный пароль доступа.'])
                ->withInput();
        }

        session()->put('stand_access', true);

        // Редирект на лендинг с якорем #stand — браузер прокрутит к блоку 5,
        // который раскроется (session('stand_access')=true).
        return redirect('/#stand');
    }
}