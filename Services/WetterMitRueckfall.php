<?php

declare(strict_types=1);

namespace Modules\CoreFixes\Services;

use App\Contracts\Metar;
use App\Support\HttpClient;
use GuzzleHttp\Exception\ClientException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;

/**
 * FIX 18 — METAR/TAF von aviationweather.gov mit Wiederholung und letztem guten Wert.
 *
 * # Der Anlass (13.12.2026)
 *
 * Auf GSG-Live blieb der Wetterkasten zeitweise leer: 11.-13.12. 20x
 * `cURL error 28: Operation timed out after 4002 milliseconds with 0 bytes received`
 * (davon 13.12. 6x TAF bei 35 Wetterabrufen), einmal HTTP 502. Sonst antwortet der
 * Dienst vom Server in 0,08-0,3 s; einzelne Verbindungen haengen also. Der Kern
 * (`App\Services\Metar\AviationWeather`) gibt dann `''` zurueck, die Anzeige fehlt.
 * Upstream hat dort nicht einmal eine Lese-Zeitgrenze (Live war von Hand auf 4 s
 * gesetzt, ein phpVMS-Update nimmt das wieder weg).
 *
 * # Was diese Klasse anders macht
 *
 * - Je Abruf hoechstens zwei Versuche zu je {@see ZEITGRENZE} s auf frischer Verbindung.
 *   Ein Abruf blockiert damit hoechstens so lange wie heute (4 s); der Seitenaufbau
 *   ist ohnehin nicht betroffen, die Wetterkaesten laden asynchron nach.
 * - Wiederholt wird nur bei Zeitueberschreitung, Verbindungs- oder Serverfehler (5xx),
 *   nicht bei 4xx.
 * - Jeder gute Wert wird als „letzter guter Wert“ im Datei-Speicher abgelegt
 *   (unabhaengig vom Anwendungs-Cache, dessen Wetter-Ausnahme bleibt: frisch geht vor).
 * - Scheitern beide Versuche, kommt der letzte gute Wert, solange er nicht aelter ist als
 *   {@see HOECHSTALTER} (METAR 3 h, TAF 6 h). Die Meldung selbst traegt ihre Ausgabezeit
 *   (`DDHHMMZ`), der Pilot sieht also, wie alt sie ist. Gibt es keinen, bleibt es wie heute: `''`.
 *
 * Gebunden wird nur, wenn `phpvms.metar_lookup` der Kern-Dienst AviationWeather ist.
 */
class WetterMitRueckfall extends Metar
{
    public const METAR_URL = 'https://aviationweather.gov/api/data/metar?ids=';

    public const TAF_URL = 'https://aviationweather.gov/api/data/taf?ids=';

    /** Sekunden je Versuch (Verbindung + Antwort). Normal 0,08-0,3 s, gemessen 13.12.2026. */
    public const ZEITGRENZE = 2.0;

    public const VERSUCHE = 2;

    /** Sekunden, die ein letzter guter Wert als Rueckfall gilt. */
    public const HOECHSTALTER = ['metar' => 3 * 3600, 'taf' => 6 * 3600];

    public const SCHLUESSEL = 'corefixes.wetter.letzter.';

    public function __construct(private readonly HttpClient $httpClient)
    {
    }

    protected function get_metar($icao): string
    {
        return $this->abrufen('metar', (string) $icao);
    }

    protected function get_taf($icao): string
    {
        return $this->abrufen('taf', (string) $icao);
    }

    private function abrufen(string $art, string $icao): string
    {
        if ($icao === '') {
            return '';
        }

        $url = ($art === 'metar' ? static::METAR_URL : static::TAF_URL).$icao;
        $fehler = null;

        for ($versuch = 1; $versuch <= self::VERSUCHE; $versuch++) {
            try {
                $roh = $this->httpClient->get($url, [
                    'timeout'         => self::ZEITGRENZE,
                    'connect_timeout' => self::ZEITGRENZE,
                ]);
                $wert = $this->bereinigen($art, $roh);
                if ($wert !== '') {
                    $this->merken($art, $icao, $wert);
                }

                return $wert;
            } catch (ClientException $e) {
                // 4xx: eine Wiederholung aendert nichts.
                $fehler = $e;
                break;
            } catch (\Throwable $e) {
                $fehler = $e;
            }
        }

        $letzter = $this->letzter($art, $icao);
        if ($letzter !== null) {
            Log::warning(sprintf(
                '[CoreFixes] %s %s: Wetterdienst nicht erreichbar (%s), letzter guter Wert von vor %d min',
                strtoupper($art), $icao, $fehler?->getMessage(), intdiv(time() - $letzter['zeit'], 60)
            ));

            return $letzter['wert'];
        }

        // Ohne Rueckfall wie bisher im Kern geloggt, damit Auswertungen vergleichbar bleiben.
        Log::error('Error reading '.strtoupper($art).': '.$fehler?->getMessage());

        return '';
    }

    /** Wie der Kern: METAR getrimmt, TAF zusaetzlich ohne " \n". */
    private function bereinigen(string $art, mixed $roh): string
    {
        if (! is_string($roh)) {
            return '';
        }

        return $art === 'taf' ? trim(str_replace(" \n", '', $roh)) : trim($roh);
    }

    private function merken(string $art, string $icao, string $wert): void
    {
        try {
            Cache::store('file')->put(self::SCHLUESSEL.$art.'.'.$icao, ['wert' => $wert, 'zeit' => time()], self::HOECHSTALTER[$art]);
        } catch (\Throwable $e) {
            // Ein voller oder gesperrter Datei-Speicher darf die frische Anzeige nicht kosten.
        }
    }

    /** @return array{wert: string, zeit: int}|null */
    private function letzter(string $art, string $icao): ?array
    {
        try {
            $eintrag = Cache::store('file')->get(self::SCHLUESSEL.$art.'.'.$icao);
        } catch (\Throwable $e) {
            return null;
        }

        if (! is_array($eintrag) || ! is_string($eintrag['wert'] ?? null) || $eintrag['wert'] === '' || ! is_int($eintrag['zeit'] ?? null)) {
            return null;
        }

        return time() - $eintrag['zeit'] <= self::HOECHSTALTER[$art] ? $eintrag : null;
    }
}
