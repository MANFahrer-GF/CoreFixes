<?php

declare(strict_types=1);

namespace Modules\CoreFixes\Observers;

use App\Events\PirepAccepted;
use App\Models\Aircraft;
use App\Models\Enums\PirepState;
use App\Models\Pirep;
use App\Models\User;
use Illuminate\Support\Facades\DB;

/**
 * CORE-FIX 31 — späte Annahme versetzt Maschine und Pilot nicht zurück.
 *
 * `PirepService::accept()` setzt Standort, Landezeit und Sprit der Maschine sowie Standort
 * und letzten PIREP des Piloten immer aus dem gerade angenommenen Flug. Wird ein
 * zurückgehaltener PIREP erst angenommen, nachdem schon ein späterer Flug zählt, springt
 * beides zurück (22.12.2026: TF-ICY und der Pilot von ULAM nach ENSB).
 *
 * Gemerkt wird der Stand direkt vor der Annahme und danach zurückgeschrieben, nicht der
 * spätere Flug nachgerechnet: so bleibt auch eine Versetzung nach diesem Flug erhalten.
 * Flugzeit, Flugzahl und Rang zählen unverändert. Als Singleton registriert, weil Merken
 * und Zurückschreiben zwei Ereignisse desselben Aufrufs sind.
 */
final class SpaeteAnnahmeObserver
{
    private const FLUGZEUG = ['airport_id', 'landing_time', 'fuel_onboard'];

    private const PILOT = ['curr_airport_id', 'last_pirep_id'];

    /** @var array<string, array{flugzeug: ?object, pilot: ?object}> */
    private array $gemerkt = [];

    public function updating(Pirep $pirep): void
    {
        if (!$pirep->isDirty('state') || (int) $pirep->state !== PirepState::ACCEPTED) {
            return;
        }

        $this->gemerkt[(string) $pirep->id] = [
            'flugzeug' => $this->spaeterer($pirep, 'aircraft_id')
                ? DB::table((new Aircraft())->getTable())->where('id', $pirep->aircraft_id)->first(self::FLUGZEUG) : null,
            'pilot' => $this->spaeterer($pirep, 'user_id')
                ? DB::table((new User())->getTable())->where('id', $pirep->user_id)->first(self::PILOT) : null,
        ];
    }

    public function angenommen(PirepAccepted $event): void
    {
        $pirep = $event->pirep;
        $stand = $this->gemerkt[(string) $pirep->id] ?? null;
        unset($this->gemerkt[(string) $pirep->id]);

        if (($stand['flugzeug'] ?? null) !== null) {
            DB::table((new Aircraft())->getTable())->where('id', $pirep->aircraft_id)->update((array) $stand['flugzeug']);
            $pirep->aircraft?->refresh();
        }
        if (($stand['pilot'] ?? null) !== null) {
            DB::table((new User())->getTable())->where('id', $pirep->user_id)->update((array) $stand['pilot']);
            $pirep->user?->refresh();
        }
    }

    /** Zählt für dieselbe Maschine bzw. denselben Piloten schon ein später beendeter Flug? */
    private function spaeterer(Pirep $pirep, string $spalte): bool
    {
        $roh = $pirep->getAttributes();
        $ende = $roh['block_on_time'] ?? $roh['submitted_at'] ?? null;
        if ($ende === null || empty($roh[$spalte])) {
            return false;
        }

        return Pirep::where($spalte, $roh[$spalte])
            ->where('id', '!=', $pirep->id)
            ->where('state', PirepState::ACCEPTED)
            ->whereRaw('COALESCE(block_on_time, submitted_at) > ?', [$ende])
            ->exists();
    }
}
