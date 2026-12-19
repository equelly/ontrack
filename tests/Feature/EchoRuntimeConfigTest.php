<?php

namespace Tests\Feature;

use PHPUnit\Framework\TestCase;

/**
 * Guard-тест после инцидента «на VPS панели не обновляются, локально всё
 * работает» (2026-12-19).
 *
 * Причина: production-бандл собирали без VITE_REVERB_APP_KEY — import.meta.env
 * запёкся пустым {}, Echo не создавался, браузер не подключался к Reverb.
 * Локально работало через npm run dev (env берётся из .env на лету), а на
 * VPS использовался готовый бандл из репозитория → панели не получали ни
 * одного live-события: демо-прогон шёл в БД, UI замирал до ручного «обновить».
 *
 * Фикс: сервер рендерит window.REVERB_CONFIG в layout из .env на каждый
 * ответ; bootstrap.js берёт конфиг из него, с fallback на host страницы.
 * Тест фиксирует все три звена механизма:
 *  1) layout инжектит window.REVERB_CONFIG (@js из .env сервера);
 *  2) bootstrap.js читает его ДО import.meta.env и имеет fallback
 *     window.location.hostname (правильный host и локально, и на VPS),
 *     TLS — по протоколу страницы (https → wss, иначе mixed content);
 *  3) СОБРАННЫЙ бандл содержит runtime-путь — защита от регрессии
 *     «поправили исходники, забыли npm run build» (именно так бандл
 *     остался с пустым env на VPS).
 */
class EchoRuntimeConfigTest extends TestCase
{
    private string $root;

    protected function setUp(): void
    {
        $this->root = dirname(__DIR__, 2);
    }

    public function test_layout_injects_runtime_reverb_config(): void
    {
        $layout = file_get_contents($this->root . '/resources/views/components/layouts/app.blade.php');
        $this->assertNotFalse($layout, 'layout не найден');

        $this->assertStringContainsString('window.REVERB_CONFIG', $layout,
            'layout обязан инжектить window.REVERB_CONFIG — runtime-конфиг из .env сервера');
        $this->assertStringContainsString('VITE_REVERB_HOST', $layout,
            'в инжекте должны использоваться те же VITE_* имена, что в .env.example и deploy/README.md');
    }

    public function test_bootstrap_prefers_runtime_config_and_page_host(): void
    {
        $js = file_get_contents($this->root . '/resources/js/bootstrap.js');
        $this->assertNotFalse($js, 'bootstrap.js не найден');

        // Ключ: сначала runtime-конфиг, затем запечённый VITE_* — не наоборот.
        $this->assertMatchesRegularExpression(
            '/runtimeCfg\.key\s*\|\|\s*import\.meta\.env\.VITE_REVERB_APP_KEY/',
            $js,
            'ключ Echo должен браться сначала из window.REVERB_CONFIG, затем из VITE_*'
        );

        // Fallback host страницы: на VPS за nginx это домен, локально — localhost.
        // Жёсткий 'localhost' в fallback — та самая ошибка, из-за которой бандл
        // не работал вне машины сборки.
        $this->assertStringContainsString('window.location.hostname', $js,
            'fallback wsHost обязан быть window.location.hostname, а не localhost');

        // TLS по протоколу страницы: на https нельзя отдавать ws (mixed content).
        $this->assertStringContainsString("window.location.protocol === 'https:'", $js,
            'wss/ws должны выбираться по протоколу страницы');
    }

    public function test_built_bundle_contains_runtime_path(): void
    {
        $manifest = json_decode((string) file_get_contents($this->root . '/public/build/manifest.json'), true);
        $this->assertIsArray($manifest);
        $entry = $manifest['resources/js/app.js']['file'] ?? null;
        $this->assertNotNull($entry, 'manifest.json должен содержать entry resources/js/app.js');

        $bundle = file_get_contents($this->root . '/public/build/' . $entry);
        $this->assertNotFalse($bundle, "бандл {$entry} не найден");

        $this->assertStringContainsString('window.REVERB_CONFIG', $bundle,
            "собранный бандл ({$entry}) потерял runtime-путь конфига — пересобери ассеты: npm run build");
        $this->assertStringContainsString('window.location.hostname', $bundle,
            "собранный бандл ({$entry}) должен иметь fallback на host страницы");
    }
}
