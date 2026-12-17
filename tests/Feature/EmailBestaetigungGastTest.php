<?php

declare(strict_types=1);

namespace Modules\CoreFixes\Tests\Feature;

use App\Models\User;
use Illuminate\Support\Facades\URL;
use Modules\CoreFixes\Providers\CoreFixesServiceProvider;
use Tests\TestCase;

/**
 * Fix 26: /email/verify und /email/resend ohne Anmeldung, geprüft über den Router.
 * Lauf: im Ordner ~/Claude/phpvms-7
 * `vendor/bin/phpunit <pfad>/CoreFixes/tests/Feature/EmailBestaetigungGastTest.php`
 */
final class EmailBestaetigungGastTest extends TestCase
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
        $this->withoutMiddleware(\Illuminate\Foundation\Http\Middleware\VerifyCsrfToken::class);
        $this->app->register(CoreFixesServiceProvider::class);
        User::factory()->create(); // ohne Konto zeigt phpVMS nur „nicht installiert“
    }

    public function test_gast_kommt_zur_anmeldung(): void
    {
        $this->assertStringEndsWith('/login', (string) $this->get('/email/verify')->assertStatus(302)->headers->get('Location'));
        $this->assertStringEndsWith('/login', (string) $this->post('/email/resend')->assertStatus(302)->headers->get('Location'));
    }

    public function test_angemeldet_und_bestaetigt_geht_es_zum_cockpit(): void
    {
        $this->actingAs(User::factory()->create(['email_verified_at' => now()]));
        $this->get('/email/verify')->assertRedirect('/dashboard');
    }

    public function test_link_aus_der_mail_geht_weiter_ohne_anmeldung(): void
    {
        $user = User::factory()->create(['email_verified_at' => null]);
        $link = URL::temporarySignedRoute('verification.verify', now()->addHour(), ['id' => $user->id, 'hash' => sha1($user->email)]);
        $this->get($link)->assertRedirect('/dashboard');
        $this->assertNotNull($user->fresh()->email_verified_at);
    }
}
