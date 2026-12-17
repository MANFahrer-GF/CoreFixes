<?php

declare(strict_types=1);

namespace Modules\CoreFixes\Tests\Feature;

use App\Events\PirepStatusChange;
use App\Models\Enums\PirepStatus;
use App\Models\Pirep;
use App\Notifications\Channels\Discord\DiscordWebhook;
use App\Notifications\NotificationEventsHandler;
use Illuminate\Notifications\ChannelManager;
use Illuminate\Support\Facades\Notification;
use Modules\CoreFixes\Providers\CoreFixesServiceProvider;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * FIX 27: Boarding und Pushback gehen nicht nach Discord, der Rest schon.
 * Geht den ganzen Weg: Status-Ereignis -> Kern-Handler -> Versand an den Kanal.
 * Lauf: im Ordner ~/Claude/phpvms-7
 * `vendor/bin/phpunit <pfad>/CoreFixes/tests/Feature/DiscordOhneVorbereitungTest.php`
 */
final class DiscordOhneVorbereitungTest extends TestCase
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

        // TestCase setzt Notification::fake(); hier zaehlt der echte Versandweg.
        Notification::swap(new ChannelManager($this->app));
    }

    private function gesendet(string $status, bool $mitFix = true): int
    {
        $kanal = new class() {
            public int $anzahl = 0;

            public function send($notifiable, $notification): void
            {
                $this->anzahl++;
            }
        };
        $this->app->instance(DiscordWebhook::class, $kanal);
        config(['queue.default' => 'sync']);
        if ($mitFix) {
            (new CoreFixesServiceProvider($this->app))->boot(); // echte Registrierung
        }

        $pirep = Pirep::factory()->create(['status' => $status]);
        app(NotificationEventsHandler::class)->onPirepStatusChange(new PirepStatusChange($pirep));

        return $kanal->anzahl;
    }

    public static function still(): array
    {
        return [[PirepStatus::BOARDING], [PirepStatus::PUSHBACK_TOW]];
    }

    public static function laut(): array
    {
        return [[PirepStatus::TAKEOFF], [PirepStatus::LANDED], [PirepStatus::DIVERTED], [PirepStatus::CANCELLED]];
    }

    #[DataProvider('still')]
    public function test_vorbereitung_wird_nicht_gesendet(string $status): void
    {
        $this->assertSame(0, $this->gesendet($status));
    }

    #[DataProvider('still')]
    public function test_gegenprobe_ohne_fix_sendet_der_kern(string $status): void
    {
        $this->assertSame(1, $this->gesendet($status, false));
    }

    #[DataProvider('laut')]
    public function test_alles_andere_geht_weiter_raus(string $status): void
    {
        $this->assertSame(1, $this->gesendet($status));
    }
}
