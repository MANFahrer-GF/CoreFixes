<?php

declare(strict_types=1);

namespace Modules\CoreFixes\Exceptions;

use App\Exceptions\AbstractHttpException;
use App\Models\Aircraft;

/**
 * Flugstart mit einer Maschine in Wartung (Fix 30).
 *
 * Bewusst ein eigener Fehlertyp statt des Core-Fehlers `aircraft-not-available`: den
 * übersetzt AeroACARS in „steht woanders oder ist in use“. Bei jedem anderen Typ zeigt
 * der Client den `title` im Wortlaut, der Pilot liest also den wahren Grund.
 */
final class AircraftInMaintenanceException extends AbstractHttpException
{
    public function __construct(private readonly Aircraft $aircraft, ?string $bis = null)
    {
        $reg = (string) $aircraft->registration;
        parent::__construct(400, sprintf(
            '%s ist %sin Wartung, bitte ein anderes Flugzeug wählen. / %s is in maintenance%s, please choose another aircraft.',
            $reg,
            $bis !== null ? 'bis '.$bis.' ' : '',
            $reg,
            $bis !== null ? ' until '.$bis : '',
        ));
    }

    public function getErrorType(): string
    {
        return 'aircraft-in-maintenance';
    }

    public function getErrorDetails(): string
    {
        return $this->getMessage();
    }

    public function getErrorMetadata(): array
    {
        return ['aircraft_id' => $this->aircraft->id];
    }
}
