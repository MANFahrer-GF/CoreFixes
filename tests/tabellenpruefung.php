<?php
// Fix 23: gleiche Antworten wie der Kern? Die Testdatenbank ist SQLite, deshalb ein eigenes Skript für MariaDB.
// Lauf im phpVMS-Ordner der Testumgebung (nie live): php <pfad>/CoreFixes/tests/tabellenpruefung.php
require 'vendor/autoload.php'; $app = require 'bootstrap/app.php'; $app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
use Illuminate\Support\Facades\{DB, Schema}; DB::statement('create or replace view '.DB::getTablePrefix().'fix23_ansicht as select 1 a');
$k = DB::connection()->getSchemaBuilder(); $n = app('db.schema'); echo get_class($n), ' Prefix=', DB::getTablePrefix(), "\n";
$namen = array_map(fn ($t) => substr($t['name'], strlen(DB::getTablePrefix())), $k->getTables());
$namen = array_merge($namen, array_map('strtoupper', array_slice($namen, 0, 40)), ['gibt_es_nicht', '', 'fix23_ansicht', 'user%', 'user_', "a'b"]); $f = 0;
foreach ($namen as $x) if ($k->hasTable($x) !== $n->hasTable($x)) { $f++; echo "abweichend: $x\n"; }
Schema::create('fix23_probe', fn ($t) => $t->id()); $a = Schema::hasTable('fix23_probe'); Schema::drop('fix23_probe'); $b = Schema::hasTable('fix23_probe');
DB::statement('drop view '.DB::getTablePrefix().'fix23_ansicht'); echo count($namen), " Namen, $f abweichend; neu da: ", var_export($a, true), ', nach Loeschen: ', var_export($b, true), "\n";
foreach (['Kern' => $k, 'neu' => $n] as $w => $s) { $t = microtime(true); for ($i = 0; $i < 50; $i++) $s->hasTable('users'); printf("%s %.2f ms je Pruefung\n", $w, (microtime(true) - $t) * 20); }
exit($f || !$a || $b ? 1 : 0);
