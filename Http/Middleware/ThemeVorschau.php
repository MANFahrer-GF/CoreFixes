<?php

declare(strict_types=1);

namespace Modules\CoreFixes\Http\Middleware;

use Closure;
use Igaster\LaravelTheme\Facades\Theme;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Symfony\Component\HttpFoundation\Response;

/**
 * Zeigt einzelnen angemeldeten Konten ein anderes Theme als allen anderen.
 *
 * # Der Anlass (13.12.2026)
 *
 * Das neue GSG-Theme soll auf Live angesehen werden, bevor es für alle
 * eingeschaltet wird ("spiel das in live ein, aber nur so, dass ich das
 * sehen kann"). Der Kern kennt nur ein Theme für alle (`general.theme`,
 * gesetzt von `SetActiveTheme`).
 *
 * # Wie
 *
 * Diese Zwischenschicht hängt am Ende der Gruppe `web`, läuft also NACH
 * `SetActiveTheme` und überschreibt dessen Wahl nur für die Konten aus
 *
 *     GSG_THEME_VORSCHAU="GSG:1"        (Theme:Benutzer-ID[,ID…])
 *
 * Ohne Eintrag, mit unbekanntem Theme (weder registriert noch als Ordner
 * mit theme.json vorhanden), für Gäste, andere Konten sowie
 * Admin-/API-/Installationswege tut sie nichts. `?vorschau=aus` schaltet
 * für die laufende Sitzung zurück aufs normale Theme, `?vorschau=an` wieder
 * ein (zum Vergleichen).
 *
 * Hinweis: `env()` liefert bei `config:cache` nichts; die Vorschau ist dann
 * schlicht aus (GSG läuft ohne Konfigurations-Cache).
 */
class ThemeVorschau
{
    /** Wie in SetActiveTheme: dort wählt der Kern nie ein Theme. */
    public const AUSNAHMEN = ['admin', 'admin/*', 'api', 'api/*', 'importer', 'importer/*', 'install', 'install/*', 'update', 'update/*'];

    private const SITZUNG_AUS = 'corefixes.theme_vorschau_aus';

    /** Anfrage-Merker: diese Anfrage läuft mit dem Vorschau-Theme (Fix 19). */
    public const ATTRIBUT = 'corefixes.theme_vorschau';

    /** Schutz gegen Rekursion: unser eigenes Theme::set löst dasselbe Ereignis aus. */
    private static bool $setztGerade = false;

    public function handle(Request $request, Closure $next): Response
    {
        $this->umschalten($request);

        return $next($request);
    }

    private function umschalten(Request $request): void
    {
        [$theme, $konten] = self::einstellung(env('GSG_THEME_VORSCHAU'));
        if ($theme === null || $request->is(self::AUSNAHMEN)) {
            return;
        }
        $id = Auth::id();
        $konto = $id !== null && in_array((int) $id, $konten, true);
        // Fix 19: Ist jemand angemeldet, entscheidet allein die Kontoliste. Ein anderes Konto
        // auf einem Vorschau-Gerät sieht das normale Theme, das Geräte-Cookie wird gelöscht.
        if ($id !== null && !$konto) {
            if ($request->attributes->has(self::ATTRIBUT)) {
                self::normalesTheme($request);
            }

            return;
        }
        // Gast: Gerät mit gültigem Vorschau-Cookie (ThemeVorschauGeraet)
        $geraet = $request->attributes->get(self::ATTRIBUT) === $theme;
        if (!$konto && !$geraet) {
            return;
        }

        if ($request->hasSession()) {
            $wahl = $request->query('vorschau');
            if ($wahl === 'aus') {
                $request->session()->put(self::SITZUNG_AUS, true);
            } elseif ($wahl === 'an') {
                $request->session()->forget(self::SITZUNG_AUS);
            }
            if ($request->session()->get(self::SITZUNG_AUS)) {
                self::normalesTheme($request);

                return;
            }
        }

        if (self::vorhanden($theme)) {
            Theme::set($theme);
            $request->attributes->set(self::ATTRIBUT, $theme);
            if ($konto) {
                $request->attributes->set(ThemeVorschauGeraet::KONTO_ERKANNT, $theme);
            }
        }
    }

    /**
     * Vorschau für diese Anfrage zurücknehmen: Merker weg, Geräte-Cookie löschen und das
     * allgemeine Theme wieder setzen (die Gerät-Schicht hatte es schon umgeschaltet).
     */
    private static function normalesTheme(Request $request): void
    {
        $request->attributes->remove(self::ATTRIBUT);
        $request->attributes->set(ThemeVorschauGeraet::LOESCHEN, true);
        (new \App\Http\Middleware\SetActiveTheme())->setTheme($request);
    }

    /**
     * Fix 19 (13.12.2026): Fehlerseiten bleiben im Vorschau-Theme.
     *
     * Der Kern setzt beim Darstellen jedes Fehlers das Theme neu
     * (`App\Exceptions\Handler::render()` → `SetActiveTheme::setTheme()`), und
     * zwar auf das allgemeine Theme. Ein 404/500 mitten in einer Vorschau-Seite
     * zeigte darum das alte Theme. `Theme::set()` meldet jeden Wechsel als
     * Ereignis `igaster.laravel-theme.change`; läuft die Anfrage mit der
     * Vorschau und wechselt jemand auf ein anderes Theme, stellen wir die
     * Vorschau sofort wieder her. Ohne Vorschau-Merker tut das nichts.
     */
    public static function beiThemeWechsel(mixed $theme): void
    {
        if (self::$setztGerade || !app()->bound('request')) {
            return;
        }
        $soll = request()->attributes->get(self::ATTRIBUT);
        $name = is_object($theme) && isset($theme->name) ? (string) $theme->name : (is_string($theme) ? $theme : null);
        if (!is_string($soll) || $soll === '' || $name === $soll) {
            return;
        }
        self::$setztGerade = true;
        try {
            Theme::set($soll);
        } finally {
            self::$setztGerade = false;
        }
    }

    /**
     * Registriert ODER als Ordner mit theme.json vorhanden.
     *
     * phpVMS hält die Theme-Liste zwischengespeichert (`themes.cache`,
     * bootstrap/cache/themes.php); ein neu hochgeladenes Theme steht dort erst
     * nach `theme:refresh-cache`. `Theme::set()` kommt auch ohne Eintrag aus
     * (so arbeitet `SetActiveTheme`), nur `exists()` sagt dann "nein".
     */
    public static function vorhanden(string $theme): bool
    {
        if (Theme::exists($theme)) {
            return true;
        }
        $basis = rtrim((string) config('themes.themes_path', resource_path('views/layouts')), '/');

        return is_file($basis.'/'.$theme.'/theme.json');
    }

    /**
     * "GSG:1,5" → ['GSG', [1, 5]]; alles andere → [null, []].
     *
     * @return array{0: ?string, 1: list<int>}
     */
    public static function einstellung(mixed $wert): array
    {
        if (!is_string($wert) || !preg_match('/^\s*([A-Za-z0-9_-]+)\s*:\s*([0-9,\s]+)$/', $wert, $m)) {
            return [null, []];
        }
        $konten = array_values(array_filter(array_map('intval', preg_split('/\s*,\s*/', trim($m[2]))), fn ($i) => $i > 0));

        return $konten ? [$m[1], $konten] : [null, []];
    }
}
