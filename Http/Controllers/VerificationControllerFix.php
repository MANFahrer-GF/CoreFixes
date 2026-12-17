<?php

declare(strict_types=1);

namespace Modules\CoreFixes\Http\Controllers;

use App\Http\Controllers\Auth\VerificationController;

/**
 * FIX 26 — `/email/verify` und `/email/resend` ohne Anmeldung.
 *
 * Der Kern fragt dort `$request->user()->hasVerifiedEmail()` und verlangt keine Anmeldung; Gäste
 * bekamen HTTP 500. Jetzt führt der Weg wie bei jeder geschützten Seite zur Anmeldung. Der Link aus
 * der Mail (`verify`, signiert) bleibt ohne Anmeldung nutzbar.
 */
final class VerificationControllerFix extends VerificationController
{
    public function __construct()
    {
        parent::__construct();

        $this->middleware('auth')->only('show', 'resend');
    }
}
