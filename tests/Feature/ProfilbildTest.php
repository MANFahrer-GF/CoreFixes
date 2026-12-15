<?php

declare(strict_types=1);

namespace Modules\CoreFixes\Tests\Feature;

use App\Http\Controllers\Frontend\ProfileController;
use App\Models\Role;
use App\Models\User;
use Illuminate\Http\UploadedFile;
use Modules\CHHubManager\Http\Controllers\Admin\UserController;
use Modules\CoreFixes\Http\Controllers\HubUserControllerFix;
use Modules\CoreFixes\Http\Controllers\ProfileControllerFix;
use Modules\CoreFixes\Services\ProfilBild;
use Tests\TestCase;

/**
 * Fix 20 und 21: Profilbild im eigenen Profil und im Hub-Adminbereich, durch den Router.
 * Braucht Intervention Image 3 wie live (`composer.json` von phpVMS: ^3); mit Version 2 übersprungen.
 * Lauf: im Ordner ~/Claude/phpvms-7
 * `vendor/bin/phpunit <pfad>/CoreFixes/tests/Feature/ProfilbildTest.php`
 */
final class ProfilbildTest extends TestCase
{
    private User $pilot;

    private string $datei;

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
        if (!ProfilBild::brauchtFix()) {
            $this->markTestSkipped('Intervention Image 3 fehlt');
        }
        $this->app->bind(ProfileController::class, ProfileControllerFix::class);
        $this->app->bind(UserController::class, HubUserControllerFix::class);
        $this->withoutMiddleware(\Illuminate\Foundation\Http\Middleware\VerifyCsrfToken::class);
        $this->app->usePublicPath(sys_get_temp_dir().'/corefixes-bild-'.getmypid());
        $this->pilot = User::factory()->create(['name' => 'Vorher Name']);
        $this->datei = public_path('uploads/avatars/'.$this->pilot->ident);
    }

    protected function tearDown(): void
    {
        if (str_contains(public_path(), 'corefixes-bild-')) {
            \Illuminate\Support\Facades\File::deleteDirectory(public_path());
        }
        parent::tearDown();
    }

    private function hub(?UploadedFile $bild)
    {
        if (!class_exists(\Modules\CHHubManager\Providers\RouteServiceProvider::class)) {
            $this->markTestSkipped('CHHubManager fehlt');
        }
        if (!\Illuminate\Support\Facades\Route::has('admin.chhubmanager.users.update')) {
            app('router')->aliasMiddleware('HMAuthorized', \Modules\CHHubManager\Http\Middleware\HMAuthorized::class);
            (new \Modules\CHHubManager\Providers\RouteServiceProvider($this->app))->map(app('router'));
            app('router')->getRoutes()->refreshNameLookups();
        }
        $admin = User::factory()->create();
        $admin->addRole(Role::firstOrCreate(['name' => 'admin'], ['display_name' => 'Admin']));
        session(['chhubmanager_selected_hub' => $this->pilot->home_airport_id]);

        return $this->actingAs($admin)->patch(route('admin.chhubmanager.users.update', [$this->pilot->id]), array_filter([
            'name' => 'Neuer Name', 'email' => $this->pilot->email, 'airline_id' => $this->pilot->airline_id, 'rank_id' => $this->pilot->rank_id,
            'country' => 'DE', 'timezone' => 'Europe/Berlin', 'state' => $this->pilot->state, 'home_airport_id' => $this->pilot->home_airport_id,
            'pilot_id' => $this->pilot->pilot_id, 'flights' => 0, 'flight_time' => 0, 'transfer_time' => 0, 'avatar' => $bild,
        ], static fn ($w) => $w !== null));
    }

    public function test_hub_admin_speichert_bild_und_angaben(): void
    {
        // Name mit fremder Endung: entscheidend ist der Inhalt.
        $this->hub(UploadedFile::fake()->image('bild.png', 400, 300))->assertRedirect(route('admin.chhubmanager.users.index'));
        $neu = $this->pilot->fresh();
        $this->assertSame('Neuer Name', $neu->name);
        $this->assertSame('avatars/'.$this->pilot->ident.'.png', $neu->getRawOriginal('avatar'));
        $this->assertSame([200, 200], array_slice(getimagesize($this->datei.'.png'), 0, 2));
    }

    public function test_hub_admin_ohne_bild_und_mit_falscher_datei(): void
    {
        $this->hub(null)->assertRedirect(route('admin.chhubmanager.users.index'));
        $this->assertEmpty($this->pilot->fresh()->getRawOriginal('avatar'));
        $this->hub(UploadedFile::fake()->create('bild.txt', 5, 'text/plain'))->assertSessionHasErrors('avatar');
        $this->assertEmpty($this->pilot->fresh()->getRawOriginal('avatar'));
    }

    public function test_hub_admin_kaputtes_bild_meldet_fehler_und_behaelt_das_alte(): void
    {
        $this->pilot->update(['avatar' => 'avatars/alt.png']);
        $kaputt = UploadedFile::fake()->createWithContent('bild.png', "\x89PNG\r\n\x1a\n\x00\x00\x00\rIHDRkaputt");
        $this->hub($kaputt)->assertRedirect(route('admin.chhubmanager.users.edit', [$this->pilot->id]))->assertSessionHasErrors('avatar');
        $this->assertSame('avatars/alt.png', $this->pilot->fresh()->getRawOriginal('avatar'));
        $this->assertSame('Neuer Name', $this->pilot->fresh()->name);
    }

    public function test_eigenes_profil_speichert_bild(): void
    {
        $this->actingAs($this->pilot)->patch(route('frontend.profile.update', [$this->pilot->id]), [
            'name' => 'Selbst Geaendert', 'email' => $this->pilot->email, 'airline_id' => $this->pilot->airline_id, 'country' => 'DE',
            'timezone' => 'Europe/Berlin', 'home_airport_id' => $this->pilot->home_airport_id, 'avatar' => UploadedFile::fake()->image('b.jpg', 500, 200),
        ])->assertRedirect(route('frontend.profile.index'));
        $this->assertSame('avatars/'.$this->pilot->ident.'.jpg', $this->pilot->fresh()->getRawOriginal('avatar'));
        $this->assertFileExists($this->datei.'.jpg');
    }
}
