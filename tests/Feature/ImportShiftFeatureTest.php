<?php

namespace Tests\Feature;

use App\Services\Simulation\ShiftDataset;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * import:shift — мост «Excel заказчика → БД + датасет сравнения».
 *
 * Контракты:
 *   1) guard: в рабочем (не демо) окружении команда отказывает — импорт,
 *      как и simulation:compare, инструмент демо-стенда;
 *   2) пустой шаблон (поля-«да» не заполнены) → валидация v1 отказывает,
 *      файл в shifts/ НЕ появляется (мусор в списке исключён);
 *   3) заполненный шаблон → датасет v1 в database/seeders/data/shifts/,
 *      виден в ShiftDataset::list() как «историческая», события/факт
 *      переносятся; повторный импорт без --force отказает;
 *   4) СПРАВОЧНИКИ СИДИРУЮТСЯ ИЗ ШАБЛОНА: на ПУСТОЙ БД импорт строит
 *      парк/забои/отвалы/зоны/коридоры (InfrastructureImporter,
 *      updateOrCreate — идемпотентно), события несут резолвнутые
 *      entity_id — сравнение больше не требует ручного совпадения
 *      номеров Excel ↔ БД;
 *   5) событие про отсутствующий в листах № — честный пропуск с варном.
 *
 * Шаблон генерируется самим тестом (мини-xlsx: 6 листов, те же колонки,
 * что в shablon_smeny_v2.xlsx) — не зависит от внешних файлов download/.
 */
class ImportShiftFeatureTest extends TestCase
{
    use RefreshDatabase;
    private string $shiftsDir;
    private string $probeName = 'test-import-shift';

    protected function setUp(): void
    {
        parent::setUp();
        config(['app.demo_mode' => true]);
        $this->shiftsDir = database_path('seeders/data/shifts');
        if (!is_dir($this->shiftsDir)) {
            mkdir($this->shiftsDir, 0755, true);
        }
        // Импортер берёт парсер из tests/sim — в dev-окружении он уже в
        // autoload (Tests\ — соседнее дерево), standalone require не нужен.
        if (!class_exists('\App\Sim\TemplateParser')) {
            require_once base_path('tests/sim/TemplateParser.php');
        }
    }

    protected function tearDown(): void
    {
        @unlink("{$this->shiftsDir}/{$this->probeName}.json");
        parent::tearDown();
    }

    /** Настоящий xlsx: zip c workbook/rels/sharedStrings/sheetN.xml. */
    private function buildXlsx(string $path, array $sheets): string
    {
        $shared = [];
        $sheetXml = [];
        $rels = [];
        $i = 0;
        foreach ($sheets as $name => $rows) {
            $i++;
            $sid = $i;
            $rels[] = '<Relationship Id="rId' . $i . '" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/worksheet" Target="worksheets/sheet' . $i . '.xml"/>';
            $cells = '';

            // строка 4 — заголовок (reader пропускает), данные с 5-й
            $rowNum = 5;
            foreach ($rows as $r) {
                $cells .= '<row r="' . $rowNum . '">';
                $col = 2; // данные от B (reader: B=0 → r[0])
                foreach ($r as $cell) {
                    $colName = \chr(64 + $col); // B, C, D...
                    $ref = $colName . $rowNum;
                    if (is_numeric($cell) && !preg_match("/^0\d/", (string) $cell)) {
                        $cells .= '<c r="' . $ref . '"><v>' . $cell . '</v></c>';
                    } else {
                        $shared[] = (string) $cell;
                        $idx = count($shared) - 1;
                        $cells .= '<c r="' . $ref . '" t="s"><v>' . $idx . '</v></c>';
                    }
                    $col++;
                }
                $cells .= '</row>';
                $rowNum++;
            }
            $sheetXml['sheet' . $i . '.xml'] = '<?xml version="1.0" encoding="UTF-8"?>'
                . '<worksheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main"><sheetData>' . $cells . '</sheetData></worksheet>';
        }
        $sharedXml = '<?xml version="1.0" encoding="UTF-8"?>'
            . '<sst xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main" count="' . count($shared) . '" uniqueCount="' . count($shared) . '">'
            . implode('', array_map(fn ($s) => '<si><t>' . htmlspecialchars($s, ENT_XML1) . '</t></si>', $shared))
            . '</sst>';
        $workbook = '<?xml version="1.0" encoding="UTF-8"?>'
            . '<workbook xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main" '
            . 'xmlns:r="http://schemas.openxmlformats.org/officeDocument/2006/relationships"><sheets>';
        for ($j = 1; $j <= $i; $j++) {
            $workbook .= '<sheet name="' . htmlspecialchars(array_keys($sheets)[$j - 1], ENT_XML1) . '" sheetId="' . $j . '" r:id="rId' . $j . '"/>';
        }
        $workbook .= '</sheets></workbook>';
        $relsXml = '<?xml version="1.0" encoding="UTF-8"?>'
            . '<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">'
            . implode('', $rels)
            . '<Relationship Id="rId' . ($i + 1) . '" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/sharedStrings" Target="sharedStrings.xml"/>'
            . '</Relationships>';

        $zip = new \ZipArchive();
        $zip->open($path, \ZipArchive::CREATE | \ZipArchive::OVERWRITE);
        $zip->addFromString('[Content_Types].xml', '<?xml version="1.0" encoding="UTF-8"?>'
            . '<Types xmlns="http://schemas.openxmlformats.org/package/2006/content-types">'
            . '<Default Extension="rels" ContentType="application/vnd.openxmlformats-package.relationships+xml"/>'
            . '<Default Extension="xml" ContentType="application/xml"/>'
            . '<Override PartName="/xl/workbook.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.sheet.main+xml"/>'
            . '<Override PartName="/xl/sharedStrings.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.sharedStrings+xml"/>'
            . '<Override PartName="/xl/_rels/workbook.xml.rels" ContentType="application/vnd.openxmlformats-package.relationships+xml"/>'
            . implode('', array_map(fn ($n) => '<Override PartName="/xl/worksheets/' . $n . '" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.worksheet+xml"/>', array_keys($sheetXml)))
            . '</Types>');
        $zip->addFromString('xl/workbook.xml', $workbook);
        $zip->addFromString('xl/_rels/workbook.xml.rels', $relsXml);
        $zip->addFromString('xl/sharedStrings.xml', $sharedXml);
        foreach ($sheetXml as $n => $xml) {
            $zip->addFromString('xl/worksheets/' . $n, $xml);
        }
        $zip->close();
        return $path;
    }

    /** Лист «Смена»: параметры + KPI факта (те же метки, что в шаблоне v2). */
    private function shiftSheet(): array
    {
        return [
            ['Дата', '2026-11-20'],
            ['Смена — с', '08:00'],
            ['Смена — по', '20:00'],
            ['Средняя скорость движения', 24.5],
            ['Среднее время погрузки', 5.2],
            ['Среднее время разгрузки', 3.1],
            ['Среднее расстояние перевозки', 4.3],
            ['Холостой пробег — всего', 86.4],
            ['Холостой пробег', 36.5],
            ['КИО самосвалов', 78.4],
            ['КИО экскаваторов', 63.2],
            ['Простои самосвалов — всего', 312],
            ['Средний простой самосвала', 26],
            ['Простои экскаваторов — всего', 418],
            ['Средний простой экскаватора', 139],
            ['Количество рейсов', 96],
            ['Объём горной массы', 5760],
        ];
    }

    /** Ночная смена: интервал через полночь 20:00→08:00 (тип вычислит парсер). */
    private function shiftSheetNight(): array
    {
        return [
            ['Дата', '2026-11-21'],
            ['Смена — с', '20:00'],
            ['Смена — по', '08:00'],
            ['Средняя скорость движения', 24.0],
            ['Среднее время погрузки', 5.0],
            ['Среднее время разгрузки', 3.0],
            ['Среднее расстояние перевозки', 4.0],
            ['Количество рейсов', 80],
            ['Объём горной массы', 4800],
        ];
    }

    private function sheetsFilled(): array
    {
        return [
            'Смена' => $this->shiftSheet(),
            'События' => [
                ['08:15', 'самосвал', 1, 'оргпростой', 20],
                ['09:40', 'экскаватор', 2, 'ТО/ремонт', 45],
            ],
            'Самосвалы' => [
                [1, 'К-701', 'БелАЗ-7513', 130, 60, 'да'],
                [2, 'К-702', 'БелАЗ-7513', 130, 60, 'да'],
            ],
            'Экскаваторы (забои)' => [
                [1, 'Забой-1', 'ЭКГ-8И', 'руда', 5, 'да'],
                [2, 'Забой-2', 'ЭКГ-5А', 'вскрыша', 6, 'да'],
            ],
            'Отвалы и зоны' => [
                ['Отвал-1', 'Зона-1', 50000, 12000, 'да', 'руда', 34.5, 0.5, 0.5],
            ],
            'Расстояния' => [
                [1, 'Отвал-1', 4.3],
                [2, 'Отвал-1', 5.1],
            ],
        ];
    }

    public function test_guard_blocks_import_in_production(): void
    {
        config(['app.demo_mode' => false]);
        $this->artisan('import:shift', ['xlsx' => '/dev/null'])
            ->expectsOutputToContain('Демо-режим отключён')
            ->assertExitCode(1);
    }

    public function test_missing_file_is_rejected(): void
    {
        $this->artisan('import:shift', ['xlsx' => '/nonexistent-shift.xlsx'])
            ->expectsOutputToContain('Файл не найден')
            ->assertExitCode(1);
    }

    /**
     * Свежий деплой: ни storage-каталога шаблонов, ни xlsx в нём.
     *
     * import:shift без пути сам создаёт storage/app/simulation/templates/
     * (git пустые каталоги не хранит — чтобы «положить файл и запустить
     * команду» не требовало шага mkdir) и отказывает ПОНЯТНО, пока файл
     * заказчика туда не положили.
     */
    public function test_no_argument_creates_templates_dir_when_absent(): void
    {
        $dir = storage_path('app/simulation/templates');
        $existed = is_dir($dir);
        if ($existed) {
            // Изолируем: прячем существующее содержимое (не чужие файлы).
            $stash = glob("{$dir}/*.xlsx") ?: [];
            foreach ($stash as $f) {
                @rename($f, $f . '.hidden');
            }
        } else {
            @rmdir($dir); // на случай пустого остатка
        }

        try {
            $this->artisan('import:shift', [])
                ->expectsOutputToContain('templates/ пуст')
                ->assertExitCode(1);
            // Каталог создан сам (следующий запуск увидит уже готовое место).
            $this->assertDirectoryExists($dir);
        } finally {
            foreach (glob("{$dir}/*.hidden") ?: [] as $f) {
                @rename($f, substr($f, 0, -strlen('.hidden')));
            }
        }
    }

    public function test_incomplete_template_fails_validation(): void
    {
        // KPI не заполнен: «Количество рейсов»/«Объём» отсутствуют.
        $sheets = $this->sheetsFilled();
        $sheets['Смена'] = array_filter($sheets['Смена'], fn ($r) => !in_array($r[0], ['Количество рейсов', 'Объём горной массы'], true));
        $xlsx = $this->buildXlsx(tempnam(sys_get_temp_dir(), 'imp') . '.xlsx', $sheets);

        $this->artisan('import:shift', ['xlsx' => $xlsx, '--name' => $this->probeName])
            ->expectsOutputToContain('не прошёл валидацию')
            ->assertExitCode(1);
        $this->assertFileDoesNotExist("{$this->shiftsDir}/{$this->probeName}.json");

        @unlink($xlsx);
    }

    public function test_filled_template_imports_into_list(): void
    {
        $xlsx = $this->buildXlsx(tempnam(sys_get_temp_dir(), 'imp') . '.xlsx', $this->sheetsFilled());

        $this->artisan('import:shift', ['xlsx' => $xlsx, '--name' => $this->probeName])
            ->expectsOutputToContain('Импорт завершён')
            ->assertExitCode(0);

        $file = "{$this->shiftsDir}/{$this->probeName}.json";
        $this->assertFileExists($file);
        $ds = ShiftDataset::load($this->probeName);
        $this->assertSame('historical', $ds->origin());
        $this->assertSame('2026-11-20', $ds->shiftDate());
        $this->assertSame('day', $ds->shiftType());
        $this->assertCount(2, $ds->events());
        $this->assertSame(96, $ds->actualResults()['trips_count']);
        $this->assertSame(5760.0, (float) $ds->actualResults()['total_volume_m3']);
        // Датасет виден в списке UI.
        $this->assertArrayHasKey($this->probeName, ShiftDataset::list());

        // Повторный импорт без --force отказывает.
        $this->artisan('import:shift', ['xlsx' => $xlsx, '--name' => $this->probeName])
            ->expectsOutputToContain('уже существует')
            ->assertExitCode(1);
        // С --force — перезаписывает.
        $this->artisan('import:shift', ['xlsx' => $xlsx, '--name' => $this->probeName, '--force' => true])
            ->assertExitCode(0);

        @unlink($xlsx);
    }

    /**
     * Смена = просто интервал «с ... по ...»: тип смены оператор НЕ выбирает.
     * Интервал 20:00→08:00 переходит полночь → парсер вычисляет «ночь»,
     * длительность 12ч, события после полуночи относятся к этой смене.
     */
    public function test_night_interval_over_midnight_is_computed(): void
    {
        $sheets = $this->sheetsFilled();
        $sheets['Смена'] = $this->shiftSheetNight();
        // Событие в 02:30 — после полуночи ночной смены (начало 20:00).
        $sheets['События'] = [
            ['21:15', 'самосвал', 1, 'оргпростой', 20],
            ['02:30', 'экскаватор', 2, 'поломка', 45],
        ];
        $xlsx = $this->buildXlsx(tempnam(sys_get_temp_dir(), 'night') . '.xlsx', $sheets);

        $this->artisan('import:shift', ['xlsx' => $xlsx, '--name' => 'night-probe', '--force' => true])
            ->expectsOutputToContain('Импорт завершён')
            ->assertExitCode(0);

        $ds = ShiftDataset::load('night-probe');
        $this->assertSame('night', $ds->shiftType());
        $this->assertSame('2026-11-21', $ds->shiftDate());
        // Оба события дошли (второе — из «следующих суток»).
        $this->assertCount(2, $ds->events());
        // Время в датасете хранится как ЧЧ:ММ (как в листе «События»);
        // сортировка — хронологическая: 21:15 раньше 02:30-следующих-суток.
        $events = $ds->events();
        $this->assertSame('21:15', $events[0]['time']);
        $this->assertSame('02:30', $events[1]['time']);
        @unlink($xlsx);
        @unlink("{$this->shiftsDir}/night-probe.json");
    }

    /**
     * ГЛАВНЫЙ контракт этой итерации: данные заказчика САМИ наполняют БД.
     *
     * Пустая база (никакого quarry.json/предварительного засева) + заполненный
     * шаблон → после импорта в БД есть парк/забои/отвалы/зоны/коридоры, а
     * события датасета несут РЕЗОЛВНУТЫЕ entity_id (compare больше не
     * зависит от «номера в Excel совпали с БД руками»).
     */
    public function test_import_seeds_infrastructure_from_scratch(): void
    {
        // Полностью пустая БД: никаких справочников до импорта.
        $this->assertSame(0, \App\Models\Truck::count());
        $this->assertSame(0, \App\Models\Miner::count());
        $this->assertSame(0, \App\Models\Dump::count());

        $xlsx = $this->buildXlsx(tempnam(sys_get_temp_dir(), 'imp') . '.xlsx', $this->sheetsFilled());
        $this->artisan('import:shift', ['xlsx' => $xlsx, '--name' => $this->probeName])
            ->expectsOutputToContain('Справочники карьера засеяны')
            ->assertExitCode(0);

        // Справочники построены ИЗ ШАБЛОНА (коды заказчика, не quarry.json).
        $this->assertSame(2, \App\Models\Truck::count());
        $this->assertSame(2, \App\Models\Miner::count());
        $this->assertSame(1, \App\Models\Dump::count());
        $this->assertSame(1, \App\Models\Zone::count());
        $this->assertSame(2, \App\Models\MinerDumpDistance::count());
        $this->assertSame(2, \App\Models\Rock::count()); // руда + вскрыша из листа забоев
        $this->assertTrue(\App\Models\Truck::where('number', 'К-701')->exists());
        $this->assertTrue(\App\Models\Miner::where('name_miner', 'Забой-1')->exists());

        // События датасета уже резолвнуты в id засеянных сущностей.
        $events = ShiftDataset::load($this->probeName)->events();
        $this->assertSame('К-701', $events[0]['entity_ref']);
        $this->assertNotNull($events[0]['entity_id']);
        $this->assertSame(
            \App\Models\Truck::where('number', 'К-701')->value('id'),
            $events[0]['entity_id']
        );
        $this->assertSame('Забой-2', $events[1]['entity_ref']);
        $this->assertSame(
            \App\Models\Miner::where('name_miner', 'Забой-2')->value('id'),
            $events[1]['entity_id']
        );

        // Идемпотентность: повторный импорт (--force) не плодит дубликатов.
        $this->artisan('import:shift', ['xlsx' => $xlsx, '--name' => $this->probeName, '--force' => true])
            ->assertExitCode(0);
        $this->assertSame(2, \App\Models\Truck::count());
        $this->assertSame(2, \App\Models\Miner::count());
        $this->assertSame(1, \App\Models\Zone::count());

        @unlink($xlsx);
    }

    /** Событие про №, которого нет в листе «Самосвалы», — честный пропуск с варном. */
    public function test_event_with_unknown_entity_is_dropped_with_warning(): void
    {
        $sheets = $this->sheetsFilled();
        // №7 не существует в листе «Самосвалы» (1 и 2).
        $sheets['События'][] = ['10:30', 'самосвал', 7, 'поломка', 40];
        $xlsx = $this->buildXlsx(tempnam(sys_get_temp_dir(), 'imp') . '.xlsx', $sheets);

        $this->artisan('import:shift', ['xlsx' => $xlsx, '--name' => $this->probeName])
            ->expectsOutputToContain('не в листах шаблона')
            ->assertExitCode(0);

        // Событие-фантом не попало в датасет, валидные — на месте.
        $events = ShiftDataset::load($this->probeName)->events();
        $this->assertCount(2, $events);
        foreach ($events as $ev) {
            $this->assertNotNull($ev['entity_id']);
        }

        @unlink($xlsx);
    }
}
