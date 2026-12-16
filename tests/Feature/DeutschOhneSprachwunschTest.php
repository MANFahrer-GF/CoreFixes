<?php

declare(strict_types=1);

namespace Modules\CoreFixes\Tests\Feature;

use App\Http\Middleware\SetActiveLanguage;
use Illuminate\Http\Request;
use Modules\CoreFixes\Http\Middleware\DeutschOhneSprachwunsch;
use Tests\TestCase;

/**
 * FIX 22: ohne Sprachwunsch Deutsch (GSG 16.12.2026). Durchläuft erst die Kern-Zwischenschicht,
 * dann unsere, in der Reihenfolge der Gruppe `web`.
 * Lauf: im Ordner ~/Claude/phpvms-7
 * `vendor/bin/phpunit <pfad>/CoreFixes/tests/Feature/DeutschOhneSprachwunschTest.php`
 */
final class DeutschOhneSprachwunschTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        require_once __DIR__.'/../../Http/Middleware/DeutschOhneSprachwunsch.php';
        $this->updateSetting('general.auto_language_detection', 'true');
    }

    private function sprache(?string $wunsch, array $cookies = [], bool $mitFix = true): string
    {
        $anfrage = Request::create('/', 'GET', [], $cookies);
        $wunsch === null ? $anfrage->headers->remove('Accept-Language') : $anfrage->headers->set('Accept-Language', $wunsch);
        $ende = fn () => response(app()->getLocale());

        return (string) (new SetActiveLanguage())->handle(
            $anfrage,
            fn ($r) => $mitFix ? (new DeutschOhneSprachwunsch())->handle($r, $ende) : $ende()
        )->getContent();
    }

    public function test_googlebot_ohne_sprachwunsch_bekommt_deutsch(): void
    {
        $this->assertSame('en', $this->sprache(null, [], false), 'Gegenprobe: der Kern allein liefert Englisch');
        $this->assertSame('de', $this->sprache(null));
        $this->assertSame('de', $this->sprache(''));
        $this->assertSame('de', $this->sprache('*'));
    }

    public function test_browser_behalten_ihre_sprache(): void
    {
        $this->assertSame('de', $this->sprache('de-DE,de;q=0.9,en;q=0.8'));
        $this->assertSame('en', $this->sprache('en-US,en;q=0.9'));
        $this->assertSame('fr', $this->sprache('fr-FR,fr;q=0.9'));
        $this->assertSame('en', $this->sprache('nl-NL'));
    }

    public function test_gewaehlte_sprache_geht_vor(): void
    {
        $this->assertSame('en', $this->sprache(null, ['lang' => 'en']));
    }
}
