<?php

declare(strict_types=1);

namespace Modules\CoreFixes\Tests\Feature;

use Illuminate\Filesystem\Filesystem;
use Illuminate\Foundation\Console\RouteCacheCommand;
use Illuminate\Routing\Route;
use Illuminate\Routing\RouteCollection;
use Modules\CoreFixes\Console\Commands\RouteCacheOhneLuecke;
use Modules\CoreFixes\Providers\CoreFixesServiceProvider;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Output\NullOutput;
use Tests\TestCase;

/**
 * Fix 25: `route:cache` lässt die alte Datei liegen, bis die neue fertig ist.
 * Der Cache liegt dabei in einem eigenen Ordner, der Prüfstand bleibt unberührt.
 * Lauf: im Ordner ~/Claude/phpvms-7
 * `vendor/bin/phpunit <pfad>/CoreFixes/tests/Feature/RouteCacheOhneLueckeTest.php`
 */
final class RouteCacheOhneLueckeTest extends TestCase
{
    private string $ordner;

    private string $ziel;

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

        $this->ordner = sys_get_temp_dir().'/routencache-'.bin2hex(random_bytes(4));
        mkdir($this->ordner);
        $this->ziel = $this->ordner.'/routes-v7.php';
        file_put_contents($this->ziel, '<?php /* alt */');
        chmod($this->ziel, 0640);
        $this->setzeUmgebung($this->ziel);
        $this->app->register(CoreFixesServiceProvider::class);
    }

    protected function tearDown(): void
    {
        $this->setzeUmgebung(null);
        array_map('unlink', glob($this->ordner.'/*') ?: []);
        rmdir($this->ordner);
        parent::tearDown();
    }

    private function setzeUmgebung(?string $pfad): void
    {
        putenv($pfad === null ? 'APP_ROUTES_CACHE' : 'APP_ROUTES_CACHE='.$pfad);
        if ($pfad === null) {
            unset($_ENV['APP_ROUTES_CACHE'], $_SERVER['APP_ROUTES_CACHE']);
        } else {
            $_ENV['APP_ROUTES_CACHE'] = $_SERVER['APP_ROUTES_CACHE'] = $pfad;
        }
    }

    /** Befehl mit eigenem Routenbau, damit der Zustand währenddessen prüfbar ist. */
    private function bauen(callable $bau): int
    {
        $befehl = new class(new Filesystem()) extends RouteCacheOhneLuecke
        {
            public \Closure $bau;

            protected function getFreshApplicationRoutes()
            {
                return ($this->bau)();
            }
        };
        $befehl->bau = $bau(...);
        $befehl->setLaravel($this->app);

        return $befehl->run(new ArrayInput([]), new NullOutput());
    }

    private function eineRoute(): RouteCollection
    {
        $routen = new RouteCollection();
        $routen->add((new Route(['GET'], 'fix25-probe', ['uses' => 'App\\Probe@zeigen']))->name('fix25.probe'));

        return $routen;
    }

    public function test_das_modul_ersetzt_den_befehl(): void
    {
        $this->assertInstanceOf(RouteCacheOhneLuecke::class, $this->app->make(RouteCacheCommand::class));
    }

    public function test_alte_datei_liegt_waehrend_des_baus_und_wird_nicht_geladen(): void
    {
        $alt = $cachePfad = null;
        $this->assertSame(0, $this->bauen(function () use (&$alt, &$cachePfad) {
            $alt = @file_get_contents($this->ziel);
            $cachePfad = $this->app->getCachedRoutesPath();

            return $this->eineRoute();
        }));

        $this->assertSame('<?php /* alt */', $alt, 'Während des Baus fehlt der alte Cache.');
        $this->assertNotSame($this->ziel, $cachePfad);
        $this->assertFileDoesNotExist($cachePfad);
        $this->assertStringContainsString('fix25-probe', file_get_contents($this->ziel));
        $this->assertSame(0640, fileperms($this->ziel) & 0777);
        $this->assertSame([$this->ziel], glob($this->ordner.'/*'), 'Zwischendatei blieb liegen.');
        $this->assertSame($this->ziel, $this->app->getCachedRoutesPath(), 'Umgebung nicht zurückgesetzt.');
    }

    public function test_scheitert_der_bau_gilt_der_alte_cache_weiter(): void
    {
        try {
            $this->bauen(fn () => throw new \RuntimeException('kaputt'));
            $this->fail('Fehler verschluckt');
        } catch (\RuntimeException $e) {
            $this->assertSame('kaputt', $e->getMessage());
        }

        $this->assertSame(1, $this->bauen(fn () => new RouteCollection()));
        $this->assertSame('<?php /* alt */', file_get_contents($this->ziel));
        $this->assertSame($this->ziel, $this->app->getCachedRoutesPath());
    }
}
