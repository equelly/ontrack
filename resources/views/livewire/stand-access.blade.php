<div class="container py-5 min-vh-100 d-flex align-items-center">
  <div class="row justify-content-center w-100">
    <div class="col-md-6 col-lg-5">
      <div class="card shadow-lg border-0 rounded-lg">
        <div class="card-body p-4 p-md-5">
          <div class="text-center mb-4">
            <div class="d-inline-flex align-items-center justify-content-center rounded-circle mb-3" style="width:64px;height:64px;background:#eef2ff;">
              <i class="fas fa-lock" style="color:#4f46e5;font-size:1.5rem;"></i>
            </div>
            <h2 class="h4 font-weight-bold mb-1">Доступ к демо-стенду</h2>
            <p class="text-muted small mb-0">Введите пароль, чтобы открыть демо-аккаунты и войти в интерактивный стенд SiMqa.</p>
          </div>

          <form wire:submit="access">
            <div class="mb-4">
              <label for="password" class="form-label">Пароль доступа</label>
              <div class="input-group">
                <span class="input-group-text"><i class="fas fa-key"></i></span>
                <input type="password"
                       wire:model="password"
                       class="form-control @error('password') is-invalid @enderror"
                       id="password"
                       autocomplete="off"
                       autofocus>
                @error('password')
                  <div class="invalid-feedback">{{ $message }}</div>
                @enderror
              </div>
            </div>

            <button type="submit"
                    wire:loading.attr="disabled"
                    wire:target="access"
                    class="btn btn-lg w-100 text-white"
                    style="background:#4f46e5;">
              <span wire:loading.remove wire:target="access">
                <i class="fas fa-unlock me-2"></i> Открыть стенд
              </span>
              <span wire:loading wire:target="access">
                <i class="fas fa-spinner fa-spin me-2"></i> Проверка…
              </span>
            </button>
          </form>

          <hr class="my-4">
          <div class="text-center">
            <a href="{{ url('/') }}" class="text-muted small text-decoration-none">
              <i class="fas fa-arrow-left me-1"></i> Вернуться на главную
            </a>
          </div>
        </div>
      </div>
      <p class="text-center text-muted small mt-3 mb-0">
        SiMqa · Свидетельство Роспатент № 2026692706
      </p>
    </div>
  </div>
</div>