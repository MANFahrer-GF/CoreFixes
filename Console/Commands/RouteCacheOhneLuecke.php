<?php

declare(strict_types=1);

namespace Modules\CoreFixes\Console\Commands;

use Illuminate\Foundation\Console\RouteCacheCommand;
use RuntimeException;

/**
 * FIX 25 — `route:cache` ohne Lücke.
 *
 * Laravel löscht zuerst die alte Cache-Datei, startet dann eine frische Anwendung und schreibt
 * erst danach neu. Anfragen, die in dieser Zeit unterwegs sind, haben die Datei noch gesehen und
 * scheitern am `require` (16.12.2026: zwei AeroACARS-Positionsmeldungen und eine Buchungsabfrage
 * mit 503, eine Seite mit 500). Hier bleibt die alte Datei liegen, bis die neue fertig daneben
 * steht; `rename()` tauscht sie in einem Schritt. Scheitert der Bau, gilt die alte weiter.
 */
class RouteCacheOhneLuecke extends RouteCacheCommand
{
    public function handle()
    {
        $ziel = $this->laravel->getCachedRoutesPath();
        $neu = $ziel.'.'.getmypid().'.neu';

        // Die frische Anwendung darf die alte Datei nicht laden, sonst käme der alte Stand heraus.
        $routes = $this->ohneAltenCache($neu, fn () => $this->getFreshApplicationRoutes());

        if (count($routes) === 0) {
            $this->components->error("Your application doesn't have any routes.");

            return self::FAILURE;
        }

        foreach ($routes as $route) {
            $route->prepareForSerialization();
        }

        try {
            $inhalt = $this->buildRouteCacheFile($routes);
            if (file_put_contents($neu, $inhalt) !== strlen($inhalt)) {
                throw new RuntimeException('Routen-Cache unvollständig geschrieben: '.$neu);
            }
            $this->rechteUebernehmen($ziel, $neu);
            if (!rename($neu, $ziel)) {
                throw new RuntimeException('Routen-Cache nicht austauschbar: '.$ziel);
            }
        } finally {
            if (is_file($neu)) {
                @unlink($neu);
            }
        }

        $this->components->info('Routes cached successfully.');

        return self::SUCCESS;
    }

    /** Zeigt APP_ROUTES_CACHE während $bau auf eine Datei, die es noch nicht gibt. */
    private function ohneAltenCache(string $pfad, callable $bau): mixed
    {
        $name = 'APP_ROUTES_CACHE';
        $vorher = [getenv($name), $_ENV[$name] ?? null, $_SERVER[$name] ?? null];
        putenv($name.'='.$pfad);
        $_ENV[$name] = $_SERVER[$name] = $pfad;

        try {
            return $bau();
        } finally {
            putenv($vorher[0] === false ? $name : $name.'='.$vorher[0]);
            if ($vorher[1] === null) {
                unset($_ENV[$name]);
            } else {
                $_ENV[$name] = $vorher[1];
            }
            if ($vorher[2] === null) {
                unset($_SERVER[$name]);
            } else {
                $_SERVER[$name] = $vorher[2];
            }
        }
    }

    /** Als root gebaut, muss die Datei trotzdem dem Webnutzer gehören (Vorbild: alte Datei, sonst Ordner). */
    private function rechteUebernehmen(string $ziel, string $neu): void
    {
        $vorbild = is_file($ziel) ? $ziel : dirname($ziel);
        if (function_exists('posix_geteuid') && posix_geteuid() === 0) {
            chown($neu, fileowner($vorbild));
            chgrp($neu, filegroup($vorbild));
        }
        chmod($neu, is_file($ziel) ? fileperms($ziel) & 0777 : 0644);
    }
}
