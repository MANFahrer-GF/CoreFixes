<?php

declare(strict_types=1);

namespace Modules\CoreFixes\Tests\Feature;

use App\Models\Enums\PageType;
use App\Models\Page;
use App\Models\Role;
use App\Models\User;
use Modules\CoreFixes\Providers\CoreFixesServiceProvider;
use Tests\TestCase;

/**
 * Fix 24: die Adresse einer Seite bleibt beim Speichern stehen, geprüft über das Admin-Formular.
 * Lauf: im Ordner ~/Claude/phpvms-7
 * `vendor/bin/phpunit <pfad>/CoreFixes/tests/Feature/PageAdresseTest.php`
 */
final class PageAdresseTest extends TestCase
{
    private Page $seite;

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

        $admin = User::factory()->create();
        $admin->addRole(Role::where('name', 'admin')->firstOrFail());
        $this->actingAs($admin);

        $this->seite = Page::create(['name' => 'Datenschutz / Impressum', 'type' => PageType::PAGE, 'public' => true, 'enabled' => true, 'body' => 'alt']);
        Page::where('id', $this->seite->id)->toBase()->update(['slug' => 'impressum']);
    }

    /** Das Modul so starten wie im Betrieb, damit auch eine fehlende Einbindung auffällt. */
    private function modulStarten(): void
    {
        $this->app->register(CoreFixesServiceProvider::class);
    }

    private function speichern(array $werte): void
    {
        $this->patch(route('admin.pages.update', [$this->seite->id]), $werte + [
            'id' => $this->seite->id, 'name' => 'Datenschutz / Impressum', 'type' => PageType::PAGE, 'public' => 1, 'enabled' => 1, 'body' => 'neu',
        ])->assertRedirect();
    }

    /** Gegenprobe: ohne den Fix verliert die Seite ihre Adresse. */
    public function test_ohne_fix_wird_die_adresse_neu_gebildet(): void
    {
        $this->speichern([]);
        $this->assertSame('datenschutz-impressum', $this->seite->fresh()->slug);
    }

    public function test_adresse_bleibt_beim_speichern(): void
    {
        $this->modulStarten();
        $this->speichern([]);
        $this->assertSame(['impressum', 'neu'], [$this->seite->fresh()->slug, $this->seite->fresh()->body]);
    }

    public function test_adresse_bleibt_beim_umbenennen(): void
    {
        $this->modulStarten();
        $this->speichern(['name' => 'Rechtliches']);
        $this->assertSame(['impressum', 'Rechtliches'], [$this->seite->fresh()->slug, $this->seite->fresh()->name]);
    }

    public function test_neue_seite_bekommt_adresse_aus_dem_namen(): void
    {
        $this->modulStarten();
        $this->post(route('admin.pages.store'), ['name' => 'Unsere Flotte', 'type' => PageType::PAGE, 'public' => 1, 'enabled' => 1, 'body' => 'x'])->assertRedirect();
        $this->assertSame('unsere-flotte', Page::where('name', 'Unsere Flotte')->firstOrFail()->slug);
    }

    public function test_seite_ohne_adresse_bekommt_beim_speichern_eine(): void
    {
        $this->modulStarten();
        Page::where('id', $this->seite->id)->toBase()->update(['slug' => '']);
        $this->speichern([]);
        $this->assertSame('datenschutz-impressum', $this->seite->fresh()->slug);
    }
}
