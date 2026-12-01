<?php
/**
 * Поиск дисбаланса парных Blade-директив ( причина "expecting elseif/else/endif" ).
 *
 * Запуск из корня проекта:
 *   php check-blade-balance.php [путь-до-resources/views]
 *
 * По умолчанию сканирует resources/views.
 * Выводит только файлы с реальным дисбалансом (с false-positive пометками).
 */

$root = $argv[1] ?? 'resources/views';

// Пары директив, компилирующихся в if():/endif; (дают "expecting endif")
// + структурные пары (дают "unexpected end of file").
$pairs = [
    ['@if',      '@endif'],
    ['@unless',  '@endunless'],
    ['@isset',   '@endisset'],
    ['@empty',   '@endempty'],   // standalone; @empty ВНУТРИ @forelse — норм, см. ниже
    ['@auth',    '@endauth'],
    ['@guest',   '@endguest'],
    ['@can',     '@endcan'],
    ['@cannot',  '@endcannot'],
    ['@canany',  '@endcanany'],
    ['@env',     '@endenv'],
    ['@hasSection', '@endhasSection'],
    ['@error',   '@enderror'],
    ['@production', '@endproduction'],
    ['@forelse', '@endforelse'],  // @empty внутри @forelse не считает
    ['@foreach', '@endforeach'],
    ['@for',     '@endfor'],
    ['@switch',  '@endswitch'],
    ['@php',     '@endphp'],
    ['@verbatim','@endverbatim'],
    ['@once',    '@endonce'],
];

$rii = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS));
$bad = 0;
$checked = 0;
foreach ($rii as $f) {
    if (!$f->isFile() || !str_ends_with($f->getFilename(), '.blade.php')) continue;
    $checked++;
    $path = $f->getPathname();
    $s = file_get_contents($path);

    // 1) выкинуть Blade-комментарии {{-- ... --}}
    $s = preg_replace('/\{\{--.*?--\}\}/s', '', $s);
    // 2) выкинуть @verbatim ... @endverbatim (там @if — literal)
    $s = preg_replace('/@verbatim.*?@endverbatim/s', '', $s);
    // 3) @empty внутри @forelse — это разделитель, не standalone @empty.
    //    Эвристика: если @forelse >= @endforelse, считаем @empty безопасными.
    $forelse = preg_match_all('/@forelse\b/', $s);
    $endforelse = preg_match_all('/@endforelse\b/', $s);
    $emptySafe = ($forelse > 0 && $forelse === $endforelse) ? $forelse : 0;

    foreach ($pairs as [$o, $c]) {
        $no = preg_match_all('/' . preg_quote($o, '/') . '(?=\W|$)/', $s);
        $nc = preg_match_all('/' . preg_quote($c, '/') . '(?=\W|$)/', $s);

        // false-positive: @section('x', 'y') — one-shot форма (без @endsection)
        if ($o === '@section') {
            // одно-shot @section('name', 'content') имеют запятую внутри скобок
            $oneshot = preg_match_all('/@section\(\s*[\'"][^\'"]+[\'"]\s*,/', $s);
            $no -= $oneshot;
            if ($no < 0) $no = 0;
        }
        // false-positive: @empty внутри @forelse
        if ($o === '@empty' && $emptySafe > 0) {
            $no -= min($no, $emptySafe);
        }

        if ($no !== $nc) {
            echo "  $path:  $o=$no / $c=$nc\n";
            $bad++;
        }
    }
}
echo "\nПроверено файлов: $checked\n";
echo $bad === 0
    ? "✓ Дисбалансов не найдено — причина ошибки НЕ в blade-директивах.\n"
    : "Найдено $bad дисбаланс(ов). Файл с @if>@endif — кандидат на «expecting endif».\n";
