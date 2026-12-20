<?php

declare(strict_types=1);

namespace Modules\CoreFixes\Tests\Feature;

use App\Models\Airline;
use App\Models\Airport;
use App\Models\Enums\PirepState;
use App\Models\Pirep;
use App\Models\SimBrief;
use App\Models\User;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Modules\CoreFixes\Observers\PirepPlanstreckeObserver;
use Modules\CoreFixes\Providers\CoreFixesServiceProvider;
use Tests\TestCase;

/**
 * FIX 29: Planstrecke aus dem OFP (Adrian 20.12.2026: FIN62 RJTT–EFHK über den Pol
 * stand mit 4.225 nm Großkreis im PIREP, der OFP nennt 6.277 nm Route).
 * Geht den Weg des Clients: Prefile mit Großkreis -> OFP hängt am PIREP -> Heartbeat
 * über /update -> Planstrecke in der DB.
 * Lauf: im Ordner ~/Claude/phpvms-7
 * `vendor/bin/phpunit <pfad>/CoreFixes/tests/Feature/PlanstreckeAusOfpTest.php`
 */
final class PlanstreckeAusOfpTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        $basis = realpath(__DIR__.'/../..');
        spl_autoload_register(static function (string $klasse) use ($basis): void {
            if (str_starts_with($klasse, 'Modules\\CoreFixes\\')) {
                $datei = $basis.'/'.str_replace('\\', '/', substr($klasse, strlen('Modules\\CoreFixes\\'))).'.php';
                if (is_file($datei)) {
                    require_once $datei;
                }
            }
        }, true, true);
        $this->assertStringStartsWith($basis, (new \ReflectionClass(PirepPlanstreckeObserver::class))->getFileName());

        // Die echte Registrierung des Moduls (Provider::boot), nicht ein eigenes observe().
        (new CoreFixesServiceProvider($this->app))->boot();
        Cache::flush();
    }

    /** Ausschnitt eines echten SimBrief-OFP (FIN62, Felder wie auf GSG gespeichert). */
    private static function ofp(string $dpt, string $arr, string $nm): string
    {
        return '<?xml version="1.0" encoding="UTF-8"?>'."\n<OFP><params><request_id>1</request_id></params>"
            .'<general><icao_airline>FIN</icao_airline><flight_number>62</flight_number><initial_altitude>35000</initial_altitude>'
            .'<gc_distance>4225</gc_distance><route_distance>'.$nm.'</route_distance><air_distance>5831</air_distance></general>'
            .'<origin><icao_code>'.$dpt.'</icao_code><iata_code>HND</iata_code></origin>'
            .'<destination><icao_code>'.$arr.'</icao_code><iata_code>HEL</iata_code></destination>'
            .'<alternate><icao_code>EETN</icao_code></alternate>'
            .'<navlog><fix><ident>OMEKA</ident><distance>16</distance></fix></navlog></OFP>';
    }

    /** Prefile wie AeroACARS: Planstrecke = Großkreis aus dem Flugplan. */
    private function prefile(): array
    {
        $subfleet = $this->createSubfleetWithAircraft(1);
        $rank = $this->createRank(10, [$subfleet['subfleet']->id]);
        $this->user = User::factory()->create(['rank_id' => $rank->id]);
        $dpt = Airport::factory()->create(['id' => 'RJTT', 'icao' => 'RJTT']);
        $arr = Airport::factory()->create(['id' => 'EFHK', 'icao' => 'EFHK']);
        $antwort = $this->post('/api/pireps/prefile', [
            'airline_id'          => Airline::factory()->create()->id,
            'aircraft_id'         => $subfleet['aircraft']->first()->id,
            'dpt_airport_id'      => $dpt->icao,
            'arr_airport_id'      => $arr->icao,
            'flight_number'       => '62',
            'level'               => 35000,
            'planned_distance'    => 4225,
            'planned_flight_time' => 700,
            'source_name'         => 'AeroACARS/3.3.9',
        ]);
        $antwort->assertOk();

        return $antwort->json('data');
    }

    private function ofpAnhaengen(string $pirepId, string $xml): void
    {
        SimBrief::factory()->create(['user_id' => $this->user->id, 'pirep_id' => $pirepId, 'ofp_xml' => $xml]);
    }

    private function heartbeat(string $pirepId): void
    {
        $this->post('/api/pireps/'.$pirepId.'/update', ['status' => 'ENR', 'distance' => 4598.7, 'flight_time' => 600])->assertOk();
    }

    private function planInDb(string $pirepId): float
    {
        return (float) DB::table('pireps')->where('id', $pirepId)->value('planned_distance');
    }

    public function test_heartbeat_setzt_planstrecke_aus_ofp_route(): void
    {
        $p = $this->prefile();
        $this->assertSame(4225.0, $this->planInDb($p['id']));

        $this->ofpAnhaengen($p['id'], self::ofp('RJTT', 'EFHK', '6277'));
        $this->heartbeat($p['id']);

        $this->assertSame(6277.0, $this->planInDb($p['id']));
        // Auch die API (Flugtafel, Live-Karte) liefert den neuen Plan.
        $this->assertEquals(6277, $this->get('/api/pireps/'.$p['id'])->json('data.planned_distance.nmi'));
    }

    public function test_ohne_anwendungs_cache_liest_der_naechste_heartbeat_das_ofp_nicht_neu(): void
    {
        // Live-Grundzustand ohne COREFIXES_APP_CACHE: CACHE_DRIVER=null.
        config(['cache.default' => 'null']);
        Cache::forgetDriver('null');
        Cache::store('file')->flush();
        $p = $this->prefile();
        $this->ofpAnhaengen($p['id'], self::ofp('RJTT', 'EFHK', '6277'));
        $this->heartbeat($p['id']);
        $this->assertSame(6277.0, $this->planInDb($p['id']));

        DB::enableQueryLog();
        $this->heartbeat($p['id']);
        $ofpAbfragen = array_filter(DB::getQueryLog(), static fn (array $q): bool => str_contains($q['query'], 'ofp_xml'));
        DB::disableQueryLog();

        $this->assertSame([], array_values($ofpAbfragen));
        $this->assertSame(6277.0, $this->planInDb($p['id']));
        Cache::store('file')->flush();
    }

    public function test_ohne_ofp_bleibt_der_plan(): void
    {
        $p = $this->prefile();
        $this->heartbeat($p['id']);

        $this->assertSame(4225.0, $this->planInDb($p['id']));
    }

    public function test_ofp_eines_anderen_ziels_wird_nicht_uebernommen(): void
    {
        $p = $this->prefile();
        $this->ofpAnhaengen($p['id'], self::ofp('RJTT', 'EETN', '6100'));
        $this->heartbeat($p['id']);

        $this->assertSame(4225.0, $this->planInDb($p['id']));
    }

    public function test_spaet_angehaengter_ofp_greift_beim_einreichen(): void
    {
        $p = $this->prefile();
        $this->heartbeat($p['id']); // merkt sich „kein OFP“

        $this->ofpAnhaengen($p['id'], self::ofp('RJTT', 'EFHK', '6277'));
        Pirep::find($p['id'])->update(['state' => PirepState::PENDING]);

        $this->assertSame(6277.0, $this->planInDb($p['id']));
    }

    public function test_angenommener_pirep_bleibt_unberuehrt(): void
    {
        $p = $this->prefile();
        DB::table('pireps')->where('id', $p['id'])->update(['state' => PirepState::ACCEPTED]);
        $this->ofpAnhaengen($p['id'], self::ofp('RJTT', 'EFHK', '6277'));
        Pirep::find($p['id'])->update(['notes' => 'nachträglich']);

        $this->assertSame(4225.0, $this->planInDb($p['id']));
    }

    public function test_kaputter_ofp_kippt_den_heartbeat_nicht(): void
    {
        $p = $this->prefile();
        $this->ofpAnhaengen($p['id'], '<OFP><general><route_distance>abc</route_distance></general>');
        $this->heartbeat($p['id']);

        $this->assertSame(4225.0, $this->planInDb($p['id']));
    }
}
