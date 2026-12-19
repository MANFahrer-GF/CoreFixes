<?php

declare(strict_types=1);

namespace Modules\CoreFixes\Tests\Feature;

use App\Events\PirepFiled;
use App\Events\PirepStatusChange;
use App\Models\Enums\PirepState;
use App\Models\Enums\PirepStatus;
use App\Models\Pirep;
use App\Models\PirepFieldValue;
use App\Models\User;
use App\Models\UserField;
use App\Models\UserFieldValue;
use Illuminate\Support\Facades\DB;
use Modules\CoreFixes\Providers\CoreFixesServiceProvider;
use Modules\DisposableBasic\Listeners\Pirep_Filed;
use Modules\DisposableBasic\Listeners\Pirep_StatusChange;
use Modules\DisposableBasic\Models\DB_WhazzUp;
use Tests\TestCase;

/**
 * FIX 28: „Network Online“ zeigt nur ein Netz, in dem der Pilot gesehen wurde.
 * Geht den ganzen Weg: Statuswechsel -> Listener von DisposableBasic ->
 * app(DB_PirepServices::class) -> PIREP-Feld. Der VATSIM-Datenstrom liegt frisch in
 * der Tabelle, es wird nichts heruntergeladen.
 * Lauf: im Ordner ~/Claude/phpvms-7
 * `vendor/bin/phpunit <pfad>/CoreFixes/tests/Feature/NetzwerkNurBeiTrefferTest.php`
 */
final class NetzwerkNurBeiTrefferTest extends TestCase
{
    private const CID = '1234567';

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

        // Die Testinstallation lädt DisposableBasic nicht als Modul, nur die Klassen.
        require_once base_path('modules/DisposableBasic/db_helpers.php');

        // Einstellungen wie auf GSG (19.12.2026 aus phpvmsdisposable_settings).
        foreach (['dbasic.networkcheck' => 'true', 'dbasic.networkcheck_server' => 'VATSIM',
            'dbasic.networkcheck_fieldname_vatsim' => 'VATSIM ID'] as $schluessel => $wert) {
            DB::table('disposable_settings')->updateOrInsert(['key' => $schluessel], ['name' => $schluessel, 'value' => $wert]);
        }
    }

    /** Pilot mit VATSIM-ID; $online = steht er gerade im Datenstrom. */
    private function flug(bool $online, bool $mitFix = true): Pirep
    {
        if ($mitFix) {
            (new CoreFixesServiceProvider($this->app))->register(); // echte Registrierung
        }

        $user = User::factory()->create();
        $feld = UserField::firstOrCreate(['name' => 'VATSIM ID'], ['description' => '', 'show_on_registration' => false, 'required' => false, 'private' => false, 'active' => true]);
        UserFieldValue::create(['user_field_id' => $feld->id, 'user_id' => $user->id, 'value' => self::CID]);

        $piloten = $online ? [['cid' => (int) self::CID, 'callsign' => 'GSG123']] : [['cid' => 999, 'callsign' => 'DLH1']];
        DB_WhazzUp::query()->delete();
        DB_WhazzUp::create(['network' => 'VATSIM', 'pilots' => json_encode($piloten), 'atcos' => '[]', 'observers' => '[]']);

        return Pirep::factory()->create(['user_id' => $user->id, 'state' => PirepState::IN_PROGRESS, 'status' => PirepStatus::ENROUTE]);
    }

    private function statuswechsel(Pirep $pirep, string $status): ?string
    {
        $pirep->status = $status;
        (new Pirep_StatusChange())->handle(new PirepStatusChange($pirep));

        return PirepFieldValue::where(['pirep_id' => $pirep->id, 'slug' => 'network-online'])->value('value');
    }

    public function test_offline_pilot_mit_vatsim_id_steht_auf_offline(): void
    {
        $this->assertSame('OFFLINE', $this->statuswechsel($this->flug(false), PirepStatus::ENROUTE));
    }

    public function test_gegenprobe_ohne_fix_schreibt_das_modul_vatsim(): void
    {
        $this->assertSame('VATSIM', $this->statuswechsel($this->flug(false, false), PirepStatus::ENROUTE));
    }

    public function test_online_pilot_steht_auf_vatsim(): void
    {
        $this->assertSame('VATSIM', $this->statuswechsel($this->flug(true), PirepStatus::ENROUTE));
    }

    public function test_einmal_gesehen_bleibt_vatsim_nach_trennung(): void
    {
        $pirep = $this->flug(true);
        $this->assertSame('VATSIM', $this->statuswechsel($pirep, PirepStatus::ENROUTE));

        DB_WhazzUp::query()->update(['pilots' => json_encode([])]); // Pilot hat sich getrennt
        $this->assertSame('VATSIM', $this->statuswechsel($pirep, PirepStatus::LANDED));
    }

    /** Abgabe wie im Kern: ARRIVED, dann PirepFiled (0 % -> OFFLINE), dann ein weiterer Statuswechsel. */
    private function nachAbgabe(bool $mitFix): ?string
    {
        $pirep = $this->flug(false, $mitFix);
        $this->statuswechsel($pirep, PirepStatus::ENROUTE);
        $this->statuswechsel($pirep, PirepStatus::ARRIVED);
        (new Pirep_Filed())->handle(new PirepFiled($pirep));
        $this->assertSame('OFFLINE', PirepFieldValue::where(['pirep_id' => $pirep->id, 'slug' => 'network-online'])->value('value'));

        return $this->statuswechsel($pirep, PirepStatus::LANDED);
    }

    public function test_statuswechsel_nach_abgabe_macht_offline_nicht_zu_vatsim(): void
    {
        $this->assertSame('OFFLINE', $this->nachAbgabe(true));
    }

    public function test_gegenprobe_ohne_fix_kippt_offline_nach_abgabe_auf_vatsim(): void
    {
        $this->assertSame('VATSIM', $this->nachAbgabe(false));
    }

    /** Modus AUTO, Pilot mit VATSIM- und IVAO-ID; $vatsimOnline = steht er im VATSIM-Datenstrom. */
    private function autoFlug(bool $vatsimOnline, bool $mitFix = true): ?string
    {
        DB::table('disposable_settings')->updateOrInsert(['key' => 'dbasic.networkcheck_server'], ['name' => 'x', 'value' => 'AUTO']);
        DB::table('disposable_settings')->updateOrInsert(['key' => 'dbasic.networkcheck_fieldname_ivao'], ['name' => 'x', 'value' => 'IVAO ID']);
        $pirep = $this->flug($vatsimOnline, $mitFix);
        $feld = UserField::firstOrCreate(['name' => 'IVAO ID'], ['description' => '', 'show_on_registration' => false, 'required' => false, 'private' => false, 'active' => true]);
        UserFieldValue::create(['user_field_id' => $feld->id, 'user_id' => $pirep->user_id, 'value' => '7654321']);
        DB_WhazzUp::create(['network' => 'IVAO', 'pilots' => json_encode([['userId' => 111, 'callsign' => 'AFR1']]), 'atcos' => '[]', 'observers' => '[]']);

        return $this->statuswechsel($pirep, PirepStatus::ENROUTE);
    }

    public function test_auto_ohne_treffer_steht_auf_offline(): void
    {
        $this->assertSame('OFFLINE', $this->autoFlug(false));
    }

    public function test_gegenprobe_auto_ohne_fix_schreibt_auto(): void
    {
        $this->assertSame('AUTO', $this->autoFlug(false, false));
    }

    public function test_auto_mit_vatsim_treffer_steht_auf_vatsim(): void
    {
        $this->assertSame('VATSIM', $this->autoFlug(true));
    }
}
