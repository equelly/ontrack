@extends('layouts.landing')

@section('content')

<div class="simqa-page">

    {{-- Hero с карточкой входа (та же .sq-hero, что в landing.blade.php) --}}
    <header class="sq-hero" style="--sq-hero-bg: url('{{ asset('dist/img/quarry.jpg') }}');">
        <div class="sq-topbar">
            <div class="simqa-container d-flex align-items-center justify-content-between py-3">
                <a href="{{ url('/') }}" class="sq-brand">
                    <span class="sq-brand-mark"><i class="fas fa-route"></i></span>
                    <span>SiMqa</span>
                </a>
                <nav class="sq-nav" aria-label="Основная навигация">
                    <a href="{{ url('/') }}"><i class="fas fa-arrow-left me-1"></i> На главную</a>
                </nav>
            </div>
        </div>

        <div class="simqa-container">
            <div class="sq-auth-grid">
                <div class="row align-items-center g-4">

                    {{-- Левая колонка: брендинг (тот же язык, что в hero лендинга) --}}
                    <div class="col-lg-7">
                        <div class="sq-eyebrow">Вход в систему</div>
                        <h1>Управление<br><span>в движении.</span></h1>
                        <p class="sq-hero-lead">
                            Программная экосистема управления горнотранспортным комплексом в реальном времени.
                            Войдите в свой АРМ для работы с реактивными событиями грузопотоков и ТОиР —
                            диспетчер, горный мастер, сервисная служба, водитель самосвала, машинист экскаватора.
                        </p>
                        <div class="sq-credentials">
                            <span class="sq-credential"><i class="fas fa-certificate"></i> Роспатент № 2026692706</span>
                            <span class="sq-credential"><i class="fas fa-flag"></i> Заявка в Единый реестр РФ ПО (Минцифры)</span>
                        </div>
                    </div>

                    {{-- Правая колонка: карточка входа --}}
                    <div class="col-lg-5">
                        <div class="sq-auth-card">
                            <div class="sq-auth-head">
                                <span class="sq-auth-icon"><i class="fas fa-sign-in-alt"></i></span>
                                <h2>Панель входа</h2>
                            </div>

                            <form method="POST" action="{{ route('login') }}">
                                @csrf

                                <div class="sq-field">
                                    <label for="email">Email</label>
                                    <div class="sq-input-wrap">
                                        <i class="fas fa-envelope"></i>
                                        <input id="email" type="email" name="email"
                                               class="sq-input @error('email') is-invalid @enderror"
                                               value="{{ old('email', request('email')) }}"
                                               required autocomplete="email" autofocus>
                                    </div>
                                    @error('email')
                                        <span class="sq-error"><i class="fas fa-exclamation-circle"></i> {{ $message }}</span>
                                    @enderror
                                </div>

                                <div class="sq-field">
                                    <label for="password">Пароль</label>
                                    <div class="sq-input-wrap">
                                        <i class="fas fa-lock"></i>
                                        <input id="password" type="password" name="password"
                                               class="sq-input @error('password') is-invalid @enderror"
                                               required autocomplete="current-password">
                                    </div>
                                    @error('password')
                                        <span class="sq-error"><i class="fas fa-exclamation-circle"></i> {{ $message }}</span>
                                    @enderror
                                </div>

                                <div class="sq-auth-row">
                                    <label class="sq-check" for="remember">
                                        <input type="checkbox" name="remember" id="remember" {{ old('remember') ? 'checked' : '' }}>
                                        <span>Запомнить меня</span>
                                    </label>
                                    @if (Route::has('password.request'))
                                        <a href="{{ route('password.request') }}" class="sq-link">Забыли пароль?</a>
                                    @endif
                                </div>

                                <button type="submit" class="sq-btn sq-btn-primary w-100">
                                    <i class="fas fa-sign-in-alt"></i> Войти
                                </button>
                            </form>
                        </div>
                    </div>

                </div>
            </div>
        </div>
    </header>

</div>

@endsection