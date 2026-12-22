<?php

declare(strict_types=1);

namespace Modules\CoreFixes\Observers;

use App\Models\Aircraft;
use App\Models\Enums\AircraftStatus;
use App\Models\Enums\PirepSource;
use App\Models\Enums\PirepState;
use App\Models\Pirep;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use Modules\CoreFixes\Exceptions\AircraftInMaintenanceException;

/**
 * CORE-FIX 30 — kein Flugstart mit einer Maschine in Wartung.
 *
 * `PirepService::prefile()` prüft nur `aircraft.state` (PARKED), nie `aircraft.status`.
 * Die Wartung blendet die Maschine nur aus den Auswahllisten aus; mit einem schon
 * vorhandenen Flugplan oder einer Buchung kommt man trotzdem los (Anlass: TF-ICY nach dem
 * Unfall vom 22.12.2026).
 *
 * Geprüft wird beim Anlegen eines laufenden PIREPs und beim Wechsel des Flugzeugs während
 * des Fluges. Ein laufender Flug, dessen Maschine unterwegs gesperrt wird (Absturz), bleibt
 * unberührt, sonst käme der Unfall-PIREP nie an. Überführungen zur Werft und zurück
 * fliegen mit Status ACTIVE. Manuelle PIREPs beschreiben vergangene Flüge und zählen nicht.
 */
final class PirepWartungssperreObserver
{
    public function creating(Pirep $pirep): void
    {
        $this->pruefen($pirep);
    }

    public function updating(Pirep $pirep): void
    {
        if ($pirep->isDirty('aircraft_id')) {
            $this->pruefen($pirep);
        }
    }

    private function pruefen(Pirep $pirep): void
    {
        // Nur ACARS-Flüge (AeroACARS, smartCARS, Stratos setzen die Quelle). Nachträge laufen
        // teils auch über prefile() (PaxStudio) oder haben noch keinen Status (Core-Formular).
        if ((int) $pirep->source !== PirepSource::ACARS || (int) $pirep->state !== PirepState::IN_PROGRESS
            || empty($pirep->aircraft_id)) {
            return;
        }

        $aircraft = Aircraft::find($pirep->aircraft_id);
        if ($aircraft === null || $aircraft->status !== AircraftStatus::MAINTENANCE) {
            return;
        }

        Log::info('CoreFixes: Flugstart abgelehnt, Maschine in Wartung', [
            'aircraft' => $aircraft->registration,
            'user_id'  => $pirep->user_id,
        ]);

        throw new AircraftInMaintenanceException($aircraft, $this->bis($aircraft));
    }

    /** Ende der Wartung laut DisposableSpecial, sonst null (Text ohne Datum). */
    private function bis(Aircraft $aircraft): ?string
    {
        if (!Schema::hasTable('disposable_maintenance')) {
            return null;
        }
        $ende = DB::table('disposable_maintenance')
            ->where('aircraft_id', $aircraft->id)->value('act_end');

        return $ende !== null ? Carbon::parse($ende)->format('d.m.Y') : null;
    }
}
