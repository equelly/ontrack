<?php
/**
 * Livewire root-element diagnostic v4: «в tinker TOTAL_ROOTS=1, в браузере
 * MultipleRootElements — почему?»
 *
 * Запуск из корня проекта:
 *   php artisan tinker --execute="require 'livewire_root_debug.php';"
 *
 * Гипотезы, которые проверяет v4:
 *   Г1. v3 считал корни НЕ логикой Livewire: вырезал <script>/<style> ДО
 *       парсинга, а Livewire (SupportMultipleRootElementDetection) парсит
 *       СЫРОЙ html и пропускает только корневые <script>-элементы. Корневой
 *       <style> Livewire считает ВТОРЫМ КОРНЕМ — v3 его не видел!
 *   Г2. В браузере компонент монтируется не напрямую, а при рендере
 *       СТРАНИЦЫ dispatcher/index (layouts.app + @section + @livewire).
 *   Г3. В tinker-прогоне v3 был app.debug=false → проверка Livewire была
 *       ВЫКЛЮЧЕНА. В браузере debug=true → проверка активна. В v4 проверка
 *       ВКЛЮЧЕНА: если корней >1 — исключение воспроизведётся В TINKER,
 *       с полным стеком.
 *   Г4. Ошибка в браузере может быть устаревшей (кэш) — laravel.log покажет,
 *       когда она реально происходила в последний раз.
 */

use Livewire\Livewire;


config(['app.debug' => true]); // как в браузере: проверка корней АКТИВНА

echo "=== Окружение ===\n";
echo 'PHP: ' . PHP_VERSION . ', libxml: ' . (defined('LIBXML_DOTTED_VERSION') ? LIBXML_DOTTED_VERSION : '?') . "\n";
echo 'app.debug: ' . var_export(config('app.debug'), true) . "\n";

$user = \App\Models\User::where('position', 'dispatcher')->first()
     ?? \App\Models\User::where('email', 'demo_disp@mine.ru')->first()
     ?? \App\Models\User::first();
if ($user) {
    \Illuminate\Support\Facades\Auth::setUser($user);
    echo "Вход как: {$user->email}\n";
} else {
    echo "!! Пользователи не найдены\n";
}

function print_throwable(\Throwable $e)
{
    echo "ОШИБКА: " . get_class($e) . ": " . $e->getMessage() . "\n";
    echo "  в " . $e->getFile() . ":" . $e->getLine() . "\n";
    foreach (array_slice(explode("\n", $e->getTraceAsString()), 0, 25) as $i => $frame) {
        echo "  #$i $frame\n";
    }
}

// === ТОЧНАЯ логика Livewire: сырой html, без вырезаний ===
function livewire_exact_roots($html)
{
    $dom = new DOMDocument();
    @$dom->loadHTML($html);
    $body = $dom->getElementsByTagName('body')->item(0);
    if (!$body) return [0, []];
    $count = 0;
    $roots = [];
    foreach ($body->childNodes as $child) {
        if ($child->nodeType == XML_ELEMENT_NODE) {
            if ($child->tagName === 'script') continue;
            $count++;
            $frag = $child->ownerDocument->saveHTML($child);
            $roots[] = '<' . $child->tagName . '> ' . mb_substr(preg_replace('/\s+/', ' ', $frag), 0, 150);
        }
    }
    return [$count, $roots];
}

function mount_and_check($label, $tag, $class)
{
    echo "\n--- {$label} (debug=true) ---\n";
    try {
        $html = Livewire::mount($class);
        if (is_object($html) && method_exists($html, '__toString')) $html = (string) $html;
    } catch (\Throwable $e) {
        echo ">>> ПРОВЕРКА СРАБОТАЛА В TINKER — ошибка воспроизведена! <<<\n";
        print_throwable($e);
        return;
    }
    echo "Mount прошёл без исключения — Livewire видит один корень\n";
    @file_put_contents(__DIR__ . "/dispatcher_mount_debug_{$tag}.html", $html);
    echo "HTML: " . strlen($html) . " байт, сохранён: dispatcher_mount_debug_{$tag}.html\n";
    [$count, $roots] = livewire_exact_roots($html);
    echo "Пересчёт ТОЧНОЙ логикой Livewire: TOTAL_ROOTS={$count}\n";
    foreach ($roots as $i => $r) {
        echo "  ROOT#" . ($i + 1) . ": {$r}\n";
    }
}

mount_and_check('Состояние 1: mount по умолчанию (trucksTab)', 'default', App\Livewire\MainDispatcherPanel::class);

if (!class_exists('RequestsStateDispatcherPanel', false)) {
    eval('class RequestsStateDispatcherPanel extends \\App\\Livewire\\MainDispatcherPanel {
        public string $activeTab = "requestsTab";
    }');
}
mount_and_check('Состояние 2: подкласс с activeTab=requestsTab', 'requests', 'RequestsStateDispatcherPanel');

// === Г2: рендер ПОЛНОЙ страницы, как это делает браузер ===
// Под разными ролями: маршрут пускает dispatcher и admin, ветки рендера
// могут отличаться (в браузере вы можете быть под админом!)
echo "\n=== Полная страница dispatcher/index (layout + @livewire) ===\n";
$roles = [
    'dispatcher' => \App\Models\User::where('position', 'dispatcher')->first(),
    'admin'      => \App\Models\User::where('position', 'admin')->first(),
];
foreach ($roles as $roleLabel => $roleUser) {
    if (!$roleUser) { echo "-- {$roleLabel}: пользователь не найден, пропускаю\n"; continue; }
    \Illuminate\Support\Facades\Auth::setUser($roleUser);
    echo "-- как {$roleUser->email} ({$roleLabel}) --\n";
    try {
        $page = view('dispatcher.index')->render();
        echo "   СТРАНИЦА OK: " . strlen($page) . " байт\n";
        @file_put_contents(__DIR__ . "/dispatcher_page_debug_{$roleLabel}.html", $page);
    } catch (\Throwable $e) {
        echo "   >>> ОШИБКА — вот она, как в браузере! <<<\n";
        print_throwable($e);
    }
}
// вернуть диспетчера для последующих проверок
if ($user) \Illuminate\Support\Facades\Auth::setUser($user);

// === Г4: когда ошибка реально происходила в последний раз? ===
echo "\n=== Последний MultipleRootElementsDetectedException в логах ===\n";
$logs = array_merge(glob(storage_path('logs/laravel.log')), glob(storage_path('logs/laravel-*.log')));
usort($logs, fn($a, $b) => filemtime($b) <=> filemtime($a));
$found = false;
foreach (array_slice($logs, 0, 3) as $logFile) {
    $size = filesize($logFile);
    $content = @file_get_contents($logFile, false, null, max(0, $size - 2000000), 2000000);
    if ($content === false || strpos($content, 'MultipleRootElements') === false) continue;
    $pos = strrpos($content, 'MultipleRootElements');
    $start = strrpos(substr($content, 0, $pos), "\n[");
    $start = ($start === false) ? max(0, $pos - 300) : $start;
    echo "--- " . basename($logFile) . " (изменён: " . date('Y-m-d H:i:s', filemtime($logFile)) . ") ---\n";
    echo substr($content, $start, 4000) . "\n";
    $found = true;
    break;
}
if (!$found) {
    echo "В новых логах MultipleRootElements НЕ найден — в приложении ошибка не бросалась.\n";
    echo "Если браузер показывает её прямо сейчас: вероятно, кэш страницы. Откройте с\n";
    echo "жёсткой перезагрузкой (Ctrl+F5) или проверьте, что открыт именно текущий код\n";
    echo "(php artisan view:clear тоже не помешает).\n";
}