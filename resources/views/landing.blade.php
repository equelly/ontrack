@extends('layouts.landing')

@section('content')

@php
    // Демо-аккаунты для блока демонстрационного стенда.
    // Источник истины — DemoAccountsSeeder.
    $demoAccounts = [
        ['role' => 'АРМ Диспетчера',           'email' => 'demo_disp@simqa.ru',     'icon' => 'fa-headset',        'desc' => 'Управление приоритетами, контроль WRR, реакция на рекомендации'],
        ['role' => 'АРМ Горного мастера',      'email' => 'demo_master@simqa.ru',    'icon' => 'fa-hard-hat',       'desc' => 'Контроль забоев, открытие/закрытие зон завозки'],
        ['role' => 'АРМ Сервисной службы',     'email' => 'demo_service@simqa.ru',   'icon' => 'fa-tools',          'desc' => 'Оценка критичности заявок, назначение времени ТО'],
        ['role' => 'АРМ Водителя самосвала',   'email' => 'demo_driver@simqa.ru',    'icon' => 'fa-truck',          'desc' => 'Получение маршрутов в real-time, подача заявок на обслуживание'],
        ['role' => 'АРМ Машиниста экскаватора','email' => 'demo_excavator@simqa.ru', 'icon' => 'fa-truck-loading',  'desc' => 'Получение заданий на погрузку, обратная связь по статусу забоя'],
        ['role' => 'АРМ Администратора',       'email' => 'demo_admin@simqa.ru',   'icon' => 'fa-user-shield',    'desc' => 'Управление справочниками, пользователями, моделями оборудования, статусами забоев'],
    ];
@endphp

<div class="simqa-page">

    {{-- Первый экран --}}
    <header class="sq-hero" style="--sq-hero-bg: url('{{ asset('dist/img/quarry.jpg') }}');">
        <div class="sq-topbar">
            <div class="simqa-container d-flex align-items-center justify-content-between py-3">
                <a href="{{ url('/') }}" class="sq-brand">
                    <span class="sq-brand-mark"><i class="fas fa-route"></i></span>
                    <span>SiMqa</span>
                </a>
                <nav class="sq-nav" aria-label="Основная навигация">
                    <a href="#purpose">О системе</a>
                    <a href="#architecture">Архитектура</a>
                    <a href="#tech">Технологии</a>
                    <a href="#stand">Демо-стенд</a>
                    <a href="#docs">Документация</a>
                </nav>
            </div>
        </div>

        <div class="simqa-container">
            <div class="sq-hero-content">
                <div class="sq-eyebrow">Создано для мастеров своего дела</div>
                <h1>Управление<br><span>в движении.</span></h1>
                <p class="sq-hero-lead">
                    SiMqa — программная экосистема управления горнотранспортным комплексом в реальном времени.
                    Двухуровневое распределение грузопотоков, синхронизированное с ТОиР через сквозную
                    балансировку всей цепи.
                </p>
                <div class="sq-hero-actions">
                    <a href="{{ route('stand.access') }}" class="sq-btn sq-btn-primary">
                        <i class="fas fa-play-circle"></i> Открыть интерактивный стенд
                    </a>
                    <a href="#purpose" class="sq-btn sq-btn-outline">
                        О системе <i class="fas fa-arrow-down"></i>
                    </a>
                </div>
                <div class="sq-credentials">
                    <span class="sq-credential"><i class="fas fa-certificate"></i> Роспатент № 2026692706</span>
                    <span class="sq-credential"><i class="fas fa-flag"></i> Заявка в Единый реестр РФ ПО (Минцифры)</span>
                </div>
            </div>
        </div>
    </header>

    {{-- Назначение и задачи --}}
    <section id="purpose" class="sq-section sq-anchor">
        <div class="simqa-container">
            <div class="sq-heading-row">
                <div class="sq-kicker">Единый контур управления</div>
                <h2 class="sq-section-title">Горнотранспортный комплекс<br>как единая система</h2>
                <div class="sq-purpose-copy">
                    <p>
                        Программный комплекс предназначен для автоматизации диспетчерского управления,
                        поддержания заданного химико-минералогического состава усреднённого потока добываемых
                        полезных ископаемых в приёмных зонах, распределения грузопотоков и оптимизации
                        технического обслуживания оборудования в карьерах и на угольных разрезах.
                    </p>
                    <p>
                        Система объединяет всех участников процесса — диспетчеров, горных мастеров, сервисную
                        службу, машинистов экскаваторов и водителей самосвалов — в единый реактивный
                        информационный контур.
                    </p>
                </div>
            </div>

            <div class="d-flex align-items-end justify-content-between flex-wrap gap-3 mb-4">
                <div>
                    <div class="sq-kicker">Практический результат</div>
                    <h3 class="h4 fw-bold mb-0">Ключевые задачи системы</h3>
                </div>
                <span class="text-muted small">Шесть направлений сквозной оптимизации</span>
            </div>

            <div class="row g-3">
                <div class="col-md-6 col-lg-4">
                    <article class="sq-card">
                        <div class="sq-icon"><i class="fas fa-clipboard-check"></i></div>
                        <h3>Гарантия равномерной завозки горных пород</h3>
                        <p>Обеспечение транспортом всех активных забоев и пунктов разгрузки с учётом типа и сортности породы (шихтовки).</p>
                    </article>
                </div>
                <div class="col-md-6 col-lg-4">
                    <article class="sq-card">
                        <div class="sq-icon teal"><i class="fas fa-clock"></i></div>
                        <h3>Снижение простоев под погрузкой</h3>
                        <p>Равномерное распределение самосвалов исключает образование очередей у экскаваторов и на пунктах разгрузки при недостатке самосвалов под другими экскаваторами и на разгрузке.</p>
                    </article>
                </div>
                <div class="col-md-6 col-lg-4">
                    <article class="sq-card">
                        <div class="sq-icon amber"><i class="fas fa-wrench"></i></div>
                        <h3>Проактивное управление ТОиР</h3>
                        <p>Превращение вынужденных технологических пауз смежных звеньев в полезные «окна» для проведения некритичного ремонта без снижения общего объёма добычи.</p>
                    </article>
                </div>
                <div class="col-md-6 col-lg-4">
                    <article class="sq-card">
                        <div class="sq-icon green"><i class="fas fa-flask"></i></div>
                        <h3>Управление качеством рудопотока (шихтовка и Fallback)</h3>
                        <p>Система контролирует соответствие пород в забоях и пунктах разгрузки за счёт динамической корректировки в режиме реального времени, исключающей разубоживание сырья.</p>
                    </article>
                </div>
                <div class="col-md-6 col-lg-4">
                    <article class="sq-card">
                        <div class="sq-icon violet"><i class="fas fa-user-cog"></i></div>
                        <h3>Сохранение контроля за человеком</h3>
                        <p>Система работает как интеллектуальный советчик, мгновенно пересчитывая математику маршрутов при ручных корректировках диспетчера.</p>
                    </article>
                </div>
                <div class="col-md-6 col-lg-4">
                    <article class="sq-card">
                        <div class="sq-icon red"><i class="fas fa-shield-alt"></i></div>
                        <h3>Уровень безопасности (контроль обваловки рабочих зон)</h3>
                        <p>Автоматический запрос на отсыпку предохранительного вала формируется после заполнения зоны либо вручную от мастера. Рейсы в опасную зону назначаются вне очереди от ближайших забоев с подходящей породой, с приоритетом над обычными маршрутами.</p>
                    </article>
                </div>
            </div>
        </div>
    </section>

    {{-- Архитектура --}}
    <section id="architecture" class="sq-section sq-section-dark sq-anchor">
        <div class="simqa-container">
            <div class="sq-heading-row">
                <div class="sq-kicker">Как устроена SiMqa</div>
                <h2 class="sq-section-title">Архитектура и функциональные модули</h2>
                <p class="sq-section-intro">
                    Ядро системы построено на событиях реального времени (Event-Driven архитектура)
                    и включает три ключевых контура.
                </p>
            </div>

            <div class="sq-module">
                <span class="sq-module-icon"><i class="fas fa-layer-group"></i></span>
                <h3>Двухуровневое ядро распределения грузопотоков</h3>
                <ul>
                    <li class="mb-2"><strong>Первый уровень — Макро-балансировка.</strong>
                        Циклический перебор направлений по приоритету «расстояние / объём» гарантирует, что ни один забой не останется без автотранспорта, а точки разгрузки без завозки горной массы.</li>
                    <li><strong>Второй уровень — Микро-распределение.</strong>
                        Алгоритм обеспечивает пропорциональное распределение самосвалов по всем маршрутам с учетом производительности техники.</li>
                </ul>
            </div>

            <div class="sq-module">
                <span class="sq-module-icon"><i class="fas fa-bolt"></i></span>
                <h3>Реактивный событийный контур</h3>
                <p>
                    Открытие или закрытие зоны для размещения пород, выход забоя из строя генерируют
                    событие в реальном времени, мгновенно вовлекая изменения в пересчёт
                    <strong>первого уровня балансировки</strong>.
                </p>
            </div>

            <div class="sq-module">
                <span class="sq-module-icon"><i class="fas fa-link"></i></span>
                <h3>Модуль взаимной компенсации цепи «Выемка — Транспортировка — ТОиР»</h3>
                <p>
                    Накопление заявок на обслуживание от водителей и машинистов с оценкой критичности
                    и времени устранения от сервисной службы. При возникновении дисбаланса (профиците
                    самосвалов или экскаваторов) система определяет оптимальное окно для проведения ТО.
                </p>
            </div>

            <div class="sq-module">
                <span class="sq-module-icon"><i class="fas fa-flask"></i></span>
                <h3>Интеллектуальное управление качеством рудопотока (шихтовка и Fallback)</h3>
                <p>
                    <strong>Система контролирует</strong> соответствие пород в забоях и пунктах разгрузки за счёт
                    динамической корректировки алгоритм способен в реальном времени
                    усреднять <strong>содержание полезного компонента</strong> (например, железа) <strong>и вредных примесей</strong>
                    на приёмных бункерах ДСУ, балансируя рейсы из «богатых» и «бедных» забоев.
                </p>
            </div>

            <div class="row g-3 mt-4">
                <div class="col-md-6">
                    <div class="sq-feature-panel">
                        <div class="sq-icon"><i class="fas fa-desktop"></i></div>
                        <h3>пять производственных АРМ плюс АРМ администратора</h3>
                        <p class="mb-2">Единый интерфейс реального времени для:</p>
                        <ol class="ps-3">
                            <li>Диспетчера</li>
                            <li>Горного мастера</li>
                            <li>Сервисной службы</li>
                            <li>Водителя самосвала</li>
                            <li>Машиниста экскаватора</li>
                        </ol>
                    </div>
                </div>
                <div class="col-md-6">
                    <div class="sq-feature-panel">
                        <div class="sq-icon teal"><i class="fas fa-wifi"></i></div>
                        <h3>Устойчивость к обрывам связи (offline-режим)</h3>
                        <p class="mb-0">
                            Клиентская часть устанавливается на планшет как приложение прямо из браузера
                            (без магазина приложений), автоматически информирует о потере сигнала, накапливает
                            события (рейсы, статусы, заявки на ремонт и т.д.) в локальном кэше с
                            сохранением временных меток и гарантированно синхронизирует их с базой
                            данных PostgreSQL при восстановлении сети без потери данных.
                        </p>
                    </div>
                </div>
            </div>

            <div class="sq-callout mt-4">
                <i class="fas fa-check-circle fs-4"></i>
                <span>Обновление клиентских рабочих мест не требуется.</span>
            </div>
        </div>
    </section>

    {{-- Технологии --}}
    <section id="tech" class="sq-section sq-anchor">
        <div class="simqa-container">
            <div class="sq-heading-row">
                <div class="sq-kicker">Надёжная технологическая основа</div>
                <h2 class="sq-section-title">Технологический стек<br>и системные требования</h2>
                <p class="sq-section-intro">
                    Клиент-серверная архитектура позволяет развернуть систему в инфраструктуре предприятия
                    и организовать работу как в закрытом контуре, так и для распределённых подразделений.
                </p>
            </div>
            <div class="table-responsive">
                <table class="sq-tech-table">
                    <tbody>
                        <tr>
                            <td><i class="fas fa-server"></i> Архитектура развертывания</td>
                            <td>Клиент-серверное веб-приложение. Развёртывание <strong>On-Premise</strong> на локальных серверах предприятия (без доступа в интернет — для КИИ и закрытых контуров), либо с регламентированным доступом через <strong>VPN/интернет</strong> для распределённых филиалов и удалённых АРМ.</td>
                        </tr>
                        <tr>
                            <td><i class="fab fa-php"></i> Бэкенд и обработка событий</td>
                            <td>PHP 8.x, фреймворк Laravel, WebSocket-сервер Laravel Reverb.</td>
                        </tr>
                        <tr>
                            <td><i class="fas fa-laptop-code"></i> Фронтенд</td>
                            <td>Livewire, Alpine.js,  PWA (устанавливаемое веб-приложение с офлайн-режимом, адаптивный интерфейс для промышленных планшетов и АРМ).</td>
                        </tr>
                        <tr>
                            <td><i class="fas fa-database"></i> СУБД</td>
                            <td>PostgreSQL (рекомендуется для КИИ и импортозамещения).</td>
                        </tr>
                        <tr>
                            <td><i class="fab fa-linux"></i> Операционная система сервера</td>
                            <td>Серверная часть поставляется в виде готового контейнера на базе <strong>Astra Linux Special Edition 1.8</strong> и штатно разворачивается на серверах под управлением Astra Linux SE, РЕД ОС, Альт Сервер и других современных дистрибутивов Linux. Клиентские АРМ работают на любой ОС</td>
                        </tr>
                    </tbody>
                </table>
            </div>
        </div>
    </section>

    {{-- Демонстрационный стенд --}}
    <section id="stand" class="sq-section sq-section-soft sq-anchor">
        <div class="simqa-container">
            <div class="sq-heading-row">
                <div class="sq-kicker">Попробуйте систему в работе</div>
                <h2 class="sq-section-title">Интерактивный демонстрационный стенд</h2>
                <p class="sq-section-intro">
                    Протестируйте работу системы в режиме эмуляции реального времени.
                    Откройте систему в нескольких вкладках браузера под разными ролями,
                    чтобы увидеть мгновенный обмен событиями.
                </p>
            </div>

            @if(session('stand_access'))
                <div class="sq-demo-intro mb-4">
                    <div class="d-flex align-items-start gap-3">
                        <i class="fas fa-unlock-alt fs-3 mt-1" style="color:#65d8c9"></i>
                        <div>
                            <h3>Доступ к демонстрационному стенду открыт</h3>
                            <p>Вы можете войти в любой АРМ — откройте систему в нескольких вкладках браузера под разными ролями, чтобы увидеть мгновенный обмен событиями.</p>
                        </div>
                    </div>
                </div>

                <div class="row g-3">
                    @foreach($demoAccounts as $a)
                        <div class="col-md-6 col-lg-4">
                            <article class="sq-role-card">
                                <div class="sq-role-head">
                                    <div class="sq-role-icon"><i class="fas {{ $a['icon'] }}"></i></div>
                                    <h3>{{ $a['role'] }}</h3>
                                </div>
                                <p>{{ $a['desc'] }}</p>
                                <div class="sq-login mb-3">
                                    <div class="text-muted mb-1">Логин</div>
                                    <code>{{ $a['email'] }}</code>
                                    <div class="text-muted mt-2 mb-1">Пароль</div>
                                    <code>demo12345</code>
                                </div>
                                <a href="{{ route('login', ['email' => $a['email']]) }}" class="sq-btn sq-btn-primary w-100">
                                    <i class="fas fa-sign-in-alt"></i> Войти в АРМ
                                </a>
                            </article>
                        </div>
                    @endforeach
                </div>

                <div class="alert alert-info border-0 mt-4 mb-0">
                    <i class="fas fa-info-circle me-2"></i>
                    Данные на стенде автоматически обновляются до эталонного состояния каждые 2 часа.
                </div>
            @else
                <div class="sq-demo-intro">
                    <div class="row align-items-center g-4">
                        <div class="col-lg">
                            <h3><i class="fas fa-lock me-2" style="color:#65d8c9"></i>Доступ к стенду — по паролю</h3>
                            <p>Демо-аккаунты и вход в АРМ открываются после ввода пароля. Пароль можно получить у правообладателя.</p>
                        </div>
                        <div class="col-lg-auto">
                            <a href="{{ route('stand.access') }}" class="sq-btn sq-btn-primary">
                                <i class="fas fa-key"></i> Ввести пароль доступа
                            </a>
                        </div>
                    </div>
                </div>
            @endif
        </div>
    </section>

    {{-- Документация и приобретение --}}
    <section id="docs" class="sq-section sq-anchor">
        <div class="simqa-container">
            <div class="sq-heading-row">
                <div class="sq-kicker">Следующий шаг</div>
                <h2 class="sq-section-title">Документация и условия приобретения</h2>
                <p class="sq-section-intro">
                    Для ознакомления с техническими параметрами и порядком эксплуатации доступны
                    следующие документы:
                </p>
            </div>

            <div class="d-grid gap-2 mb-4">
                <a href="{{ asset('docs/functional-description.pdf') }}" target="_blank" rel="noopener" class="sq-doc">
                    <span class="sq-doc-title"><i class="fas fa-file-pdf"></i> Описание функциональных характеристик (PDF)</span>
                </a>
                <a href="{{ asset('docs/user-manual.pdf') }}" target="_blank" rel="noopener" class="sq-doc">
                    <span class="sq-doc-title"><i class="fas fa-file-pdf"></i> Руководство пользователя (PDF)</span>
                </a>
                <a href="{{ asset('docs/admin-manual.pdf') }}" target="_blank" rel="noopener" class="sq-doc">
                    <span class="sq-doc-title"><i class="fas fa-file-pdf"></i> Руководство администратора и инструкция по развёртыванию (PDF)</span>
                </a>
                <a href="{{ asset('docs/2026692706.pdf') }}" target="_blank" rel="noopener" class="sq-doc">
                    <span class="sq-doc-title"><i class="fas fa-file-pdf"></i> Свидетельство о государственной регистрации программы для ЭВМ № 2026692706 (PDF)</span>
                </a>
            </div>

            <div class="sq-license">
                <div class="sq-kicker">Лицензирование</div>
                <h3>Стоимость и порядок предоставления прав</h3>
                <p>
                    Программное обеспечение распространяется на условиях неисключительной лицензии
                    (срочной или бессрочной) для развёртывания на инфраструктуре заказчика.
                    Стоимость формируется из трёх компонентов: разовое внедрение, разовая
                    cерверная лицензия — единовременно (бессрочно на 1 производственную площадку) и подписка на рабочие места — за год, включает базовые обновления.
                    Доступна также облачная модель SaaS.
                </p>

                <div class="alert alert-success d-flex align-items-center flex-wrap mb-4" style="border-left:5px solid #28a745;">
                    <span class="badge badge-success mr-3" style="font-size:.95rem; padding:.5em .9em;">Бесплатно</span>
                    <div>
                        <strong style="font-size:1.05rem;">Бесплатный прогон на исторических данных</strong>
                        <div class="small" style="color:#1e4d2b;">До договора — демонстрация ценности на ваших исторических данных, без установки на инфраструктуру и без обучения. После заключения договора: внедрение, затем 30 дней бесплатной эксплуатации (пилот), далее — платная подписка.</div>
                    </div>
                </div>

                <style>
                    .sq-license .sq-price-row {
                        display: flex; flex-wrap: wrap; align-items: center;
                        gap: 14px 28px; padding: 22px 0;
                        border-bottom: 1px solid var(--sq-line);
                    }
                    .sq-license .sq-price-row:last-of-type { border-bottom: 0; }
                    .sq-license .sq-price-head {
                        display: flex; align-items: flex-start; gap: 14px;
                        flex: 1 1 260px; min-width: 220px;
                    }
                    .sq-license .sq-price-head .sq-icon { margin-bottom: 0; flex: 0 0 auto; }
                    .sq-license .sq-price-head h3 { margin: 0 0 4px; font-size: 1.06rem; font-weight: 800; color: var(--sq-ink); }
                    .sq-license .sq-price-head p { margin: 0; color: var(--sq-muted); font-size: .88rem; line-height: 1.55; }
                    .sq-license .sq-price-items {
                        display: flex; flex-wrap: wrap; align-items: baseline;
                        gap: 10px 26px; flex: 2 1 380px;
                    }
                    .sq-license .sq-price-item small { display: block; color: var(--sq-muted); font-size: .78rem; line-height: 1.3; margin-bottom: 2px; }
                    .sq-license .sq-price-item strong { font-size: 1.14rem; font-weight: 800; color: var(--sq-ink); white-space: nowrap; }
                    @media (max-width: 575px) {
                        .sq-license .sq-price-row { gap: 12px 16px; padding: 18px 0; }
                        .sq-license .sq-price-items { gap: 8px 18px; }
                    }
                </style>

                <div class="sq-price-row">
                    <div class="sq-price-head">
                        <div class="sq-icon teal"><i class="fas fa-truck-loading"></i></div>
                        <div>
                            <h3>Внедрение «под ключ»</h3>
                            <p>Единовременно. Установка на сервер заказчика, настройка справочников, обучение персонала, пилотная смена.</p>
                        </div>
                    </div>
                    <div class="sq-price-items">
                        <div class="sq-price-item"><small>Малый карьер, до 10 самосвалов</small><strong>350 000 ₽</strong></div>
                        <div class="sq-price-item"><small>Средний карьер, 10–30 самосвалов</small><strong>750 000 ₽</strong></div>
                        <div class="sq-price-item"><small>Крупный карьер, от 30 самосвалов</small><strong>от 1 500 000 ₽</strong></div>
                    </div>
                </div>

                <div class="sq-price-row">
                    <div class="sq-price-head">
                        <div class="sq-icon amber"><i class="fas fa-id-card"></i></div>
                        <div>
                            <h3>Лицензии и подписка на рабочие места</h3>
                            <p>Серверная лицензия — единовременно (бессрочно) за одну рабочую площадку. Подписка на рабочие места — за год, включает обновления и поддержку.</p>
                        </div>
                    </div>
                    <div class="sq-price-items">
                        <div class="sq-price-item"><small>Серверная лицензия (на инсталляцию) — единоразово</small><strong>250 000 ₽</strong></div>
                        <div class="sq-price-item"><small>Полное АРМ (диспетчер, горный мастер, сервисная служба)</small><strong>45 000 ₽/год</strong></div>
                        <div class="sq-price-item"><small>Мобильное АРМ (водитель самосвала, машинист экскаватора)</small><strong>65 000 ₽/год</strong></div>
                    </div>
                </div>

                <div class="sq-price-row">
                    <div class="sq-price-head">
                        <div class="sq-icon green"><i class="fas fa-life-ring"></i></div>
                        <div>
                            <h3>Поддержка и обновления</h3>
                            <p>Годовая подписка — процент от стоимости лицензий на рабочие места.</p>
                        </div>
                    </div>
                    <div class="sq-price-items">
                        <div class="sq-price-item"><small>Стандарт — обновления, баг-фиксы, консультации в рабочее время</small><strong>20&nbsp;%/год</strong></div>
                        <div class="sq-price-item"><small>Расширенный (приоритетное сопровождение и выделенный регламент реакции под режим работы предприятия): от 30 %/год (условия SLA согласовываются индивидуально)</div>
                    </div>
                </div>
                <div class="alert alert-success d-flex align-items-center flex-wrap mb-4" style="border-left:5px solid #28a745;">
                    <div>
                        <strong style="font-size:1.05rem;">скидки за объем:</strong>
                    Указаны базовые тарифы для стандартной конфигурации. При подключении от 15 рабочих мест (единиц техники) действуют специальные корпоративные условия и скидки за объем — точный расчет стоимости формируется индивидуально после оценки контура предприятия.
                    </div>
                </div>

                <p class="small text-muted mb-3 mt-2">
                    On-premise — развёртывание на сервере заказчика в его контуре. SaaS — развёртывание и сопровождение инфраструктуры на нашей стороне.
                </p>

                <div class="alert alert-info mt-4 mb-3">
                    <div class="sq-kicker">Альтернатива — облачная подписка SaaS</div>
                    <p class="mb-0">
                        Развёртывание на стороне разработчика. Плата за единицу техники
                        (самосвал, экскаватор) и за рабочее место (АРМ); внедрение и онбординг — единовременно.
                    </p>
                    <div class="sq-price-items mt-2">
                        <div class="sq-price-item"><small>За самосвал (с водителем)</small><strong>6 500 ₽/мес</strong></div>
                        <div class="sq-price-item"><small>За экскаватор (с машинистом)</small><strong>6 500 ₽/мес</strong></div>
                        <div class="sq-price-item"><small>За АРМ диспетчера</small><strong>4 500 ₽/мес</strong></div>
                        <div class="sq-price-item"><small>За АРМ горного мастера</small><strong>4 500 ₽/мес</strong></div>
                        <div class="sq-price-item"><small>За АРМ сервисной службы</small><strong>4 500 ₽/мес</strong></div>
                        <div class="sq-price-item"><small>Внедрение и онбординг</small><strong>350 000 ₽</strong></div>
                    </div>
                </div>

                <div class="alert alert-warning d-flex align-items-start flex-wrap mb-3" style="border-left:5px solid #ffc107;">
                    <i class="fas fa-satellite-dish mr-3 mt-1" style="color:#b8860b;"></i>
                    <div>
                        <strong>Модуль телематики ГЛОНАСС/GPS — опционально</strong>
                        <div class="small">Отдельный модуль (в разработке). Базовая конфигурация SiMqa полностью работоспособна без позиционирования подвижного состава. Модуль оплачивается дополнительно.</div>
                    </div>
                </div>

                <p class="mb-0">
                    Бесплатный прогон на исторических данных проводится до заключения договора
                    и не требует установки на инфраструктуру заказчика. После договора — внедрение
                    и 30 дней бесплатной эксплуатации, далее — платная подписка. Расширенные
                    конфигурации и интеграции — по запросу. Для получения коммерческого предложения,
                    организации пилотного тестирования или обсуждения технологического партнёрства
                    направьте запрос по контактным данным ниже.
                </p>
            </div>

        </div>
    </section>

    {{-- Подвал --}}
    <footer class="sq-footer">
        <div class="simqa-container">
            <div class="row g-5">
                <div class="col-lg-5">
                    <a href="{{ url('/') }}" class="sq-brand mb-3">
                        <span class="sq-brand-mark"><i class="fas fa-route"></i></span>
                        <span>SiMqa</span>
                    </a>
                    <p class="mt-3 mb-0">
                        Программная экосистема управления горнотранспортным комплексом в реальном времени.
                    </p>
                </div>
                <div class="col-lg-6 offset-lg-1">
                    <h3>По вопросам сотрудничества обращаться</h3>
                    <ul class="list-unstyled mb-0">
                        <li class="mb-2">
                            <i class="fas fa-envelope me-2"></i> 
                            <a href="mailto:info@simqa.ru">info@simqa.ru</a>
                        </li>
                        <li class="text-muted small">
                            Запрос демонстрации стенда, коммерческого предложения и пилотного внедрения (ответ в течение 1 рабочего дня).
                        </li>
                    </ul>                    
                </div>
            </div>
            <div class="sq-footer-bottom d-flex flex-wrap justify-content-between gap-2">
                <p class="mb-0">© {{ date('Y') }} SiMqa. Свидетельство о государственной регистрации программы для ЭВМ № 2026692706 (Роспатент).</p>
                <p class="mb-0">Все права защищены.</p>
            </div>
        </div>
    </footer>
</div>

@endsection