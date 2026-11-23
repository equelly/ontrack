<?php

namespace App\Livewire;

use Livewire\Attributes\Layout;
use Livewire\Component;

/**
 * Gate доступа к демо-стенду (/stand/access).
 *
 * Форма ввода пароля эксперта. Пароль хранится в .env (EXPERT_GATE_PASSWORD),
 * читается через config('app.expert_gate_password'). Сравнение через hash_equals
 * (timing-safe). После успеха — session('stand_access')=true + редирект на лендинг,
 * где блок 5 (демо-аккаунты) раскрывается.
 *
 * Defence in depth: даже если пароль в .env не задан (пусто) — доступ всегда закрыт.
 */
class StandAccess extends Component
{
    public string $password = '';

    public function access(): void
    {
        $this->validate(
            ['password' => ['required', 'string']],
            ['password.required' => 'Введите пароль доступа к стенду.']
        );

        $expected = (string) config('app.expert_gate_password');

        // Пароль не настроен в .env — доступ всегда закрыт (defence in depth).
        // hash_equals — timing-safe сравнение (защита от timing-атак на сравнение строк).
        if ($expected === '' || !hash_equals($expected, $this->password)) {
            $this->addError('password', 'Неверный пароль доступа.');
            return;
        }

        session()->put('stand_access', true);

        $this->dispatch('notify', [
            'type'    => 'success',
            'message' => 'Доступ к демо-стенду открыт. Перенаправление…',
        ]);

        // Полная перезагрузка на лендинг с якорем #stand — браузер прокрутит к блоку 5.
        $this->redirect('/#stand');
    }

    #[Layout('layouts.landing')]
    public function render()
    {
        return view('livewire.stand-access');
    }
}