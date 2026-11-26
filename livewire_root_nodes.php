<?php
// livewire_root_nodes.php — печатает верхний уровень разметки компонента
// так, как его видит детектор Livewire (SupportMultipleRootElementDetection).

if (! function_exists('app')) {
    require __DIR__ . '/vendor/autoload.php';
    $app = require __DIR__ . '/bootstrap/app.php';
    $app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
}

 $root_name    = 'main-dispatcher-panel';  // или 'requests-state-dispatcher-panel'
 $mount_params = [];                       // например ['activeTab' => 'requestsTab']

if (! auth()->check()) {
    try {
        auth()->login(App\Models\User::where('email', 'demo_disp@mine.ru')->first());
    } catch (Throwable $e) {
        echo 'Вход не удался, продолжаю без авторизации: ' . $e->getMessage() . PHP_EOL;
    }
}

// Детектор срабатывает только при app.debug=true — выключаем его на время mount.
config(['app.debug' => false]);
try {
    $html = app('livewire')->mount($root_name, $mount_params);
} catch (Throwable $e) {
    $html = null;
    echo 'Mount упал с другой ошибкой: ' . $e->getMessage() . PHP_EOL;
} finally {
    config(['app.debug' => true]);
}

if (! is_string($html)) { echo 'HTML не получен.' . PHP_EOL; return; }

function lrn_strip_scripts(string $html): string
{
    $html = preg_replace('/<script\b[^>]*>.*?<\/script>/si', '', $html);
    return preg_replace('/<style\b[^>]*>.*?<\/style>/si', '', $html);
}

function lrn_top_nodes(string $html): array
{
    $dom = new DOMDocument();
    libxml_use_internal_errors(true);
    $dom->loadHTML($html, LIBXML_NOERROR);
    libxml_clear_errors();
    $nodes = [];
    $body = $dom->getElementsByTagName('body')->item(0);
    if ($body) {
        foreach ($body->childNodes as $child) {
            if ($child->nodeType === XML_ELEMENT_NODE) {
                $nodes[] = $child;
            }
        }
    }
    return $nodes;
}

function lrn_describe(DOMElement $n): string
{
    $attrs = [];
    foreach (['id', 'class'] as $a) {
        if ($n->hasAttribute($a)) {
            $attrs[] = $a . '="' . mb_substr($n->getAttribute($a), 0, 60) . '"';
        }
    }
    if ($n->hasAttribute('wire:id')) {
        $attrs[] = 'wire:id="' . $n->getAttribute('wire:id') . '"';
    }
    return '<' . $n->nodeName . ($attrs ? ' ' . implode(' ', $attrs) : '') . '>';
}

echo PHP_EOL . 'Компонент: ' . $root_name . ' | длина HTML: ' . strlen($html) . PHP_EOL . PHP_EOL;

 $raw      = lrn_top_nodes($html);
 $stripped = lrn_top_nodes(lrn_strip_scripts($html));

echo 'A) Верхний уровень БЕЗ вырезания <script>/<style> — ' . count($raw) . ' элемент(ов):' . PHP_EOL;
foreach ($raw as $i => $n) { echo '   #' . ($i + 1) . ' ' . lrn_describe($n) . PHP_EOL; }
echo PHP_EOL;
echo 'B) Верхний уровень С вырезанием <script>/<style> — ' . count($stripped) . ' элемент(ов):' . PHP_EOL;
foreach ($stripped as $i => $n) { echo '   #' . ($i + 1) . ' ' . lrn_describe($n) . PHP_EOL; }
echo PHP_EOL;

if (count($stripped) > 1) {
    echo 'ВЫВОД: лишние корни — реальные HTML-элементы, см. список B начиная с #2.' . PHP_EOL;
} elseif (count($raw) > 1) {
    echo 'ВЫВОД: лишние корни исчезают после вырезания скриптов — виноваты <script>/<style> в корне (старый Livewire + libxml 2.9.14).' . PHP_EOL;
} else {
    echo 'ВЫВОД: здесь один корень — проверка должна была бы пройти. Пришлите этот вывод целиком.' . PHP_EOL;
}