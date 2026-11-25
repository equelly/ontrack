<?php
/**
 * Livewire root-element diagnostic for main-dispatcher-panel.
 * Запуск:
 *   cd /opt/lampp/htdocs/lavue
 *   php artisan tinker --execute="require 'livewire_root_debug.php';"
 *
 * Скрипт:
 *   1. выключает APP_DEBUG (чтобы Livewire не бросал root-check)
 *   2. монтирует MainDispatcherPanel
 *   3. получает фактический HTML
 *   4. считает корневые элементы ТОЙ ЖЕ логикой, что SupportMultipleRootElementDetection
 *   5. показывает первые/последние 400 символов + каждый корень
 */

config(['app.debug' => false]);

echo "=== Монтирую MainDispatcherPanel ===\n";

try {
    $c = Livewire::mount(App\Livewire\MainDispatcherPanel::class);
} catch (\Throwable $e) {
    echo "MOUNT ERROR: " . $e->getMessage() . "\n";
    echo "  in " . $e->getFile() . ":" . $e->getLine() . "\n";
    return;
}

echo "class: " . get_class($c) . "\n";

// Получаем HTML — пробуем разные API Livewire v3
$h = null;
if (method_exists($c, 'html')) {
    $h = $c->html();
    echo "[html via ->html()]\n";
} elseif (method_exists($c, 'getLastRenderedHtml')) {
    $h = $c->getLastRenderedHtml();
    echo "[html via ->getLastRenderedHtml()]\n";
} elseif (property_exists($c, 'html') && is_string($c->html ?? null)) {
    $h = $c->html;
    echo "[html via ->html property]\n";
}

if (!$h) {
    // fallback: re-render view
    echo "[fallback: ->render()->render()]\n";
    // покажем html-related методы для диагностики
    $htmlMethods = array_filter(get_class_methods($c), fn($m) => stripos($m, 'html') !== false || stripos($m, 'render') !== false);
    echo "render/html methods: " . implode(', ', $htmlMethods) . "\n";
    try {
        $view = $c->render();
        $h = is_object($view) && method_exists($view, 'render') ? $view->render() : (string) $view;
    } catch (\Throwable $e) {
        echo "RENDER ERROR: " . $e->getMessage() . "\n";
        echo "  in " . $e->getFile() . ":" . $e->getLine() . "\n";
        return;
    }
}

echo "\n=== HTML длина ===\nLEN=" . strlen($h) . "\n";

echo "\n=== ПЕРВЫЕ 400 символов ===\n" . substr($h, 0, 400) . "\n";

echo "\n=== ПОСЛЕДНИЕ 400 символов ===\n" . substr($h, -400) . "\n";

// === ТОЧНАЯ логика Livewire SupportMultipleRootElementDetection::getRootElementCount ===
echo "\n=== Livewire root-count (вырезаем <script>/<style>, парсим DOMDocument, считаем element-детей <body>) ===\n";

$cleaned = preg_replace('/<script\b[^>]*>.*?<\/script>/si', '', $h);
$cleaned = preg_replace('/<style\b[^>]*>.*?<\/style>/si', '', $cleaned);

if (trim($cleaned) === '') {
    echo "TOTAL_ROOTS=0 (пусто после вырезания script/style)\n";
    return;
}

$dom = new DOMDocument();
@$dom->loadHTML($cleaned, LIBXML_NOERROR);
$body = $dom->getElementsByTagName('body')->item(0);

if (!$body) {
    echo "TOTAL_ROOTS=0 (нет <body>)\n";
    return;
}

$count = 0;
foreach ($body->childNodes as $child) {
    if ($child->nodeType == XML_ELEMENT_NODE) {
        $count++;
        $cls = $child->getAttribute('class');
        $id  = $child->getAttribute('id');
        $wid = $child->getAttribute('wire:id');
        echo "ROOT#" . $count . ": <" . $child->nodeName
            . ($cls ? " class='" . mb_substr($cls, 0, 60) . "'" : '')
            . ($id  ? " id='" . $id . "'" : '')
            . ($wid ? " wire:id='...'" : '')
            . ">\n";
    }
}
echo "TOTAL_ROOTS=" . $count . "\n";

if ($count > 1) {
    echo "\n!!! НАЙДЕНО >1 КОРНЯ — это причина MultipleRootElementsDetectedException !!!\n";
    echo "Смотри ROOT#2+ выше — это лишние элементы вне wrapper'а.\n";
} else {
    echo "\n✓ 1 корень — HTML чистый. Если Livewire всё равно ругается, проблема в кэше/компиляции.\n";
}
