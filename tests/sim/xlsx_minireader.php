<?php
/**
 * xlsx_minireader — чтение всех листов xlsx как массивов строк.
 * Без зависимостей: zip-архив + simplexml. Хватает для простых шаблонов
 * (значения: строки/числа, sharedStrings, inline не нужен).
 *
 * Формат: xlsx_read_all('файл.xlsx') →
 *   ['Имя листа' => [[B,C,D,...], ...], ...]  — строки данных от 5-й,
 *   колонки с B (r[0] = колонка B). Заголовочная строка пропущена.
 *
 * Для генерации шаблона использовался base.py: заголовки в строке 4,
 * данные с 5-й, канва B2. Строки-«секции» (лист «Смена») фильтруются
 * вызывающим кодом по содержимому.
 */

function xlsx_read_all(string $path): array
{
    $zip = new \ZipArchive();
    if ($zip->open($path, \ZipArchive::RDONLY) !== true) {
        throw new \RuntimeException("Не удалось открыть xlsx: {$path}");
    }

    // sharedStrings
    $shared = [];
    $ssXml = $zip->getFromName('xl/sharedStrings.xml');
    if ($ssXml !== false) {
        $ss = \simplexml_load_string($ssXml);
        foreach ($ss->si as $si) {
            $text = '';
            if (isset($si->t)) {
                $text .= (string) $si->t; // sharedStrings без richText
            } elseif (isset($si->r)) {
                // richText: t в каждом run
                foreach ($si->r as $run) {
                    $text .= (string) ($run->t ?? '');
                }
            }
            $shared[] = $text;
        }
    }

    // карта rels → пути листов по именам
    $wb = \simplexml_load_string($zip->getFromName('xl/workbook.xml'));
    $rels = \simplexml_load_string($zip->getFromName('xl/_rels/workbook.xml.rels'));
    $relTarget = [];
    foreach ($rels->Relationship as $rel) {
        $relTarget[(string) $rel['Id']] = (string) $rel['Target'];
    }

    $ns = $wb->getNamespaces(true);
    $sheets = [];
    foreach ($wb->sheets->sheet as $sheet) {
        $name = (string) $sheet['name'];
        $rid = (string) $sheet['r:id'] ?? (string) $sheet->attributes($ns['r'] ?? 'r')->id;
        // r:id может лежать в атрибутах ns
        if ($rid === '') {
            $rid = (string) $sheet->attributes('r', true)->id;
        }
        $target = $relTarget[$rid] ?? null;
        if ($target === null) {
            continue;
        }
        $target = \str_starts_with($target, '/') ? \ltrim($target, '/') : 'xl/' . $target;
        if ($target === 'xl/worksheets/sheet1.xml') {
            // already ok
        }
        $xml = $zip->getFromName($target);
        if ($xml === false) {
            continue;
        }
        $sheets[$name] = xlsx_parse_sheet($xml, $shared);
    }

    $zip->close();
    return $sheets;
}

/**
 * Разбор одного листа → строки данных (от 5-й строки), колонки от B.
 */
function xlsx_parse_sheet(string $xml, array $shared): array
{
    $sheet = \simplexml_load_string($xml);
    $rowsOut = [];

    foreach ($sheet->sheetData->row as $row) {
        $rowNum = (int) $row['r'];
        if ($rowNum < 5) {
            continue; // 1 отступ, 2 заголовок, 3 спейсер, 4 шапка таблицы
        }

        $cells = [];
        foreach ($row->c as $c) {
            $ref = (string) $c['r'];               // например "C7"
            $col = \preg_replace('/\d+/', '', $ref); // "C"
            $colIdx = \col_letter_to_idx($col);     // B=0, C=1, ...
            if ($colIdx < 0) {
                continue;
            }
            $type = (string) $c['t'];
            $v = $c->v ?? null;
            $value = null;
            if ($type === 's' && $v !== null) {
                $idx = (int) (string) $v;
                $value = $shared[$idx] ?? '';
            } elseif ($type === 'inlineStr' && isset($c->is->t)) {
                $value = (string) $c->is->t;
            } elseif ($v !== null) {
                $raw = (string) $v;
                $value = \is_numeric($raw) ? 0 + $raw : $raw;
            }
            if ($value !== null && $value !== '') {
                $cells[$colIdx] = $value;
            }
        }

        if ($cells === []) {
            continue; // пустая строка
        }
        $maxIdx = \max(\array_keys($cells));
        $rowsOut[] = \array_map(
            fn($i) => $cells[$i] ?? null,
            \range(0, $maxIdx)
        );
    }

    return $rowsOut;
}

/** A=−1 (канва с B), B=0, C=1, ... */
function col_letter_to_idx(string $col): int
{
    $n = 0;
    foreach (\str_split($col) as $ch) {
        $n = $n * 26 + (\ord(\strtoupper($ch)) - 64);
    }
    return $n - 2; // B → 0
}
