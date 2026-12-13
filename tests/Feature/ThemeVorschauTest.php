<?php

declare(strict_types=1);

namespace Modules\CoreFixes\Tests\Feature;

use App\Models\User;
use Igaster\LaravelTheme\Facades\Theme;
use Illuminate\Support\Facades\Route;
use Modules\CoreFixes\Http\Middleware\ThemeVorschau;
use Modules\CoreFixes\Http\Middleware\ThemeVorschauGeraet;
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
        // Fix 19 wie im Provider: Gerät-Zwischenschicht global, Rücksetz-Schutz für Fehlerseiten
        $this->app->make(\Illuminate\Contracts\Http\Kernel::class)->prependMiddleware(ThemeVorschauGeraet::class);
        \Illuminate\Support\Facades\Event::listen(\Illuminate\Foundation\Http\Events\RequestHandled::class, [ThemeVorschauGeraet::class, 'abschliessen']);
        \Illuminate\Support\Facades\Event::listen('igaster.laravel-theme.change', [ThemeVorschau::class, 'beiThemeWechsel']);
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

    // ---------- Fix 19: Fehlerseiten und Gerät ----------

    /**
     * Ruft die Fehlerdarstellung des Kerns so auf, wie es die Pipeline bei einem 404/500 tut
     * (der Prüfstand reicht Ausnahmen aus Routen sonst durch). Der Kern setzt dabei das
     * allgemeine Theme ("seven"); geprüft wird, welches Theme danach gilt.
     */
    private function fehlerDarstellen(\Illuminate\Http\Request $anfrage): string
    {
        $this->app->instance('request', $anfrage);
        $this->app->make(\Illuminate\Contracts\Debug\ExceptionHandler::class)
            ->render($anfrage, new \Symfony\Component\HttpKernel\Exception\NotFoundHttpException());

        return Theme::get();
    }

    public function test_fehlerseite_mitten_in_der_vorschau_bleibt_im_vorschau_theme(): void
    {
        $this->setzeEinstellung('default:1');
        // Merker wie nach ThemeVorschau/ThemeVorschauGeraet in dieser Anfrage
        $anfrage = \Illuminate\Http\Request::create('/pireps/gibtsnicht');
        $anfrage->attributes->set(ThemeVorschau::ATTRIBUT, 'default');
        Theme::set('default');

        $this->assertSame('default', $this->fehlerDarstellen($anfrage));
    }

    public function test_fehlerseite_ohne_vorschau_bleibt_im_normalen_theme(): void
    {
        $this->setzeEinstellung('default:1');
        $anfrage = \Illuminate\Http\Request::create('/pireps/gibtsnicht');

        $this->assertSame('seven', $this->fehlerDarstellen($anfrage));
    }

    public function test_konto_bekommt_geraete_cookie_und_sieht_vorschau_auch_als_gast(): void
    {
        $thomas = User::factory()->create();
        $this->setzeEinstellung('default:'.$thomas->id);

        $antwort = $this->actingAs($thomas)->get('/_tv')->assertSeeText('default');
        $antwort->assertCookie(ThemeVorschauGeraet::COOKIE, null, false);
        $keks = collect($antwort->headers->getCookies())->first(fn ($k) => $k->getName() === ThemeVorschauGeraet::COOKIE);
        $this->assertTrue(ThemeVorschauGeraet::gueltig($keks->getValue(), 'default'));
        $this->assertTrue($keks->isHttpOnly());

        // Abgemeldet (Login-/Logout-Seiten): mit Cookie Vorschau, ohne Cookie nicht.
        \Illuminate\Support\Facades\Auth::logout();
        $this->withUnencryptedCookie(ThemeVorschauGeraet::COOKIE, $keks->getValue())->get('/_tv')->assertSeeText('default');
    }

    public function test_gast_ohne_cookie_andere_konten_und_fremde_bekommen_kein_cookie(): void
    {
        $thomas = User::factory()->create();
        $anderer = User::factory()->create();
        $this->setzeEinstellung('default:'.$thomas->id);

        $this->get('/_tv')->assertSeeText('seven')->assertCookieMissing(ThemeVorschauGeraet::COOKIE);
        $this->actingAs($anderer)->get('/_tv')->assertSeeText('seven')->assertCookieMissing(ThemeVorschauGeraet::COOKIE);
    }

    public function test_gefaelschtes_abgelaufenes_oder_fremdes_cookie_wirkt_nicht(): void
    {
        $thomas = User::factory()->create();
        $this->setzeEinstellung('default:'.$thomas->id);

        foreach ([
            'default|9999999999|gefaelscht',
            ThemeVorschauGeraet::wert('default', time() - 10),   // abgelaufen
            ThemeVorschauGeraet::wert('seven', time() + 3600),    // anderes Theme
            'kaputt',
        ] as $wert) {
            $this->withUnencryptedCookie(ThemeVorschauGeraet::COOKIE, $wert)->get('/_tv')->assertSeeText('seven');
        }
    }

    public function test_unbekannte_adresse_mit_geraete_cookie_bleibt_im_vorschau_theme(): void
    {
        $thomas = User::factory()->create();
        $this->setzeEinstellung('default:'.$thomas->id);

        // Keine Route → keine Sitzung, kein Konto; nur die globale Gerät-Schicht weiß es.
        foreach ([[ThemeVorschauGeraet::wert('default', time() + 3600), 'default'], ['x|1|y', 'seven']] as [$wert, $erwartet]) {
            $anfrage = \Illuminate\Http\Request::create('/gibt-es-nicht-xyz', 'GET', [], [ThemeVorschauGeraet::COOKIE => $wert]);
            $theme = null;
            (new ThemeVorschauGeraet())->handle($anfrage, function ($r) use (&$theme) {
                $theme = $this->fehlerDarstellen($r);

                return new \Illuminate\Http\Response('', 404);
            });
            $this->assertSame($erwartet, $theme, $wert);
        }
    }

    public function test_vorschau_aus_loescht_das_geraete_cookie(): void
    {
        $thomas = User::factory()->create();
        $this->setzeEinstellung('default:'.$thomas->id);
        $wert = ThemeVorschauGeraet::wert('default', time() + 3600);

        $this->withUnencryptedCookie(ThemeVorschauGeraet::COOKIE, $wert)->get('/_tv?vorschau=aus')
            ->assertSeeText('seven')->assertCookieExpired(ThemeVorschauGeraet::COOKIE);
    }

    public function test_ohne_einstellung_wirkt_auch_das_cookie_nicht(): void
    {
        User::factory()->create(); // sonst zeigt phpVMS die Installationsseite
        $wert = ThemeVorschauGeraet::wert('default', time() + 3600);
        $this->withUnencryptedCookie(ThemeVorschauGeraet::COOKIE, $wert)->get('/_tv')
            ->assertSeeText('seven')->assertCookieMissing(ThemeVorschauGeraet::COOKIE);
    }

    public function test_anderes_konto_auf_vorschau_geraet_sieht_normales_theme_und_cookie_geht(): void
    {
        $thomas = User::factory()->create();
        $anderer = User::factory()->create();
        $this->setzeEinstellung('default:'.$thomas->id);
        $wert = ThemeVorschauGeraet::wert('default', time() + 3600);

        $this->actingAs($anderer)->withUnencryptedCookie(ThemeVorschauGeraet::COOKIE, $wert)->get('/_tv')
            ->assertSeeText('seven')->assertCookieExpired(ThemeVorschauGeraet::COOKIE);
        $this->assertSame('seven', Theme::get());
    }

    public function test_vorschau_aus_auf_fehlerseite_loescht_cookie_trotzdem(): void
    {
        $thomas = User::factory()->create();
        $this->setzeEinstellung('default:'.$thomas->id);
        $wert = ThemeVorschauGeraet::wert('default', time() + 3600);

        // call() statt get(): der phpVMS-Testhelfer get() liest Fehlerantworten als JSON und wirft dabei;
        // call() nimmt Cookies nur aus dem eigenen Parameter mit.
        // Echter Kernel: unbekannte Adresse wirft, der Kern stellt den 404 außerhalb der Kette dar.
        $antwort = $this->call('GET', '/gibt-es-nicht-xyz?vorschau=aus', [], [ThemeVorschauGeraet::COOKIE => $wert]);
        $antwort->assertNotFound()->assertCookieExpired(ThemeVorschauGeraet::COOKIE);
        $this->assertSame('seven', Theme::get());
    }

    public function test_echter_404_mit_geraete_cookie_im_vorschau_theme(): void
    {
        $thomas = User::factory()->create();
        $this->setzeEinstellung('default:'.$thomas->id);
        $wert = ThemeVorschauGeraet::wert('default', time() + 3600);

        $this->call('GET', '/gibt-es-nicht-xyz', [], [ThemeVorschauGeraet::COOKIE => $wert])->assertNotFound();
        $this->assertSame('default', Theme::get());
        $this->call('GET', '/gibt-es-nicht-xyz', [], [ThemeVorschauGeraet::COOKIE => 'x|1|y'])->assertNotFound();
        $this->assertSame('seven', Theme::get());
    }

    public function test_sitzung_aus_mit_gueltigem_cookie_zeigt_normales_theme(): void
    {
        $thomas = User::factory()->create();
        $this->setzeEinstellung('default:'.$thomas->id);
        $wert = ThemeVorschauGeraet::wert('default', time() + 3600);

        $this->actingAs($thomas)->get('/_tv?vorschau=aus')->assertSeeText('seven');
        $this->actingAs($thomas)->withUnencryptedCookie(ThemeVorschauGeraet::COOKIE, $wert)->get('/_tv')
            ->assertSeeText('seven')->assertCookieExpired(ThemeVorschauGeraet::COOKIE);
    }

    public function test_wartungsmodus_zeigt_vorschau_theme_mit_geraete_cookie(): void
    {
        $thomas = User::factory()->create();
        $this->setzeEinstellung('default:'.$thomas->id);
        $wert = ThemeVorschauGeraet::wert('default', time() + 3600);

        $this->app->maintenanceMode()->activate([]);
        try {
            $this->call('GET', '/_tv', [], [ThemeVorschauGeraet::COOKIE => $wert])->assertStatus(503);
            $this->assertSame('default', Theme::get());
        } finally {
            $this->app->maintenanceMode()->deactivate();
        }
    }

    public function test_umleitung_traegt_das_cookie(): void
    {
        $thomas = User::factory()->create();
        $this->setzeEinstellung('default:'.$thomas->id);
        Route::middleware('web')->get('/_tvweiter', fn () => redirect('/_tv'));

        $this->actingAs($thomas)->get('/_tvweiter')->assertRedirect()->assertCookie(ThemeVorschauGeraet::COOKIE, null, false);
    }
}
