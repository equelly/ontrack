{{--
    Страница 419 Page Expired — fallback для обычных (не-AJAX) запросов.
    Покажет модалку логина поверх минимального каркаса.
--}}

<x-layouts.app>

<div class="min-h-screen flex items-center justify-center bg-gray-100">
    <div class="text-center">
        <div class="text-6xl mb-4">⌛</div>
        <h1 class="text-3xl font-bold text-gray-800 mb-2">Время сессии закончилось</h1>
        <p class="text-gray-600 mb-6">
            В целях безопасности ваша сессия была завершена. <br>
            Войдите снова, чтобы продолжить работу — вы вернётесь на эту же страницу.
        </p>
        <a href="{{ route('login') }}" class="inline-block px-6 py-2 bg-amber-500 hover:bg-amber-600 text-white rounded-md font-medium transition">
            Перейти к входу
        </a>
    </div>
</div>

{{-- Модалка логина (откроется автоматически по событию session-expired) --}}
@include('includes.session-guard-modal')

<script>
    // Сразу открываем модалку — пользователь уже видел 419.
    // Флаг: после успешного логина уходим на АРМ из redirect_to
    // (reload здесь повторил бы протухший POST формы).
    window.addEventListener('DOMContentLoaded', () => {
        window.__session419Page = true;
        window.dispatchEvent(new CustomEvent('session-expired'));
    });
</script>

</x-layouts.app>
