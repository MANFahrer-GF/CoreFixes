<?php

declare(strict_types=1);

namespace Modules\CoreFixes\Observers;

use App\Models\Enums\PirepState;
use App\Models\Pirep;
use Illuminate\Cache\NullStore;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * CORE-FIX 29 — Planstrecke aus dem OFP.
 *
 * ACARS-Clients legen den PIREP mit der Distanz aus dem Flugplan an (`flights.distance`,
 * der Großkreis). Der Core übernimmt die OFP-Strecke nur beim manuellen PIREP
 * (PirepService::create(), `air_distance`). Bei Routen mit großem Umweg ist die
 * Planstrecke dann viel zu kurz: FIN62 RJTT–EFHK über den Pol (Adrian 20.12.2026)
 * stand bei 4.225 nm, der OFP nennt 6.277 nm Route. Geflogene Strecke, Fortschritt
 * und Restanzeigen laufen dadurch über den Plan hinaus.
 *
 * Beim Speichern eines laufenden oder eingereichten PIREPs, an dem ein SimBrief-OFP
 * hängt (`simbrief.pirep_id`), wird die Planstrecke auf `<general><route_distance>`
 * gesetzt: die Bodenstrecke der Route, dieselbe Größe wie die geflogene `distance`.
 * Nur wenn Abflug und Ziel des OFP zum PIREP passen. Angenommene PIREPs und der
 * Altbestand bleiben unberührt. Das OFP (bis ~1 MB) wird je PIREP nur einmal gelesen.
 */
final class PirepPlanstreckeObserver
{
    /** Pufferzeit je PIREP; ein OFP ändert sich nach dem Anhängen nicht mehr. */
    private const PUFFER_S = 6 * 3600;

    /** Pufferzeit, solange kein passender OFP am PIREP hängt. */
    private const PUFFER_OHNE_S = 300;

    public function saving(Pirep $pirep): void
    {
        try {
            $this->planstreckeSetzen($pirep);
        } catch (\Throwable $e) {
            // Ein Fix darf niemals eine PIREP-Meldung kippen.
            Log::error('CoreFixes: Planstrecke aus OFP fehlgeschlagen', [
                'pirep_id' => $pirep->id ?? null,
                'error'    => $e->getMessage(),
            ]);
        }
    }

    private function planstreckeSetzen(Pirep $pirep): void
    {
        $roh = $pirep->getAttributes();
        $id = (string) ($roh['id'] ?? '');
        if ($id === '' || !$pirep->exists) {
            return; // beim Anlegen hängt noch kein OFP am PIREP
        }
        if (!in_array((int) ($roh['state'] ?? -1), [PirepState::IN_PROGRESS, PirepState::PENDING], true)) {
            return;
        }

        $schluessel = 'corefixes:planstrecke:'.$id;
        // Mit CACHE_DRIVER=null (ohne COREFIXES_APP_CACHE) vergisst der Standard-Cache alles;
        // dann der Datei-Cache, sonst läse jeder Heartbeat das OFP neu.
        $puffer = Cache::getStore() instanceof NullStore ? Cache::store('file') : Cache::store();
        $ofp = $puffer->get($schluessel);
        // Beim Einreichen hängt der Core einen OFP erst an: dann einen leeren Puffer nicht glauben.
        if (!is_array($ofp) || ($ofp === [] && (int) $roh['state'] === PirepState::PENDING)) {
            $xml = DB::table('simbrief')->where('pirep_id', $id)->orderByDesc('created_at')->value('ofp_xml');
            $ofp = is_string($xml) ? self::ausOfp($xml) : [];
            // Ohne OFP nur kurz merken: Er kann noch angehängt werden (z. B. beim Einreichen).
            $puffer->put($schluessel, $ofp, empty($ofp) ? self::PUFFER_OHNE_S : self::PUFFER_S);
        }
        if (empty($ofp['nm'])) {
            return;
        }

        $dpt = strtoupper((string) ($roh['dpt_airport_id'] ?? ''));
        $arr = strtoupper((string) ($roh['arr_airport_id'] ?? ''));
        if ($ofp['dpt'] !== $dpt || $ofp['arr'] !== $arr) {
            return; // anderer Flug oder umgeleitet: OFP-Strecke passt nicht
        }

        $jetzt = is_numeric($roh['planned_distance'] ?? null) ? (float) $roh['planned_distance'] : 0.0;
        if (abs($jetzt - $ofp['nm']) >= 1.0) {
            $pirep->planned_distance = $ofp['nm'];
        }
    }

    /**
     * Abflug, Ziel und Routenlänge (nm) aus dem SimBrief-XML; leer, wenn etwas fehlt.
     *
     * @return array{dpt?: string, arr?: string, nm?: float}
     */
    public static function ausOfp(string $xml): array
    {
        $tag = static function (string $text, string $name): ?string {
            return preg_match('~<'.$name.'>(.*?)</'.$name.'>~s', $text, $m) ? $m[1] : null;
        };
        $general = $tag($xml, 'general');
        $origin = $tag($xml, 'origin');
        $destination = $tag($xml, 'destination');
        $nm = $general !== null ? $tag($general, 'route_distance') : null;
        $dpt = $origin !== null ? $tag($origin, 'icao_code') : null;
        $arr = $destination !== null ? $tag($destination, 'icao_code') : null;
        if (!is_numeric($nm) || (float) $nm <= 0 || (float) $nm > 12000 || !$dpt || !$arr) {
            return [];
        }

        return ['dpt' => strtoupper(trim($dpt)), 'arr' => strtoupper(trim($arr)), 'nm' => (float) $nm];
    }
}
