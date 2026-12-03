<?php

namespace App\Http\Controllers\Auth;

use App\Http\Controllers\Controller;
use Illuminate\Foundation\Auth\AuthenticatesUsers;
use Illuminate\Http\Request;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\Auth;
use Illuminate\Validation\ValidationException;

class LoginController extends Controller
{
    /*
    |--------------------------------------------------------------------------
    | Login Controller
    |--------------------------------------------------------------------------
    |
    | This controller handles authenticating users for the application
    | and redirecting them to their home screen. The controller uses a trait
    | to conveniently provide its functionality to your applications.
    |
    */

    use AuthenticatesUsers;

    /**
     * Where to redirect users after login.
     */
    protected function redirectTo()
    {
        return self::homeFor(auth()->user());
    }

    /**
     * Адрес АРМ по должности. Публичный и статический, чтобы переиспользовать
     * из обработчика 419 (Exceptions\Handler): если после истечения сессии
     * доступ уже восстановлен remember-me cookie, пользователь сразу попадает
     * в свой АРМ, минуя страницу «Сессия истекла» с модалкой входа.
     */
    public static function homeFor(?\App\Models\User $user): string
    {
        return match ($user?->position) {
            'admin'              => '/admin-panel',
            'driver'             => '/driver',
            'dispatcher'         => '/dispatcher',
            'excavator_operator' => '/excavator',
            'master'             => '/master',
            'mechanic'            => '/maintenance',
            'electric'            => '/maintenance',
            'maintenance_dispatcher' => '/maintenance',
            default              => '/home',
        };
    }

    public function __construct()
    {
        // ВАЖНО: ajaxLogin ДОЛЖЕН быть исключён из guest — иначе при живой
        // remember-me cookie (сессия «истекла», но доступ тихо восстановился
        // запросом GET /refresh-csrf) RedirectIfAuthenticated отвечает на
        // POST 302-редиректом на HTML-страницу вместо JSON. Модалка не может
        // распарсить такой ответ и показывает «Сетевая ошибка», хотя вход
        // фактически уже выполнен. Для залогиненного пользователя ajaxLogin
        // безвреден: Auth::attempt просто перелогинит переданные учётные
        // данные (или честно вернёт 422 при неверном пароле).
        $this->middleware('guest')->except('logout', 'ajaxLogin');
    }

    /**
     * Выход из системы.
     *
     * Перекрывает стандартный AuthenticatesUsers::logout(): в демо-режиме
     * (APP_DEMO_MODE=true) сохраняет доступ к демо-стенду (session
     * 'stand_access') между сессиями аккаунтов — иначе после выхода пришлось
     * бы заново вводить gating-пароль. Редирект на /#stand — сразу раскрывается
     * блок демо-аккаунтов лендинга, можно выбрать другой АРМ без re-gating.
     *
     * В рабочем режиме (APP_DEMO_MODE=false) — стандартное поведение (редирект на /).
     */
    public function logout(Request $request)
    {
        $demoMode    = (bool) config('app.demo_mode');
        $standAccess = $demoMode ? (bool) $request->session()->get('stand_access') : false;

        $this->guard()->logout();
        $request->session()->invalidate();
        $request->session()->regenerateToken();

        // Сохраняем доступ к стенду между аккаунтами — без повторного gating.
        if ($demoMode && $standAccess) {
            $request->session()->put('stand_access', true);
        }

        if ($response = $this->loggedOut($request)) {
            return $response;
        }

        return $request->wantsJson()
            ? null
            : redirect($demoMode ? '/#stand' : '/');
    }

    /**
     * AJAX-логин для модалки 419.
     *
     * Принимает JSON {email, password}, возвращает JSON с новым CSRF-токеном.
     * Не меняет URL — вызывающий JS сам решит, что делать дальше
     * (например, перезагрузить Livewire).
     *
     * @throws ValidationException
     */
    public function ajaxLogin(Request $request): JsonResponse
    {
        $credentials = $request->validate([
            'email'    => ['required', 'string', 'email'],
            'password' => ['required', 'string'],
        ]);

        if (Auth::attempt($credentials, $request->boolean('remember'))) {
            $request->session()->regenerate();

            return response()->json([
                'success'    => true,
                'message'    => 'Вход выполнен успешно.',
                'csrf_token'  => csrf_token(),
                'user'        => [
                    'id'       => Auth::id(),
                    'name'     => Auth::user()->name,
                    'position' => Auth::user()->position,
                ],
                // Куда перенаправил бы обычный логин — фронтенд может этим воспользоваться
                'redirect_to' => $this->redirectTo(),
            ]);
        }

        // Неверные данные — 422 с описанием ошибок
        throw ValidationException::withMessages([
            'email' => [trans('auth.failed')],
        ]);
    }
}