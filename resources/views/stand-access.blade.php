@extends('layouts.landing')

@section('content')


<div class="simqa-access">
    <div class="sq-access-wrap">

        <a href="{{ url('/') }}" class="sq-access-brand" aria-label="SiMqa — главная страница">
            <span class="sq-access-symbol"><i class="fas fa-route"></i></span>
            <span>SiM<span>qa</span></span>
        </a>

        <main class="sq-access-panel">
            <div class="sq-access-kicker">System Management Quarry</div>

            <h1>Доступ к демо-стенду</h1>
            <p class="sq-access-description">
                Введите пароль, чтобы открыть демонстрационные аккаунты
                и познакомиться с возможностями цифровой экосистемы SiMqa.
            </p>

            @if($errors->any())
                <div class="sq-access-error" role="alert">
                    <i class="fas fa-exclamation-circle me-1"></i>
                    {{ $errors->first() }}
                </div>
            @endif

            <form method="POST" action="{{ route('stand.access.store') }}">
                @csrf

                <div class="mb-3">
                    <label for="password" class="sq-access-label">Пароль доступа</label>
                    <div class="sq-access-input-wrap">
                        <i class="fas fa-key sq-access-input-icon"></i>
                        <input
                            type="password"
                            name="password"
                            id="password"
                            class="sq-access-input @error('password') is-invalid @enderror"
                            placeholder="Введите пароль"
                            autocomplete="current-password"
                            required
                            autofocus
                        >
                    </div>
                    @error('password')
                        <div class="sq-access-error">{{ $message }}</div>
                    @enderror
                </div>

                <button type="submit" class="sq-access-submit">
                    <i class="fas fa-unlock-alt"></i>
                    Открыть демонстрационный стенд
                </button>
            </form>

            <a href="{{ url('/') }}" class="sq-access-back">
                <i class="fas fa-arrow-left"></i>
                Вернуться на главную
            </a>
        </main>

        <p class="sq-access-footnote">
            <i class="fas fa-shield-alt"></i>
            SiMqa · Свидетельство Роспатент № 2026692706
        </p>
    </div>
</div>

@endsection