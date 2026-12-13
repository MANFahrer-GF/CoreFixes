<?php

declare(strict_types=1);

namespace Modules\CoreFixes\Tests\Feature;

use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Modules\CoreFixes\Http\Middleware\CreditsNurAngemeldet;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Tests\TestCase;

/**
 * FIX 17: /credits nur für Angemeldete (GSG 13.12.2026).
 * Die Kern-Route /credits antwortet im Prüfstand leer (Controller-Warnung), deshalb wird die
 * Zwischenschicht hier direkt geprüft; der Weg durch den Router ist in der Sandbox belegt
 * (Gast /credits 404, Gast /livemap 200, Konto 1 /credits 200).
 * Lauf: im Ordner ~/Claude/phpvms-7
 * `vendor/bin/phpunit <pfad>/CoreFixes/tests/Feature/CreditsNurAngemeldetTest.php`
 */
final class CreditsNurAngemeldetTest extends TestCase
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
    }

    private function durch(string $pfad): string
    {
        return (string) (new CreditsNurAngemeldet())->handle(Request::create($pfad), fn () => response('weiter'))->getContent();
    }

    public function test_gast_bekommt_404(): void
    {
        $this->expectException(NotFoundHttpException::class);
        $this->durch('/credits');
    }

    public function test_gast_bekommt_404_auch_mit_schraegstrich(): void
    {
        $this->expectException(NotFoundHttpException::class);
        $this->durch('/credits/');
    }

    public function test_gast_bekommt_404_auch_gross_geschrieben(): void
    {
        $this->expectException(NotFoundHttpException::class);
        $this->durch('/CREDITS');
    }

    public function test_angemeldet_kommt_durch(): void
    {
        Auth::setUser(User::factory()->create());
        $this->assertSame('weiter', $this->durch('/credits'));
    }

    public function test_andere_seiten_fuer_gaeste_unberuehrt(): void
    {
        $this->assertSame('weiter', $this->durch('/livemap'));
        $this->assertSame('weiter', $this->durch('/credits/foo'));
    }
}
