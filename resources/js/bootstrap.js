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

// Defensive: если VITE_REVERB_APP_KEY не задан в .env — НЕ инстанциируем Echo.
// Иначе new Echo({key: undefined}) → new Pusher(undefined,…) бросает
// "You must pass your app key when you instantiate Pusher" (uncaught) и
// ломает загрузку остальных модулей бандла. Realtime-обновления отключаются,
// но Livewire-формы (включая смену статуса) работают штатно.
// Для realtime: добавь REVERB_APP_KEY + VITE_REVERB_* в .env (см. .env.example)
// и запусти `php artisan reverb:start`.
const reverbKey = import.meta.env.VITE_REVERB_APP_KEY;
if (reverbKey) {
    window.Echo = new Echo({
        broadcaster: 'reverb',
        key: reverbKey,
        wsHost: import.meta.env.VITE_REVERB_HOST || 'localhost',
        wsPort: import.meta.env.VITE_REVERB_PORT || 8080,
        wssPort: import.meta.env.VITE_REVERB_PORT || 8080,
        forceTLS: false,
        disableStats: true,
        encrypted: false,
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
    console.log('✅ Echo + Reverb инициализирован');
} else {
    console.warn('⚠️ VITE_REVERB_APP_KEY не задан в .env — Echo/Reverb отключен (realtime недоступен, Livewire-формы работают). Скопируй REVERB_APP_KEY + VITE_REVERB_* из .env.example.');
}

// ---------------------------
// OfflineQueue — буферизация действий водителя при отсутствии связи
// ---------------------------
import './offline-queue.js';
console.log('✅ OfflineQueue инициализирован');