<?php

declare(strict_types=1);

namespace Modules\CoreFixes\Http\Middleware;

use Closure;
use Igaster\LaravelTheme\Facades\Theme;
use Illuminate\Foundation\Http\Events\RequestHandled;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Cookie;
use Symfony\Component\HttpFoundation\Response;

/**
 * Fix 19 (13.12.2026): Theme-Vorschau hängt am Gerät, nicht nur an der Anmeldung.
 *
 * # Der Anlass
 *
 * Thomas: „Ich will von dem alten Design nichts mehr sehen“ – Login, Logout,
 * Passwort vergessen und Fehlerseiten zeigten das alte Theme, weil die
 * Vorschau (`ThemeVorschau`, Fix 16) nur für angemeldete Konten greift. Vor
 * dem Login und nach dem Logout gibt es kein Konto; bei unbekannten Adressen
 * bricht Laravel sogar vor der Sitzung ab.
 *
 * # Wie
 *
 * Globale Zwischenschicht ganz vorne (vor Wartungsmodus und `EncryptCookies`, auch
 * bei unbekannten Adressen); Cookie setzen/löschen in `abschliessen` (RequestHandled):
 *
 * - Hat `ThemeVorschau` in dieser Anfrage ein Vorschau-Konto erkannt, legt
 *   sie das Geräte-Cookie `gsg_tv` an (1 Jahr): `Theme|Ablauf|HMAC(app.key)`.
 *   Es ist signiert, nicht verschlüsselt; fälschen geht ohne app.key nicht.
 * - Trägt eine Anfrage ein gültiges Cookie für das eingestellte
 *   Vorschau-Theme, gilt die Vorschau für sie als Gast. Ist ein anderes Konto
 *   angemeldet, nimmt `ThemeVorschau` sie zurück und löscht das Cookie. Der Merker
 *   `ThemeVorschau::ATTRIBUT` sorgt dafür, dass `ThemeVorschau` und der
 *   Rücksetz-Schutz bei Fehlerseiten (`ThemeVorschau::beiThemeWechsel`)
 *   greifen.
 * - `?vorschau=aus` löscht das Cookie wieder.
 *
 * Ohne GSG_THEME_VORSCHAU sowie auf Admin-/API-/Installationswegen tut sie
 * nichts.
 */
class ThemeVorschauGeraet
{
    public const COOKIE = 'gsg_tv';

    /** Merker von ThemeVorschau: Konto erkannt → Cookie setzen. */
    public const KONTO_ERKANNT = 'corefixes.theme_vorschau_konto';

    /** Merker: Cookie löschen (?vorschau=aus). */
    public const LOESCHEN = 'corefixes.theme_vorschau_loeschen';

    private const TAGE = 365;

    public function handle(Request $request, Closure $next): Response
    {
        [$theme] = ThemeVorschau::einstellung(env('GSG_THEME_VORSCHAU'));
        if ($theme === null || $request->is(ThemeVorschau::AUSNAHMEN)) {
            return $next($request);
        }

        if ($request->query('vorschau') === 'aus') {
            $request->attributes->set(self::LOESCHEN, true);
        } elseif (self::gueltig($request->cookies->get(self::COOKIE), $theme)) {
            $request->attributes->set(ThemeVorschau::ATTRIBUT, $theme);
            if (ThemeVorschau::vorhanden($theme)) {
                Theme::set($theme);
            }
        }

        return $next($request);
    }

    /**
     * Cookie setzen oder löschen, wenn die Antwort fertig ist. Hängt an `RequestHandled`
     * (nicht hinter `$next`), damit es auch gilt, wenn die Anfrage mit einer Ausnahme endet
     * (404/500 werden erst außerhalb der Middleware-Kette dargestellt).
     */
    public static function abschliessen(RequestHandled $ereignis): void
    {
        $request = $ereignis->request;
        [$theme] = ThemeVorschau::einstellung(env('GSG_THEME_VORSCHAU'));
        if ($theme === null || $request->is(ThemeVorschau::AUSNAHMEN)) {
            return;
        }
        if ($request->attributes->get(self::LOESCHEN)) {
            $ereignis->response->headers->setCookie(self::keks('', -1));
        } elseif ($request->attributes->get(self::KONTO_ERKANNT) === $theme) {
            $bis = time() + self::TAGE * 86400;
            $ereignis->response->headers->setCookie(self::keks(self::wert($theme, $bis), $bis));
        }
    }

    public static function wert(string $theme, int $bis): string
    {
        return $theme.'|'.$bis.'|'.self::signatur($theme.'|'.$bis);
    }

    public static function gueltig(mixed $wert, string $theme): bool
    {
        if (!is_string($wert) || substr_count($wert, '|') !== 2) {
            return false;
        }
        [$t, $bis, $sig] = explode('|', $wert);

        return $t === $theme
            && ctype_digit($bis) && (int) $bis > time()
            && hash_equals(self::signatur($t.'|'.$bis), $sig);
    }

    private static function signatur(string $daten): string
    {
        return hash_hmac('sha256', 'corefixes-theme-vorschau|'.$daten, (string) config('app.key'));
    }

    private static function keks(string $wert, int $bis): Cookie
    {
        return Cookie::create(self::COOKIE, $wert, $bis < 0 ? 1 : $bis, '/', null, null, true, false, Cookie::SAMESITE_LAX);
    }
}
