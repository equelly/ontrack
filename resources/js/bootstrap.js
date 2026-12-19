// bootstrap.js

// ---------------------------
// CSS & Bootstrap
// ---------------------------
// Bootstrap CSS подключен через CDN в layouts/app.blade.php
// import 'bootstrap/dist/css/bootstrap.min.css';
import * as bootstrap from 'bootstrap';

// ---------------------------
// Alpine.js - НЕ ЗАПУСКАЕМ! Livewire v3 сам управляет Alpine
// ---------------------------
//import Alpine from 'alpinejs';
//window.Alpine = Alpine;
// Alpine.start(); // ← ЗАКОММЕНТИРОВАНО! Livewire v3 запускает Alpine автоматически

// ---------------------------
// Axios
// ---------------------------
import axios from 'axios';
window.axios = axios;

axios.defaults.withCredentials = true; // куки для CSRF и сессий
axios.defaults.headers.common['X-Requested-With'] = 'XMLHttpRequest';

// CSRF-токен
const csrfToken = document
    .querySelector('meta[name="csrf-token"]')
    ?.getAttribute('content');

if (csrfToken) {
    axios.defaults.headers.common['X-CSRF-TOKEN'] = csrfToken;
}

// ---------------------------
// Laravel Echo + Reverb
// ---------------------------
import Echo from 'laravel-echo';
import Pusher from 'pusher-js';
window.Pusher = Pusher;

// Runtime-конфиг Reverb: приоритет у window.REVERB_CONFIG, который сервер
// рендерит в layout (components/layouts/app.blade.php) из .env на каждый
// ответ. Бандл больше не зависит от VITE_* в момент сборки — один и тот же
// бандл работает и локально (artisan serve + reverb:start), и на VPS за
// nginx (wss://домен/app/{key} → supervisor:8081).
//
// История: инцидент 2026-12-19 — бандл собирали без VITE_REVERB_APP_KEY,
// import.meta.env запёкся пустым {} → Echo не создавался → на VPS панели
// не получали ни одного live-события (демо-прогон шёл в БД, а UI замирал
// до ручного «обновить»; локально работало, т.к. там Vite берёт env из
// .env на лету). Даже с заданным ключом старый конфиг был нерабочим вне
// localhost: wsHost fallback 'localhost' + forceTLS:false (ws) — на https-
// странице браузер блокирует mixed content.
//
// Fallback-цепочка host: window.REVERB_CONFIG.host → VITE_REVERB_HOST
// (запечённый) → window.location.hostname (host текущей страницы —
// правильный и локально, и на VPS). TLS: scheme из конфига, иначе по
// протоколу страницы (https → wss, http → ws). Порт: из конфига,
// иначе запечённый VITE_REVERB_PORT, иначе 443/80 (через nginx).
// Defensive по ключу остаётся: без ключа Echo НЕ создаём — иначе
// new Pusher(undefined) бросает uncaught и ломает остальной бандл.
const runtimeCfg = (typeof window !== 'undefined' && window.REVERB_CONFIG) || {};
const reverbKey = runtimeCfg.key || import.meta.env.VITE_REVERB_APP_KEY;
if (reverbKey) {
    const pageHttps = window.location.protocol === 'https:';
    const useTls = runtimeCfg.scheme ? runtimeCfg.scheme === 'https' : pageHttps;
    const wsHost = runtimeCfg.host || import.meta.env.VITE_REVERB_HOST || window.location.hostname;
    const wsPort = runtimeCfg.port || import.meta.env.VITE_REVERB_PORT || (useTls ? 443 : 80);
    window.Echo = new Echo({
        broadcaster: 'reverb',
        key: reverbKey,
        wsHost: wsHost,
        wsPort: wsPort,
        wssPort: wsPort,
        forceTLS: useTls,
        disableStats: true,
        encrypted: useTls,
        enabledTransports: ['ws', 'wss'],

        // ---------------------------
        // Обязательный POST и CSRF для Laravel
        // ---------------------------
        authEndpoint: '/broadcasting/auth',
        auth: {
            headers: {
                'X-CSRF-TOKEN': csrfToken,
            },
            withCredentials: true, // чтобы куки отправлялись
        },
    });
    console.log('✅ Echo + Reverb инициализирован (' + (useTls ? 'wss' : 'ws') + '://' + wsHost + ':' + wsPort + ')');
} else {
    console.warn('⚠️ Ключ Reverb не задан — Echo/Reverb отключен (realtime недоступен, Livewire-формы работают). Ключ берётся из .env сервера (REVERB_APP_KEY) через window.REVERB_CONFIG в layout, либо задай VITE_REVERB_APP_KEY в .env и пересобери бандл (npm run build).');
}

// ---------------------------
// OfflineQueue — буферизация действий водителя при отсутствии связи
// ---------------------------
import './offline-queue.js';
console.log('✅ OfflineQueue инициализирован');