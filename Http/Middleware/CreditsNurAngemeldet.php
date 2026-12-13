<?php

declare(strict_types=1);

namespace Modules\CoreFixes\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Symfony\Component\HttpFoundation\Response;

/**
 * Die Credits-Seite des Kerns (/credits) nur für angemeldete Piloten (Fix 17).
 *
 * Anlass (Thomas, 13.12.2026): „Wir möchten die Credits-Seite nie wieder nach außen
 * spiegeln … Wer die Credits-Seite aufruft, ohne angemeldet zu sein, kriegt ein
 * 400er oder ein 500er Fehler, mir völlig egal.“ Der Kern legt die Route öffentlich
 * an (RouteServiceProvider, Gruppe frontend). Statt die Core-Datei zu ändern, hängt
 * diese Zwischenschicht in der Gruppe `web` und antwortet Gästen mit 404, damit die
 * Seite von außen wie nicht vorhanden aussieht.
 */
class CreditsNurAngemeldet
{
    public function handle(Request $request, Closure $next): Response
    {
        if (!Auth::check() && strtolower(trim($request->path(), '/')) === 'credits') {
            abort(404);
        }

        return $next($request);
    }
}
