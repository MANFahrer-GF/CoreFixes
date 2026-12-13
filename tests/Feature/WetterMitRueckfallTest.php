<?php

declare(strict_types=1);

namespace Modules\CoreFixes\Tests\Feature;

use App\Support\HttpClient;
use GuzzleHttp\Client as GuzzleClient;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Psr7\Response;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Modules\CoreFixes\Services\WetterMitRueckfall;
use Tests\TestCase;

/**
 * FIX 18: METAR/TAF-Ausfaelle auf GSG-Live (11.-13.12.2026: 20x cURL 28 nach 4 s mit 0 Bytes,
 * 1x HTTP 502). Die Haenger werden hier mit einem echten lokalen Server nachgestellt, der die
 * Verbindung annimmt und nicht antwortet — dieselbe Fehlerart wie live.
 * Lauf: im Ordner ~/Claude/phpvms-7
 * `vendor/bin/phpunit <pfad>/CoreFixes/tests/Feature/WetterMitRueckfallTest.php`
 */
final class WetterMitRueckfallTest extends TestCase
{
    private const TAF = "TAF EDDF 131100Z 1312/1418 24010KT 9999 BKN030 \nTEMPO 1312/1318 4000 RA";

    /** @var resource|null */
    private $server = null;

    private string $ordner = '';

    protected function setUp(): void
    {
        parent::setUp();
        if (! class_exists(WetterMitRueckfall::class)) {
            require_once __DIR__.'/../../Services/WetterMitRueckfall.php';
        }
        Cache::store('file')->flush();
    }

    protected function tearDown(): void
    {
        if ($this->server !== null) {
            // php -S mit Workern: Kinder zuerst, sonst halten sie die Ausgabe offen.
            exec('pkill -9 -P '.proc_get_status($this->server)['pid']);
            proc_terminate($this->server, 9);
            proc_close($this->server);
        }
        parent::tearDown();
    }

    /**
     * Lokaler Server: die ersten $haenger Anfragen haengen 5 s ohne ein Byte, danach antwortet er
     * wie aviationweather.gov (text/plain).
     */
    private function server(int $haenger): string
    {
        $this->ordner = sys_get_temp_dir().'/cf-wetter-'.bin2hex(random_bytes(4));
        mkdir($this->ordner);
        file_put_contents($this->ordner.'/zaehler', '0');
        file_put_contents($this->ordner.'/router.php', '<?php
$z = (int) file_get_contents(__DIR__."/zaehler") + 1;
file_put_contents(__DIR__."/zaehler", (string) $z);
if ($z <= '.$haenger.') { sleep(5); }
header("Content-Type: text/plain");
echo '.var_export(self::TAF, true).';
');
        $port = random_int(20000, 40000);
        $this->server = proc_open([PHP_BINARY, '-S', '127.0.0.1:'.$port, $this->ordner.'/router.php'], [0 => ['file', '/dev/null', 'r'], 1 => ['file', '/dev/null', 'w'], 2 => ['file', '/dev/null', 'w']], $rohre, null, ['PHP_CLI_SERVER_WORKERS' => '4']);
        for ($i = 0; $i < 50 && @fsockopen('127.0.0.1', $port) === false; $i++) {
            usleep(100_000);
        }

        return 'http://127.0.0.1:'.$port.'/taf?ids=';
    }

    private function anfragen(): int
    {
        return (int) file_get_contents($this->ordner.'/zaehler');
    }

    private function dienst(string $url): WetterMitRueckfall
    {
        return $this->mitUrl(new HttpClient(new GuzzleClient()), $url);
    }

    /** Unterklasse je Ziel-URL: der Dienst liest die URLs ueber static::. */
    private function mitUrl(HttpClient $http, string $url): WetterMitRueckfall
    {
        $name = 'WetterTest'.md5($url);
        if (! class_exists($name)) {
            eval('final class '.$name.' extends '.WetterMitRueckfall::class.' { public const TAF_URL = '.var_export($url, true).'; public const METAR_URL = '.var_export($url, true).'; }');
        }

        return new $name($http);
    }

    private function zeit(callable $f): array
    {
        $t = microtime(true);
        $wert = $f();

        return [$wert, microtime(true) - $t];
    }

    public function test_haengender_erster_versuch_zweiter_liefert(): void
    {
        $dienst = $this->dienst($this->server(1));
        [$taf, $dauer] = $this->zeit(fn () => $dienst->taf('EDDF'));

        $this->assertSame(str_replace(" \n", '', self::TAF), $taf, 'TAF bereinigt wie im Kern');
        $this->assertSame(2, $this->anfragen());
        $this->assertLessThan(3.0, $dauer, 'erster Versuch nach 2 s abgebrochen');
    }

    public function test_beide_haengen_letzter_guter_wert(): void
    {
        $url = $this->server(0);
        $this->assertNotSame('', $this->dienst($url)->taf('EDDF'));
        // jetzt haengt der Dienst dauerhaft
        file_put_contents($this->ordner.'/zaehler', '-10');
        // Der Kern-Vertrag cacht im Pruefstand selbst (live ist airports.weather. ausgenommen).
        Cache::forget('airports.weather.taf.EDDF');

        Log::spy();
        [$taf, $dauer] = $this->zeit(fn () => $this->dienst($url)->taf('EDDF'));

        $this->assertSame(str_replace(" \n", '', self::TAF), $taf);
        $this->assertLessThan(4.6, $dauer, 'hoechstens 2 x 2 s wie heute 4 s');
        $this->assertGreaterThan(3.9, $dauer, 'beide Versuche gemacht');
        Log::shouldHaveReceived('warning')->once()->withArgs(fn ($m) => str_contains($m, 'TAF EDDF: Wetterdienst nicht erreichbar'));
        Log::shouldNotHaveReceived('error');
    }

    public function test_beide_haengen_ohne_letzten_wert_leer_wie_heute(): void
    {
        $dienst = $this->dienst($this->server(2));
        Log::spy();

        $this->assertSame('', $dienst->taf('EDDF'));
        Log::shouldHaveReceived('error')->once()->withArgs(fn ($m) => str_starts_with($m, 'Error reading TAF: cURL error 28'));
    }

    public function test_zu_alter_wert_kein_rueckfall(): void
    {
        $mock = new MockHandler([new Response(502), new Response(502), new Response(502), new Response(502)]);
        $dienst = $this->mitUrl(new HttpClient(new GuzzleClient(['handler' => HandlerStack::create($mock)])), 'http://x/taf?ids=');
        Cache::store('file')->put(WetterMitRueckfall::SCHLUESSEL.'taf.EDDF', ['wert' => 'ALT', 'zeit' => time() - 6 * 3600 - 1], 60);
        Cache::store('file')->put(WetterMitRueckfall::SCHLUESSEL.'taf.EDDM', ['wert' => 'JUNG', 'zeit' => time() - 6 * 3600 + 60], 60);

        $this->assertSame('', $dienst->taf('EDDF'));
        $this->assertSame('JUNG', $dienst->taf('EDDM'));
    }

    public function test_metar_hoechstalter_drei_stunden(): void
    {
        $mock = new MockHandler([
            new Response(502), new Response(502), new Response(502), new Response(502),
        ]);
        $dienst = $this->mitUrl(new HttpClient(new GuzzleClient(['handler' => HandlerStack::create($mock)])), 'http://x/metar?ids=');
        Cache::store('file')->put(WetterMitRueckfall::SCHLUESSEL.'metar.EDDF', ['wert' => 'M-ALT', 'zeit' => time() - 3 * 3600 - 1], 60);
        Cache::store('file')->put(WetterMitRueckfall::SCHLUESSEL.'metar.EDDM', ['wert' => 'M-JUNG', 'zeit' => time() - 3 * 3600 + 60], 60);

        $this->assertSame('', $dienst->metar('EDDF'));
        $this->assertSame('M-JUNG', $dienst->metar('EDDM'));
    }

    public function test_502_wird_wiederholt(): void
    {
        $mock = new MockHandler([new Response(502), new Response(200, ['Content-Type' => 'text/plain'], " EDDF 131150Z 24010KT CAVOK 05/01 Q1015 \n")]);
        $dienst = $this->mitUrl(new HttpClient(new GuzzleClient(['handler' => HandlerStack::create($mock)])), 'http://x/metar?ids=');

        $this->assertSame('EDDF 131150Z 24010KT CAVOK 05/01 Q1015', $dienst->metar('EDDF'));
        $this->assertSame(0, $mock->count(), 'beide Antworten verbraucht');
    }

    public function test_4xx_wird_nicht_wiederholt(): void
    {
        $mock = new MockHandler([new Response(400), new Response(200, [], 'DARF NICHT KOMMEN')]);
        $dienst = $this->mitUrl(new HttpClient(new GuzzleClient(['handler' => HandlerStack::create($mock)])), 'http://x/metar?ids=');

        $this->assertSame('', $dienst->metar('EDDF'));
        $this->assertSame(1, $mock->count(), 'zweite Antwort nicht abgerufen');
    }

    public function test_leere_antwort_kein_rueckfall(): void
    {
        Cache::store('file')->put(WetterMitRueckfall::SCHLUESSEL.'taf.XXXX', ['wert' => 'ALT', 'zeit' => time()], 60);
        $mock = new MockHandler([new Response(200, ['Content-Type' => 'text/plain'], '')]);
        $dienst = $this->mitUrl(new HttpClient(new GuzzleClient(['handler' => HandlerStack::create($mock)])), 'http://x/taf?ids=');

        // Station ohne TAF: Antwort kam, also kein Ausfall — leer wie im Kern.
        $this->assertSame('', $dienst->taf('XXXX'));
    }
}
