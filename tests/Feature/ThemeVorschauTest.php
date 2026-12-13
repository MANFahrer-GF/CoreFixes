<?php

declare(strict_types=1);

namespace Modules\CoreFixes\Tests\Feature;

use App\Models\User;
use Igaster\LaravelTheme\Facades\Theme;
use Illuminate\Support\Facades\Route;
use Modules\CoreFixes\Http\Middleware\ThemeVorschau;
use Tests\TestCase;

/**
 * FIX 16: Theme-Vorschau nur für einzelne Konten (GSG 13.12.2026).
 * Lauf: im Ordner ~/Claude/phpvms-7
 * `vendor/bin/phpunit <pfad>/CoreFixes/tests/Feature/ThemeVorschauTest.php`
 *
 * Normales Theme hier "seven", Vorschau-Theme "default" (beide liegen im Prüfstand).
 * Die Anfragen gehen durch den Router und die ganze Gruppe `web`, also auch
 * durch SetActiveTheme des Kerns.
 */
final class ThemeVorschauTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        $basis = realpath(__DIR__.'/../..');
        spl_autoload_register(static function (string $klasse) use ($basis): void {
            if (str_starts_with($klasse, 'Modules\\CoreFixes\\')) {
                $datei = $basis.'/'.str_replace('\\', '/', substr($klasse, strlen('Modules\\CoreFixes\\'))).'.php';
                if (is_file($datei)) {
                    require_once $datei;
                }
            }
        }, true, true);

        $this->updateSetting('general.theme', 'seven');
        $this->app->make(\Illuminate\Routing\Router::class)->pushMiddlewareToGroup('web', ThemeVorschau::class);
        Route::middleware('web')->get('/_tv', fn () => Theme::get());
        Route::middleware('web')->get('/admin/_tv', fn () => Theme::get());
    }

    protected function tearDown(): void
    {
        $this->setzeEinstellung(null);
        $ordner = rtrim((string) config('themes.themes_path'), '/').'/CfVorschauNeu';
        @unlink($ordner.'/theme.json');
        @rmdir($ordner);
        parent::tearDown();
    }

    private function setzeEinstellung(?string $wert): void
    {
        if ($wert === null) {
            unset($_ENV['GSG_THEME_VORSCHAU'], $_SERVER['GSG_THEME_VORSCHAU']);
            putenv('GSG_THEME_VORSCHAU');

            return;
        }
        $_ENV['GSG_THEME_VORSCHAU'] = $_SERVER['GSG_THEME_VORSCHAU'] = $wert;
        putenv('GSG_THEME_VORSCHAU='.$wert);
    }

    public function test_freigeschaltetes_konto_sieht_vorschau_andere_nicht(): void
    {
        $thomas = User::factory()->create();
        $anderer = User::factory()->create();
        $this->setzeEinstellung('default:'.$thomas->id);

        $this->actingAs($thomas)->get('/_tv')->assertOk()->assertSeeText('default');
        $this->actingAs($anderer)->get('/_tv')->assertOk()->assertSeeText('seven');
    }

    public function test_gast_und_adminweg_bleiben_unveraendert(): void
    {
        $thomas = User::factory()->create();
        $this->setzeEinstellung('default:'.$thomas->id);

        $this->get('/_tv')->assertOk()->assertSeeText('seven');
        // Admin: der Kern setzt dort kein Theme, die Vorschau auch nicht.
        $this->actingAs($thomas)->get('/admin/_tv')->assertOk()->assertDontSeeText('default');
    }

    public function test_ohne_eintrag_oder_mit_unbekanntem_theme_nichts(): void
    {
        $thomas = User::factory()->create();

        $this->actingAs($thomas)->get('/_tv')->assertOk()->assertSeeText('seven');

        $this->setzeEinstellung('GibtEsNicht:'.$thomas->id);
        $this->actingAs($thomas)->get('/_tv')->assertOk()->assertSeeText('seven');
    }

    public function test_neu_hochgeladenes_theme_ohne_cacheeintrag_greift(): void
    {
        // Wie auf Live: Ordner mit theme.json liegt da, die Theme-Liste im Cache kennt ihn nicht.
        $ordner = rtrim((string) config('themes.themes_path'), '/').'/CfVorschauNeu';
        @mkdir($ordner);
        file_put_contents($ordner.'/theme.json', '{"name":"CfVorschauNeu","extends":null}');
        $this->assertFalse(Theme::exists('CfVorschauNeu'));

        $thomas = User::factory()->create();
        $this->setzeEinstellung('CfVorschauNeu:'.$thomas->id);
        $this->actingAs($thomas)->get('/_tv')->assertOk()->assertSeeText('CfVorschauNeu');
    }

    public function test_aus_und_an_schalten_in_der_sitzung(): void
    {
        $thomas = User::factory()->create();
        $this->setzeEinstellung('default:'.$thomas->id);

        $this->actingAs($thomas)->get('/_tv?vorschau=aus')->assertSeeText('seven');
        $this->actingAs($thomas)->get('/_tv')->assertSeeText('seven');
        $this->actingAs($thomas)->get('/_tv?vorschau=an')->assertSeeText('default');
        $this->actingAs($thomas)->get('/_tv')->assertSeeText('default');
    }

    public function test_einstellung_wird_streng_gelesen(): void
    {
        $this->assertSame(['GSG', [1]], ThemeVorschau::einstellung('GSG:1'));
        $this->assertSame(['GSG', [1, 5]], ThemeVorschau::einstellung(' GSG : 1, 5 '));
        $this->assertSame([null, []], ThemeVorschau::einstellung(null));
        $this->assertSame([null, []], ThemeVorschau::einstellung('GSG'));
        $this->assertSame([null, []], ThemeVorschau::einstellung('GSG:'));
        $this->assertSame([null, []], ThemeVorschau::einstellung('GSG:0'));
        $this->assertSame([null, []], ThemeVorschau::einstellung('../x:1'));
    }
}
