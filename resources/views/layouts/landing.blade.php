<!DOCTYPE html>
<html lang="ru">
<head>
  <meta charset="UTF-8">
  <meta name="viewport" content="width=device-width, initial-scale=1, shrink-to-fit=no">
  <link rel="stylesheet" href="{{ asset('plugins/bootstrap/css/bootstrap.min.css') }}">
  <meta http-equiv="x-ua-compatible" content="ie=edge">
  <title>{{ config('app.name', 'SiMqa') }} — ознакомительная страница</title>

  <!-- Font Awesome (локально, plugins/fontawesome-free 5.15.4) -->
  <link rel="stylesheet" href="{{ asset('plugins/fontawesome-free/css/all.min.css') }}">
  <!-- Roboto (локально, fonts/roboto — cyrillic+latin × 4 веса, для закрытого контура) -->
  <link rel="stylesheet" href="{{ asset('fonts/roboto/roboto.css') }}">
  @vite(['resources/js/app.js', 'resources/css/app.css'])
  @livewireStyles
  <meta name="csrf-token" content="{{ csrf_token() }}">
  <meta name="description" content="SiMqa — программная экосистема управления горнотранспортным комплексом в реальном времени. Зарегистрировано в Роспатенте (№ 2026692706), подана заявка в Единый реестр российского ПО (Минцифры РФ).">
</head>
<body>
  <!-- Глобальный контейнер для toast уведомлений (вне Livewire компонентов) -->
  <div id="global-toast-container" class="position-fixed top-0 end-0 p-3" style="z-index: 100000;"></div>

  @yield('content')

  {{-- jQuery (локально, plugins/jquery 3.6.0 slim) --}}
  <script src="{{ asset('plugins/jquery/jquery.slim.min.js') }}"></script>
  {{-- Bootstrap JS (локально, plugins/bootstrap 4.6.1 bundle — Popper уже внутри) --}}
  <script src="{{ asset('plugins/bootstrap/js/bootstrap.bundle.min.js') }}"></script>

  {{-- Глобальный обработчик Livewire уведомлений --}}
  <script>
  window.showNotification = function(message, type = 'success') {
    const container = document.getElementById('global-toast-container');
    if (!container) return;
    const bgClass = type === 'success' ? 'alert-success' :
                   type === 'error' ? 'alert-danger' :
                   type === 'warning' ? 'alert-warning' : 'alert-info';
    const toast = document.createElement('div');
    toast.className = `alert ${bgClass} alert-dismissible fade show`;
    toast.style.minWidth = '250px';
    toast.innerHTML = `${message}<button type='button' class='btn-close' data-bs-dismiss='alert' onclick="this.parentElement.remove()"></button>`;
    container.appendChild(toast);
    setTimeout(() => { toast.classList.remove('show'); setTimeout(() => toast.remove(), 300); }, 5000);
  };
  document.addEventListener('livewire:init', () => {
    Livewire.on('notify', (data) => {
      const event = Array.isArray(data) ? data[0] : data;
      if (event && event.message) window.showNotification(event.message, event.type || 'success');
    });
  });
  </script>
  @yield('scripts')
</body>
</html>