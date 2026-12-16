<?php

declare(strict_types=1);

namespace Modules\CoreFixes\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\App;
use Symfony\Component\HttpFoundation\Response;

/**
 * Wer keine Sprache nennt, bekommt die Seite auf Deutsch (Fix 22).
 *
 * Anlass (16.12.2026): Googlebot schickt keinen `Accept-Language`-Kopf. Der Kern
 * (`SetActiveLanguage`) nimmt dann die erste Sprache aus `config/languages.php`, also
 * Englisch, und Google kannte die GSG nur englisch. Die Reihenfolge dort zu drehen wäre
 * eine Core-Änderung und gäbe auch Niederländern oder Polen Deutsch.
 *
 * Läuft in der Gruppe `web` nach `SetActiveLanguage`. Browser nennen immer eine Sprache,
 * für sie und für das Cookie `lang` ändert sich nichts.
 */
class DeutschOhneSprachwunsch
{
    public function handle(Request $request, Closure $next): Response
    {
        $wunsch = trim((string) $request->header('Accept-Language'));
        if (($wunsch === '' || $wunsch === '*') && !$request->hasCookie('lang')) {
            App::setLocale('de');
        }

        return $next($request);
    }
}
