<?php

declare(strict_types=1);

namespace Modules\CoreFixes\Tests\Feature;

use App\Models\Aircraft;
use App\Models\Airline;
use App\Models\Airport;
use App\Models\Enums\PirepState;
use App\Models\Pirep;
use App\Models\User;
use App\Services\PirepService;
use Illuminate\Support\Facades\DB;
use Modules\CoreFixes\Observers\PirepWartungssperreObserver;
use Modules\CoreFixes\Providers\CoreFixesServiceProvider;
use Tests\TestCase;

/**
 * FIX 30 + 31 (TF-ICY, 22.12.2026): kein Flugstart mit einer Maschine in Wartung, und eine
 * späte Annahme versetzt Maschine und Pilot nicht zurück.
 * Lauf: im Ordner ~/Claude/phpvms-7
 * `vendor/bin/phpunit <pfad>/CoreFixes/tests/Feature/WartungssperreUndSpaeteAnnahmeTest.php`
 */
final class WartungssperreUndSpaeteAnnahmeTest extends TestCase
{
    private Aircraft $ac;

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
        $this->assertStringStartsWith($basis, (new \ReflectionClass(PirepWartungssperreObserver::class))->getFileName());
        (new CoreFixesServiceProvider($this->app))->boot();

        foreach (['ENTC', 'ENSB', 'ULAM'] as $icao) {
            Airport::factory()->create(['id' => $icao, 'icao' => $icao]);
        }
        $subfleet = $this->createSubfleetWithAircraft(2, 'ENTC');
        $rank = $this->createRank(10, [$subfleet['subfleet']->id]);
        $this->user = User::factory()->create(['rank_id' => $rank->id, 'curr_airport_id' => 'ENTC']);
        $this->ac = $subfleet['aircraft']->first();
        $this->updateSetting('pilots.only_flights_from_current', 'false');
        $this->updateSetting('pireps.only_aircraft_at_dpt_airport', 'false');
    }

    private function prefile(string $von = 'ENTC', string $nach = 'ENSB')
    {
        return $this->post('/api/pireps/prefile', [
            'airline_id' => Airline::first()->id, 'aircraft_id' => $this->ac->id, 'dpt_airport_id' => $von,
            'arr_airport_id' => $nach, 'flight_number' => (string) random_int(100, 9999), 'level' => 35000,
            'planned_distance' => 400, 'planned_flight_time' => 60, 'source_name' => 'AeroACARS',
        ]);
    }

    /** Geflogener, wartender PIREP, Block-Ende vor $vorMin Minuten. */
    private function geflogen(string $von, string $nach, int $vorMin): Pirep
    {
        $id = $this->prefile($von, $nach)->json('data.id');
        DB::table('pireps')->where('id', $id)->update([
            'state' => PirepState::PENDING, 'flight_time' => 60, 'submitted_at' => now()->subMinutes($vorMin),
            'block_on_time' => now()->subMinutes($vorMin),
        ]);

        return Pirep::find($id);
    }

    private function sperren(): void
    {
        DB::table('aircraft')->where('id', $this->ac->id)->update(['status' => 'M']);
    }

    public function test_start_in_wartung_wird_mit_klartext_abgelehnt(): void
    {
        $this->sperren();
        $antwort = $this->prefile();
        $antwort->assertStatus(400);
        $this->assertStringEndsWith('aircraft-in-maintenance', $antwort->json('type'));
        $this->assertStringContainsString($this->ac->registration, $antwort->json('title'));
        $this->assertSame(0, Pirep::count());
    }

    public function test_laufender_flug_bleibt_unberuehrt(): void
    {
        $id = $this->prefile()->json('data.id');
        $this->sperren();
        $this->put("/api/pireps/$id/update", ['distance' => 10])->assertStatus(200);
    }

    public function test_manueller_pirep_bleibt_moeglich(): void
    {
        $this->sperren();
        $pirep = new Pirep(['airline_id' => Airline::first()->id, 'aircraft_id' => $this->ac->id, 'flight_number' => '77',
            'dpt_airport_id' => 'ENTC', 'arr_airport_id' => 'ENSB', 'flight_time' => 60]);
        $pirep->user_id = $this->user->id;
        $this->assertTrue(app(PirepService::class)->create($pirep)->exists);
    }

    public function test_nachtrag_ueber_paxstudio_bleibt_moeglich(): void
    {
        // PaxStudio\PirepController::store(): prefile + file + submit, ohne Quelle.
        $this->sperren();
        $svc = app(PirepService::class);
        $pirep = $svc->prefile($this->user, ['airline_id' => Airline::first()->id, 'aircraft_id' => $this->ac->id,
            'flight_number' => '78', 'dpt_airport_id' => 'ENTC', 'arr_airport_id' => 'ENSB', 'flight_time' => 60,
            'source_name' => 'PaxStudio']);
        $svc->submit($svc->file($pirep));
        $this->assertNotSame(PirepState::IN_PROGRESS, $pirep->fresh()->state);
    }

    public function test_spaete_annahme_laesst_maschine_und_pilot_stehen(): void
    {
        $alt = $this->geflogen('ENTC', 'ENSB', 180);
        $neu = $this->geflogen('ENSB', 'ULAM', 5);
        app(PirepService::class)->accept($neu);
        app(PirepService::class)->accept($alt);

        $this->assertSame('ULAM', $this->ac->fresh()->airport_id);
        $this->assertSame('ULAM', $this->user->fresh()->curr_airport_id);
        $this->assertSame($neu->id, $this->user->fresh()->last_pirep_id);
    }

    public function test_annahme_in_der_reihenfolge_versetzt_wie_bisher(): void
    {
        $alt = $this->geflogen('ENTC', 'ENSB', 180);
        $neu = $this->geflogen('ENSB', 'ULAM', 5);
        app(PirepService::class)->accept($alt);
        $this->assertSame('ENSB', $this->ac->fresh()->airport_id);
        app(PirepService::class)->accept($neu);
        $this->assertSame('ULAM', $this->ac->fresh()->airport_id);
        $this->assertSame('ULAM', $this->user->fresh()->curr_airport_id);
    }
}
