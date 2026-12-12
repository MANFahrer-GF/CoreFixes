<?php

declare(strict_types=1);

namespace Modules\CoreFixes\Observers;

use App\Models\Acars;
use App\Models\Bid;
use App\Models\Enums\AcarsType;
use App\Models\Enums\PirepState;
use App\Models\Enums\PirepStatus;
use App\Models\Pirep;
use App\Services\PirepService;
use Illuminate\Support\Facades\Log;

/**
 * CORE-FIX 15 — Buchung geloescht, Flug noch am Boden: laufenden PIREP abbrechen.
 *
 * Hintergrund (GSG 13.11.2026, phpVMS 7.0.13): Ein Pilot startete in AeroACARS
 * einen Flug (prefile: PIREP IN_PROGRESS, Flugzeug D-AIUM IN_USE), loeschte
 * danach auf der Webseite die Buchung und plante neu. Der Kern laesst den
 * PIREP dabei unberuehrt: er blieb in Arbeit, und das Flugzeug blieb gesperrt,
 * bis PirepService::cancel() es ueber DisposableBasics Listener freigab.
 *
 * Regel: Wird die Buchung eines Piloten geloescht und hat derselbe Pilot auf
 * DEMSELBEN Flug einen PIREP in Arbeit, der noch nicht abgehoben hat, wird
 * dieser ueber PirepService::cancel() abgebrochen (dort laufen alle Listener,
 * das Flugzeug wird frei). Ist der Flug schon in der Luft oder weiter, bleibt
 * der PIREP unangetastet.
 *
 * Taxi-In (GSG 11.12.2026, v4B9dJJjJqgwalq3): AeroACARS meldet auch das Rollen
 * NACH der Landung als TXI. Ein Pilot loeschte beim Taxi-In nach 954 NM die
 * Buchung, um den naechsten Flug zu planen, und verlor den ganzen Flug. Der
 * Status allein trennt Taxi-Out und Taxi-In nicht; deshalb gilt ein Flug auch
 * als gestartet, sobald eine aufgezeichnete Position schneller als
 * SCHNELLER_ALS_ROLLEN war (Rollen bleibt weit darunter, der Startlauf nicht)
 * oder hoeher als HOEHER_ALS_BODEN ueber Grund (Hubschrauber, An-2 und kleine
 * Cessnas bleiben im Flug teils unter 80 kt Grundgeschwindigkeit).
 *
 * Warum `deleted` und nicht `deleting`: abgebrochen wird erst, wenn die
 * Buchung wirklich weg ist. Bid hat kein SoftDeletes; BidService::removeBid()
 * ruft forceDelete() am Model, das ist dort ein normales delete() und feuert
 * `deleted` genau einmal. Query-Builder-Loeschungen (`Bid::where()->delete()`,
 * z. B. BidService::removeBidForPirep nach dem Einreichen oder der
 * Ablauf-Cron) feuern kein Model-Ereignis und bleiben unberuehrt.
 */
final class BidDeletedObserver
{
    /**
     * Status vor dem Abheben (app/Models/Enums/PirepStatus.php): alles bis
     * einschliesslich Rollen (TXI) und Rueckkehr zum Stand (GRT); TXI nach der
     * Landung faengt warSchonInFahrt() ab. Ab TAKEOFF
     * (TOF, Startlauf) zaehlt der Flug als gestartet, ebenso PAUSED, EMERG_DESCENT
     * und DIVERTED, weil diese Status auch in der Luft vorkommen.
     */
    public const VOR_DEM_START = [
        PirepStatus::INITIATED,
        PirepStatus::SCHEDULED,
        PirepStatus::BOARDING,
        PirepStatus::RDY_START,
        PirepStatus::PUSHBACK_TOW,
        PirepStatus::DEPARTED,
        PirepStatus::RDY_DEICE,
        PirepStatus::STRT_DEICE,
        PirepStatus::GRND_RTRN,
        PirepStatus::TAXI,
    ];

    /** Grundgeschwindigkeit in Knoten, die beim Rollen nie erreicht wird. */
    public const SCHNELLER_ALS_ROLLEN = 80;

    /** Hoehe ueber Grund in Fuss, die am Boden (auch im Schwebeflug beim Rollen) nie erreicht wird. */
    public const HOEHER_ALS_BODEN = 100;

    public function deleted(Bid $bid): void
    {
        // Verwaiste Buchung ohne (aktiven) Flug: Kern und Disposable raeumen
        // sie beim Seitenaufruf weg. Das ist keine Entscheidung des Piloten.
        if ($bid->flight === null) {
            return;
        }

        $pireps = Pirep::where('user_id', $bid->user_id)
            ->where('flight_id', $bid->flight_id)
            ->where('state', PirepState::IN_PROGRESS)
            ->whereIn('status', self::VOR_DEM_START)
            ->get();

        foreach ($pireps as $pirep) {
            if ($this->warSchonInFahrt($pirep)) {
                Log::info('CoreFixes | Buchung '.$bid->id.' geloescht, PIREP '.$pirep->id.' (Status '.$pirep->status.') war schon gestartet, bleibt bestehen');
                continue;
            }

            try {
                app(PirepService::class)->cancel($pirep);
            } catch (\Throwable $e) {
                Log::error('CoreFixes | Buchung '.$bid->id.' geloescht, PIREP '.$pirep->id.' liess sich nicht abbrechen: '.$e->getMessage());
                continue;
            }

            Log::info('CoreFixes | Buchung '.$bid->id.' geloescht, PIREP '.$pirep->id.' (Status '.$pirep->status.') vor dem Start abgebrochen');

            if (request()->hasSession()) {
                flash()->warning(__('corefixes::bid.flug_abgebrochen'));
            }
        }
    }

    /** Gab es eine Position mit Startlauf- oder Fluggeschwindigkeit oder Flughoehe? */
    private function warSchonInFahrt(Pirep $pirep): bool
    {
        return Acars::where('pirep_id', $pirep->id)
            ->where('type', AcarsType::FLIGHT_PATH)
            ->where(static function ($q): void {
                $q->where('gs', '>', self::SCHNELLER_ALS_ROLLEN)
                  ->orWhere('altitude_agl', '>', self::HOEHER_ALS_BODEN);
            })
            ->exists();
    }
}
