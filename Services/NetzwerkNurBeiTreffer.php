<?php

declare(strict_types=1);

namespace Modules\CoreFixes\Services;

use App\Models\PirepFieldValue;
use Modules\DisposableBasic\Models\DB_WhazzUpCheck;
use Modules\DisposableBasic\Services\DB_PirepServices;

/**
 * Fix 28 — „Network Online“ zeigt nur ein Netz, in dem der Pilot gesehen wurde.
 *
 * DisposableBasic prüft während des Flugs, ob der Pilot im VATSIM-/IVAO-Datenstrom
 * steht, und schreibt danach in `CheckWhazzUp()` mit `RecordNetwork()` das
 * PIREP-Feld `network-online`. Geschrieben wird aber das AUSGEWÄHLTE Netz, nicht das
 * Ergebnis: Mit `dbasic.networkcheck_server = VATSIM` (GSG) bekam jeder Pilot mit
 * VATSIM-ID „VATSIM“, auch wenn er nie online war (19.12.2026 gemessen: zwei
 * laufende Flüge mit 0 von 125 bzw. 0 von 6 Treffern standen auf VATSIM). Der
 * Listener `Pirep_Filed` setzt bei 0 % zwar auf OFFLINE zurück, aber
 * `Pirep_StatusChange` ruft die Prüfung bei jedem Statuswechsel erneut auf und
 * schrieb danach wieder VATSIM (zwei angenommene PIREPs mit 0 %).
 *
 * Der Fix lässt die Prüfung des Moduls unverändert laufen und setzt das Feld danach
 * aus den gespeicherten Prüfungen dieses PIREPs: das Netz des letzten Treffers,
 * sonst OFFLINE. Ein einmal gesehenes Netz bleibt so für den Flug stehen.
 * Alle Aufrufe holen den Dienst über `app(DB_PirepServices::class)`
 * (`Pirep_Updated`, `Pirep_StatusChange`), eine Bindung deckt sie ab.
 *
 * @see \Modules\CoreFixes\Providers\CoreFixesServiceProvider
 */
final class NetzwerkNurBeiTreffer extends DB_PirepServices
{
    public function CheckWhazzUp($pirep = null)
    {
        parent::CheckWhazzUp($pirep);

        if (!$pirep) {
            return;
        }

        $netz = DB_WhazzUpCheck::where('pirep_id', $pirep->id)
            ->where('is_online', 1)
            ->orderByDesc('id')
            ->value('network');

        PirepFieldValue::updateOrCreate(
            ['pirep_id' => $pirep->id, 'slug' => 'network-online'],
            ['name' => 'Network Online', 'value' => $netz ?: 'OFFLINE', 'source' => 1]
        );
    }
}
