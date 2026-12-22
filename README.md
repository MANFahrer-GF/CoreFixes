# CoreFixes

Ein phpVMS-7-Modul, das Fixes für **Core-Bugs update-fest** hält.
*(English below — [jump](#corefixes-english))*

## Warum

Einen Core-Bug repariert man normalerweise, indem man die Datei unter `app/` ändert.
Das Problem: Jedes phpVMS-Update überschreibt sie, und der Bug ist still wieder da —
auf GSG ist genau das schon mehrfach passiert (`acars`-Fuel-Fillable, Block-Zeiten).

Dieses Modul fasst **keine einzige fremde Datei an**. Es hängt sich von außen ein — in die
Model-Events, oder (Fix 3) in den Service-Container — und korrigiert das Verhalten. Weder ein
phpVMS- noch ein Modul-Update kann ihm etwas anhaben.

Seit Fix 3 gilt dasselbe Prinzip auch für **Fremdmodule**, nicht nur für den Core.

## Enthaltene Fixes

### 1. PIREP-Block-Zeiten (`PirepBlockTimeObserver`)

**Symptom:** `pireps.block_off_time` bleibt für immer `NULL` — auf GSG bei *jedem*
AeroACARS-PIREP (0 % gefüllt; vmsACARS und smartCARS: 100 %). Module, die Flüge einem
Zeitfenster zuordnen, sehen dadurch nur die Ankunft: Ein Langstreckenflug, der im
Event-Fenster startet und danach landet, fällt aus der Wertung.

**Ursache:** phpVMS *will* die Zeiten selbst nachtragen (`PirepService::create()`):

```php
if (!$pirep->block_on_time)  { $pirep->block_on_time = $pirep->submitted_at ?: now(); }
if (!$pirep->block_off_time && $pirep->flight_time > 0) {
    $pirep->block_off_time = $pirep->block_on_time->subMinutes($pirep->flight_time);
}
```

Beide Guards feuern **nie**. Die Spalten sind mit `App\Casts\CarbonCast` gecastet, und
dessen `get()` macht aus einem `NULL`-Wert `new Carbon(null)` — also die **aktuelle
Uhrzeit**, die immer truthy ist. Der Core prüft damit nie auf „leer", sondern immer auf
„jetzt". Die Spalte bleibt in der Datenbank leer, während jeder Leser einen Zeitstempel
serviert bekommt, der schlicht der Moment des Lesens ist.

**Fix:** Ein `saving`-Observer macht dieselbe Reparatur, die der Core beabsichtigt —
prüft aber den **Rohwert** aus `getAttributes()` statt den vom Cast verfälschten Getter.
Läuft unabhängig davon, welcher ACARS-Client oder Code-Pfad den PIREP anlegt.

Konservativ: gesetzte Werte werden nie überschrieben; ohne Flugzeit wird nichts erfunden
(die Spalte bleibt dann leer, statt eine Zahl zu raten). Ein Fehler im Fix kann eine
PIREP-Einreichung nicht kippen — er wird geloggt und geschluckt.

### 2. Flight-Number-Hard-Block (`FlightNumberObserver`)

**Symptom:** Ein Personal-/Freiflug (z.B. das DisposableSpecial-Modul) kann mit
`flight_number = 0` gespeichert werden — das Formular lehnt nur ein *leeres* Feld ab,
eine „0" zählt als gültige Eingabe. Jeder Consumer der phpVMS-API (Admin-Oberfläche,
ACARS-Clients, Exporte) sieht danach eine bedeutungslose „0" statt eines echten
Identifiers, obwohl das Modul meist einen echten `callsign` (z.B. „7ME") gesetzt hat.

**Warum kein Core-Fix wie bei den Block-Zeiten:** `flights.flight_number` ist
`int(10) unsigned NOT NULL` — eine Normalisierung auf `null` würde den Save entweder
hart brechen oder (da dieser Server ohne `STRICT_TRANS_TABLES` läuft) klaglos wieder
auf `0` zurückfallen.

**Fix:** dieser Observer wirft eine Exception und blockiert damit den Save komplett,
sobald `flight_number <= 0` ist. Kein stilles `return false`: Das Formular, das diesen
Bug auslöst, prüft den Rückgabewert von `save()` nirgends und legt danach *unbedingt*
eine Buchung (`Bid`) gegen die Flight-ID an, inkl. Erfolgsmeldung — ein nur per
`return false` verworfener Save hätte also eine kaputte Buchung erzeugt, die wie ein
Erfolg aussieht. Die Exception bricht die gesamte Anfrage ab, *bevor* die Buchung
entsteht.

Die geworfene `FlightNumberInvalidException` definiert ihre eigene `render()` (ein
dokumentierter Laravel-Erweiterungspunkt — kein Core-File-Edit nötig) und zeigt dem
Piloten eine Meldung **in seiner tatsächlich eingestellten Sprache** (liest dieselbe
`SetActiveLanguage`-Middleware/`lang`-Cookie, die auch der Rest der Seite nutzt) statt
Laravels generischer, immer-englischer Standardfehlerseite.

Die zusätzliche Client-Reparatur bleibt bestehen und ist weiterhin die primäre
Abhilfe für bereits bestehende Fälle: `callsign` wird vor `flight_number` bevorzugt
angezeigt, genau wie phpVMS' eigener `Flight::atc()`-Accessor es bereits tut.

### 3. Wochen-Cron gegen das Platzhalterlimit (`DisposableCronFix`)

**Symptom:** `php artisan cron:weekly` bricht ab mit
`SQLSTATE[HY000] 1390 Prepared statement contains too many placeholders`. Der
Absturz landet ausschließlich im Log — nach außen fällt nichts auf. Auf GSG war
der Wochen-Cron dadurch vom **10.05.2026 bis 18.08.2026**, also rund 14 Wochen,
still tot.

**Ursache:** MySQL erlaubt höchstens **65.535 Platzhalter** je Anweisung.
DisposableSpecial baut an **zwei** Stellen eine Abfrage über eine komplette
Id-Liste:

```php
// CleanAcarsRecords() — hier 195.617 Ids
$records = Acars::withCount(['pirep'])->having('pirep_count', 0)->pluck('id')->toArray();
$acars   = Acars::whereIn('id', $records)->delete();

// CleanRelationships() — hier 189.525 Flüge
$flights = Flight::pluck('id')->toArray();
DB::table('flight_fare')->whereNotIn('flight_id', $flights)->delete();
```

Es ist also keine Einzelstelle, sondern eine **Bauart**: jedes `whereIn`/
`whereNotIn`, dessen Liste aus einem `pluck()` über eine wachsende Tabelle
kommt, kippt irgendwann. Wer nur die erste Stelle repariert, sieht den Cron
sofort an der zweiten sterben.

**Reichweite:** DisposableSpecial ist der **letzte** von fünf Listenern am
`CronWeekly`-Event, deshalb blieb der Schaden klein — mit ausgefallen ist nur
`CleanRelationships()`. Bei einem Listener weiter vorn wäre das anders. Die
Listener-Reihenfolge (`Event::getListeners(CronWeekly::class)`) gehört deshalb
zur Diagnose.

**Fix:** Beide Methoden werden überschrieben — `CleanAcarsRecords()` löscht in
Blöcken zu 1.000, `CleanRelationships()` nutzt eine `whereNotExists`-Unterabfrage
und damit gar keine Platzhalter mehr. Alles andere erbt unverändert.

Der `whereNotNull`-Riegel in der Unterabfrage ist **Bedeutung, keine Kosmetik**:
`NULL NOT IN (...)` ist in SQL unbekannt und traf damit nie zu. Ohne den Riegel
würden Zeilen mit leerem Fremdschlüssel neuerdings mitgelöscht — eine stille
Verhaltensänderung gegenüber dem Original.

**Warum im Container statt in der Moduldatei:** ein Patch an
`modules/DisposableSpecial/` ist beim nächsten Modul-Update weg, und der Fehler
käme still zurück — genau die Falle, wegen der es dieses Modul überhaupt gibt.
Alle vier Aufrufe im Listener holen den Dienst über
`app(DS_CronServices::class)`, also über den Container. Eine einzige Bindung
deckt sie ab, die Fremddatei bleibt unberührt.

**Selbstprüfung:** Der Fix hält den Prüfsummen-Stand der beiden Original-Methoden
fest und vergleicht ihn bei jedem Lauf. Ändert ein Modul-Update die Vorlage,
erscheint eine Warnung im Log — sonst würde dieser Override eine spätere
Korrektur von DisposableSpecial still verdecken. Die Prüfung fällt bewusst leise
aus, wenn sie selbst scheitert: ein Aufräum-Cron darf nicht an seiner eigenen
Selbstkontrolle sterben.

**Nicht angetastet:** die Auswahl der zu löschenden Zeilen. `withCount(['pirep'])`
zählt über die Beziehung, und `Pirep` nutzt SoftDeletes — soft-gelöschte PIREPs
gelten dem Modul also als weg, samt ihrer Positionsspuren. Das ist seit jeher so
und bleibt so.

⚠️ **Falle beim Trockenlauf:** Wer vorher zählen will, wieviel gelöscht würde,
muss **genau die Abfrage des Codes** nachbauen. Ein naheliegendes
`LEFT JOIN pireps` zählt anders (bei uns 195.617 statt 242.400), weil es
soft-gelöschte PIREPs als vorhanden ansieht.

## Achtung: der Cast-Bug bleibt bestehen

Das Modul sorgt dafür, dass die Spalten **gefüllt** werden. Der `CarbonCast` selbst ist
weiterhin kaputt: Liest irgendwo im System ein Datumsfeld, das `NULL` ist, bekommt es
„jetzt" zurück. Wer Code gegen phpVMS schreibt, darf `?? null` **nicht** als
Vorhandensein-Test benutzen — immer gegen `getRawOriginal()` / `getAttributes()` prüfen
oder auf Plausibilität testen.

## Installation

Modul nach `modules/CoreFixes` legen, in der Admin-Oberfläche aktivieren
(Admin → Module) und die Caches leeren. Keine Migration, keine Konfiguration,
keine Abhängigkeiten.

---

# CoreFixes (English)

A phpVMS 7 module that keeps fixes for **core bugs update-proof**.

## Why

The usual way to fix a core bug is to edit the file under `app/`. The problem: every phpVMS
update overwrites it and the bug is silently back. That has bitten us more than once.

This module touches **no third-party file at all**. It hooks in from the outside — into the model
events, or (fix 3) into the service container — and corrects the behaviour. Neither a phpVMS nor a
module update can undo it.

Since fix 3 the same principle covers **third-party modules**, not just the core.

## Included fixes

### 1. PIREP block times (`PirepBlockTimeObserver`)

**Symptom:** `pireps.block_off_time` stays `NULL` forever. On our install that was the case for
*every* PIREP filed by one particular ACARS client (0 % filled, while vmsACARS and smartCARS
filled it 100 % of the time). Modules that map a flight onto a time window therefore only ever
saw the arrival — a long-haul flight departing inside an event window but landing after it fell
out of the scoring.

**Root cause:** phpVMS *intends* to backfill the times itself (`PirepService::create()`):

```php
if (!$pirep->block_on_time)  { $pirep->block_on_time = $pirep->submitted_at ?: now(); }
if (!$pirep->block_off_time && $pirep->flight_time > 0) {
    $pirep->block_off_time = $pirep->block_on_time->subMinutes($pirep->flight_time);
}
```

Neither guard ever fires. Both columns are cast through `App\Casts\CarbonCast`, whose `get()`
turns a `NULL` value into `new Carbon(null)` — i.e. **the current time**, which is always truthy.
The core therefore never tests for "empty", it tests for "now". The column stays empty in the
database while every reader is served a timestamp that is merely the moment of reading.

**Fix:** a `saving` observer performs the very repair the core intends — but checks the **raw
value** from `getAttributes()` instead of the cast-corrupted getter. It runs regardless of which
ACARS client or code path created the PIREP.

Conservative by design: existing values are never overwritten, and without a flight time nothing
is invented (the column simply stays empty rather than carrying a guess). A failure inside the fix
can never break a PIREP submission — it is logged and swallowed.

### 2. Flight-number hard block (`FlightNumberObserver`)

**Symptom:** a Personal/Free flight (e.g. via the DisposableSpecial module) can be
saved with `flight_number = 0` — the form only rejects an *empty* field, a literal
"0" counts as valid input. Every consumer of the phpVMS API (admin UI, ACARS clients,
exports) then sees a meaningless "0" instead of a real identifier, even though the
module usually did set a real `callsign` (e.g. "7ME").

**Why not a core fix like the block-time one:** `flights.flight_number` is
`int(10) unsigned NOT NULL` — normalizing it to `null` would either hard-break the
save, or (since this server runs without `STRICT_TRANS_TABLES`) silently fall back to
`0` again anyway.

**Fix:** this observer throws an exception and blocks the save outright once
`flight_number <= 0`. Not a silent `return false`: the form that triggers this bug
never checks `save()`'s return value and unconditionally creates a booking (`Bid`)
against the flight ID afterward, plus a success message — a save merely dropped via
`return false` would have produced a broken booking that looks like a success. The
exception aborts the whole request *before* that booking is created.

The thrown `FlightNumberInvalidException` defines its own `render()` (a documented
Laravel extension point — no core-file edit needed) and shows the pilot a message
**in whatever language they've actually selected** (reads the same
`SetActiveLanguage` middleware / `lang` cookie the rest of the site uses) instead of
Laravel's generic, always-English default error page.

The client-side fix remains in place and is still the primary remedy for already-
existing cases: `callsign` is preferred over `flight_number` everywhere, exactly like
phpVMS's own `Flight::atc()` accessor already does.

### 3. Weekly cron vs. the placeholder limit (`DisposableCronFix`)

**Symptom:** `php artisan cron:weekly` aborts with
`SQLSTATE[HY000] 1390 Prepared statement contains too many placeholders`. The
crash only ever reaches the log — nothing is visible from the outside. On our
install the weekly cron was silently dead for about 14 weeks because of it.

**Root cause:** MySQL allows at most **65,535 placeholders** per statement.
DisposableSpecial builds a query over a complete ID list in **two** places:

```php
// CleanAcarsRecords() — 195,617 IDs here
$records = Acars::withCount(['pirep'])->having('pirep_count', 0)->pluck('id')->toArray();
$acars   = Acars::whereIn('id', $records)->delete();

// CleanRelationships() — 189,525 flights here
$flights = Flight::pluck('id')->toArray();
DB::table('flight_fare')->whereNotIn('flight_id', $flights)->delete();
```

This is not a single site but a **shape**: any `whereIn`/`whereNotIn` whose list
comes from a `pluck()` over a growing table will eventually tip over. Fix only
the first one and the cron dies at the second immediately.

**Blast radius:** DisposableSpecial is the **last** of five listeners on the
`CronWeekly` event, which kept the damage small — only `CleanRelationships()`
went down with it. A listener further up the chain would be a different story,
so the listener order (`Event::getListeners(CronWeekly::class)`) is part of the
diagnosis.

**Fix:** both methods are overridden — `CleanAcarsRecords()` deletes in chunks of
1,000, `CleanRelationships()` uses a `whereNotExists` subquery and therefore no
placeholders at all. Everything else is inherited unchanged.

The `whereNotNull` guard inside the subquery is **semantics, not cosmetics**:
`NULL NOT IN (...)` is unknown in SQL and therefore never matched. Without the
guard, rows with an empty foreign key would newly be deleted — a silent
behavioural change against the original.

**Why in the container rather than in the module file:** a patch to
`modules/DisposableSpecial/` is gone with the next module update and the bug
would silently return — precisely the trap this module exists for. All four call
sites in the listener resolve the service through `app(DS_CronServices::class)`,
i.e. through the container. A single binding covers them all and the third-party
file stays untouched.

**Self-check:** the fix records a checksum of both original methods and compares
it on every run. If a module update changes the template, a warning appears in
the log — otherwise this override would silently mask a later fix from
DisposableSpecial. The check fails quietly if it breaks itself: a cleanup cron
must not die on its own self-inspection.

**Left alone:** which rows are selected for deletion. `withCount(['pirep'])`
counts through the relation, and `Pirep` uses SoftDeletes — so the module treats
soft-deleted PIREPs as gone, along with their position trails. That has always
been the case and stays that way.

⚠️ **Dry-run trap:** if you want to count what would be deleted beforehand, build
**exactly the query the code uses**. An obvious `LEFT JOIN pireps` counts
differently (195,617 instead of 242,400 for us) because it treats soft-deleted
PIREPs as present.

## Careful: the cast bug itself remains

This module ensures the columns get **filled**. `CarbonCast` is still broken: read any date field
that is `NULL` anywhere in the system and you get "now" back. When writing code against phpVMS,
do **not** use `?? null` as an existence check — read `getRawOriginal()` / `getAttributes()`, or
test for plausibility.

## Installation

Drop the module into `modules/CoreFixes`, enable it under Admin → Modules, clear the caches.
No migration, no configuration, no dependencies.

## Fix 5 — doppelte ACARS-Positionen bei wiederholtem Senden

**Befund (21.08.2026, 6 GSG-Fluege geprueft):** jeder Flug trug 19–122 doppelte
Positionszeilen. Der parallele MQTT-Strom zum VPS-Recorder war bei denselben
Fluegen dublettenfrei (4.448 von 4.461 Punkten eindeutig) — die Erfassung war
sauber, es lag am Weg zu phpVMS.

**Kette:** Der ACARS-Client bricht einen Positions-POST ab (Timeout waehrend
einer Lastspitze). phpVMS merkt davon nichts, weil `ignore_user_abort` erst bei
Output greift und der Insert-Loop keinen erzeugt — es schreibt alle Zeilen und
antwortet 200. Der Client haelt den Batch fuer verloren und sendet erneut.

**Warum nicht einfach der Core-Zweig:** `AcarsController::acars_store` kennt den
Fall bereits — traegt eine Position ein `id`-Feld, ruft er
`Acars::updateOrInsert()`. Das ist aber der **Query-Builder**: keine Timestamps,
keine Casts, kein `$fillable`. Nachgemessen in der lokalen phpVMS-7.0.8-Sandbox:
`created_at` und `updated_at` bleiben **NULL**. Auf GSG sortieren sowohl der
Core-Track (`Pirep::acars()` → `orderBy('created_at')`) als auch das GsgLogbook
genau danach — der Core-Zweig haette die Zeitachse zerstoert.

**Fix:** derselbe Gedanke, nur mit Eloquent (`updateOrCreate`). Der Schluessel
enthaelt bewusst auch die `pirep_id`, sonst koennte ein Client mit einer fremden
`id` eine fremde Position ueberschreiben — der Endpunkt prueft nur, ob der PIREP
existiert und nicht storniert ist.

**Verifiziert** (lokale Sandbox, phpVMS 7.0.8, PHP 8.3):

| Fall | Ergebnis |
|---|---|
| Batch mit `id`, zweimal gesendet | 2 Zeilen bleiben 2 Zeilen |
| … `created_at` / `updated_at` | gesetzt |
| Gegenprobe: Modul deaktiviert | 1 Zeile, `created_at` **NULL** |
| Batch ohne `id`, zweimal | 2 Zeilen (Altverhalten unveraendert) |
| Fremde `id` eines anderen PIREP | fremde Zeile unveraendert |

**Achtung bei phpVMS-Updates:** `acars_store` ist eine Kopie der Core-Methode mit
einer geaenderten Zeile. Nach einem Core-Update gegen das Original vergleichen.

## Zeitplan-Sperren ohne Anwendungs-Cache (v1.6.0)

**Anlass 22.08.2026:** Der tägliche AeroACARS-Health-Report kam **zweimal** — obwohl
er ein `withoutOverlapping()` trägt. Der Schutz arbeitet über den Cache, und auf GSG
steht `CACHE_DRIVER=null`. Gemessen:

```
Cache behält Werte: NEIN
Mutex 1. Versuch: belegt
Mutex 2. Versuch: BELEGT — kein Schutz!
```

Der Mutex ließ sich beliebig oft belegen. Betroffen war **jeder** Überlappungsschutz
im phpVMS, nicht nur dieser Bericht.

⚠️ **`CACHE_DRIVER` bleibt auf `null`** — bewusste Entscheidung: mit Anwendungs-Cache
erscheinen PIREPs und Bewertungen verzögert. Stattdessen bekommt **nur der Zeitplan**
einen eigenen Speicher (`Schedule::useCache('file')`). Die Anwendung cacht dadurch
keine Abfrage, keine Ansicht, keine Route — die Sperrdateien liegen unter
`storage/framework/cache/data` und räumen sich selbst ab.

Der Eingriff prüft vorher, ob der Anwendungs-Cache wirklich nichts behält. Auf einer
Installation mit funktionierendem Cache (etwa Redis) bleibt alles unangetastet — dort
gelten Sperren womöglich serverübergreifend, und das wäre die bessere Wahl.

## Bestenliste: Durchschnitt als solcher beschriftet (v1.7.0)

**Gemeldet 22.08.2026:** „Die Bestenlisten passen auch nicht, ich hatte eine 100er
Landung!" — die Liste zeigte 90.

Nachgerechnet stimmten beide Zahlen: 100 war der beste Flug im August, 89,8 der
Monatsdurchschnitt über neun Flüge. **Alle drei Piloten der Liste hatten eine 100** —
den Ausschlag gibt der Schnitt.

Der Fehler steckt in der Beschriftung. `DB_StatServices::LeaderBoard()` rechnet bei
`score` und `lrate` mit `avg(...)`, und das Widget liefert dafür extra
`column_title = „Durchschnitt"`. Die **Theme-eigene** Fassung der Ansicht benutzt aber
`$footer_type` als Spaltenkopf („Ergebnis") und wirft die richtige Überschrift weg.

Verschärfend: daneben stehen „Höchste/Niedrigste Landerate", die tatsächlich Bestwerte
zeigen. Ein Durchschnitt in derselben Wortwahl daneben liest sich zwangsläufig als
Bestwert.

Repariert wird nicht die Ansicht (die gehört SPTheme und ist beim nächsten Update weg),
sondern der Text, den sie anzeigt: bei Durchschnitts-Typen bekommt die Spalte ein **Ø**
davor. Wirkt in beiden Fassungen. Zahl, Sortierung und Auswahl bleiben unverändert —
die waren nie falsch.


## Anwendungs-Cache mit Statistik- und Wetter-Ausnahme (v1.11.0)

**Anlass 22.10.2026:** Jeder Request auf GSG kostete ~1,5 s, ein großer Teil davon, weil
`CACHE_DRIVER=null` jedes `Cache::remember` ins Leere laufen lässt. Den Cache einfach
einzuschalten ging nicht: Dann erschienen Profil- und Bestenlisten-Werte nach einer Landung
erst Stunden später. DisposableBasic cacht seine Statistik bis Mitternacht UTC und löscht
sie nirgends. Vorgabe: **Mit Cache muss es für Piloten genauso sein wie heute, und das Wetter
immer frisch.**

**Schalter:** `.env` → `COREFIXES_APP_CACHE=redis` (oder ein anderer Store aus
`config/cache.php`, der Sperren kann). **Ohne diese Zeile passiert nichts.**
Einschalten: Zeile setzen, `php artisan cache:clear`.
Ausschalten: Zeile entfernen, `php artisan cache:clear`.

**Was passiert, wenn der Schalter an ist:**
- Der Cache-Manager wird gegen `StatistikCacheManager` getauscht. Dessen Standard-Store
  ist der gewählte Store, eingepackt in `StatistikAusnahmeStore`.
- Schlüssel mit den Anfängen aus `StatistikAusnahmeStore::PRAEFIXE` werden **nie
  gespeichert**, also bei jedem Aufruf frisch gerechnet, exakt wie mit NullStore. Das betrifft
  Piloten-Statistik (DisposableBasic, SPPassport, SkyOps, FleetDesk-Kostenbericht) und Wetter
  (Core METAR/TAF, WeatherBriefing METAR/TAF, ATCNotepad, LiveMap-Wetterkacheln).
- Alles andere wird gecacht: Settings, Modul-Aktivstatus, WeatherBriefing-Versionsschlüssel,
  Flughafen-Lookups.
- **Die Config bleibt unberührt.** `cache.default` bleibt `null`, weil phpVMS selbst
  `config:cache` aufruft (Admin → Wartung, Modulinstallation). Ein dort eingefrorener
  Laufzeitwert legte ohne dieses Modul jede Seite lahm. Mit gecachter Config ist der Schalter
  aus, es gilt also wieder der Zustand ohne Cache.
- Drosseln (`throttle:`) bleiben wirkungslos wie bisher, Zeitplan-Sperren bleiben im
  Datei-Speicher.
- **Fällt Redis aus**, gibt es keinen Fehler: beim Start bleibt alles beim Alten, im Betrieb
  antwortet der Store wie NullStore (Sperre = `NoLock`). Je Prozess steht genau eine Warnung
  im Log.

**Nach dem Einschalten zu beachten:** Settings oder Module, die direkt in der DB geändert
werden, brauchen danach `php artisan cache:clear`. Ein **neues Modul mit
Piloten-Statistik** muss seinen Schlüssel-Anfang in `PRAEFIXE` eintragen, sonst friert dessen
Anzeige ein.

**Gemessen an einer Kopie von Live** (OPcache, Redis, Median): `/api/status` 624 → 439 ms,
`/login` 751 → 526 ms, je −30 %.

## Nicht eingebunden: `Services/SimBriefAirframeAufraeumer.php`

Liegt seit 30.08.2026 auf Live. Der Provider bindet die Klasse seit 01.09.2026 **nicht** mehr
ein, sie ist also wirkungslos. Ins Repo übernommen, damit Repo und Live übereinstimmen. Ob sie
wieder eingebunden oder entfernt wird, ist offen.

## Application cache with statistics and weather exception (v1.11.0, English)

`.env` `COREFIXES_APP_CACHE=redis` switches the application cache on while `CACHE_DRIVER`
stays `null`. Without the line nothing happens.

Keys starting with a prefix from `StatistikAusnahmeStore::PRAEFIXE` (pilot statistics and
weather) are never stored. They behave exactly like Laravel's NullStore, so profile tiles,
leaderboards and METAR/TAF are always fresh, like before. Everything else is cached.

The config is never touched (`cache.default` stays `null`), because phpVMS itself runs
`config:cache`. With a cached config the switch is simply off. Throttles stay inactive and
schedule locks stay on the file store. If Redis fails, the site keeps running as without a
cache, with one log warning per process.

After switching on, run `php artisan cache:clear` after direct DB edits of settings or modules.
Measured on a copy of production: −30 % response time.

## SimBrief-„Default“-Profile gehören zum Grundtyp (v1.12.0, korrigiert in v1.12.1)

Der wöchentliche phpVMS-Import der SimBrief-Profile speichert jedes Profil unter ICAO + Name. SimBriefs
öffentliche Liste führt aber Varianten, deren „Default“ dieselbe ICAO trägt wie der Grundtyp (BBJ2/B738,
E19L/E190, AC1T/AC11, B77F/B77L …). Die zuletzt gelesene Variante überschrieb den Grundtyp: Gemessen am
25.10.2026 erklärt das 188 von 188 „Default“-Zeilen; der B738-„Default“ trug die 46 t Leergewicht der BBJ2,
der E190-„Default“ die 19 Sitze der Lineage.

`Services/SimBriefDefaultKorrektur.php` ist an `SimBriefService` gebunden und führt denselben Import wie der
Core aus, mit einem einzigen Abruf der Liste. Einziger Unterschied: Das id-lose „Default“ einer Variante,
deren airframe_icao einem anderen Typschlüssel gehört, wird nicht geschrieben, sodass die Zeile des
Grundtyps seine eigenen Daten behält. Gleiche Schlüssel wie im Core, also gleiche Zeilen-IDs (PaxStudio
adressiert „Default“ über die Zeilen-ID); nichts wird gelöscht. Ist die Liste nicht abrufbar, passiert wie
im Core nichts. Varianten bekommen keine eigene Zeile,
weil phpVMS zwei „Default“ je ICAO nicht unterscheiden kann; PaxStudio rechnet für „Default“ ohnehin mit
SimBriefs Typstandard je Typschlüssel (ab 2.20.0).

Der alte `SimBriefAirframeAufraeumer` bleibt wie bisher ungebunden.

## SimBrief "Default" airframes belong to the base type (v1.12.0, English)

phpVMS's weekly SimBrief import stores each airframe under ICAO + name, but SimBrief lists variants whose
"Default" shares the base type's ICAO (BBJ2/B738, E19L/E190, AC1T/AC11, B77F/B77L …); the variant read last
overwrote the base type (188 of 188 "Default" rows on 25.10.2026). `SimBriefDefaultKorrektur`, bound to
`SimBriefService`, runs the core import with a single download and skips the id-less "Default" of a variant
whose airframe_icao belongs to another type key, so the base type keeps its own data — same keys and row ids
as the core, nothing deleted.

**v1.12.1:** SimBriefs Typschlüssel steht in `aircraft_id` (BBJ2), `aircraft_icao` ist die ICAO (B738) — 1.12.0 verglich das falsche Feld und übersprang auf Live 0 Varianten. Zusätzlich überschreiben Varianten jetzt auch die Typdaten (`simbrief_aircraft`, je ICAO) des Grundtyps nicht mehr. Vorab an der Liste geprüft: 19 Varianten-Defaults und 19 Typzeilen.

## Fremde Positions-ID wird neu angelegt statt verloren (v1.12.2)

phpVMS 7.0.11 verwirft in `acars_store` eine Positions-`id`, die schon einer Zeile eines **anderen** PIREPs
gehört, und legt die Position neu an. Fix 5 ersetzt `acars_store` und hatte diese Prüfung nicht: Die fremde
Zeile blieb zwar unangetastet (die `pirep_id` steckt im Schlüssel), aber der Insert lief in den
Primärschlüssel und die Position ging still verloren. 1.12.2 übernimmt die Prüfung wörtlich aus dem Core.

Geprüft am 02.11.2026 auf GSG-Live in einer zurückgerollten Transaktion: 1.12.1 „0 positions added“,
1.12.2 „1 positions added“, fremde Zeile unverändert, erneutes Senden mit der eigenen `id` verdoppelt
nichts. Mit AeroACARS praktisch nicht erreichbar (Positions-IDs sind UUIDv4).

## A foreign position id is stored as a new row instead of lost (v1.12.2, English)

phpVMS 7.0.11 drops a position `id` in `acars_store` that already belongs to a row of **another** PIREP and
stores the position as a new row. Fix 5 replaces `acars_store` and lacked that check: the foreign row stayed
untouched (`pirep_id` is part of the key), but the insert hit the primary key and the position was silently
lost. 1.12.2 takes the check verbatim from the core. Verified on GSG live inside a rolled-back transaction.

## Drei Stellen, die phpVMS 7.0.13 sonst bricht (v1.12.3)

phpVMS 7.0.13 ist ein Sicherheitsupdate und schließt dabei drei Wege, auf die GSG sich verlässt.
1.12.3 hält sie von außen offen, ohne die Sicherheitsänderung zurückzunehmen.

- **Fix 10, Seitengröße der API:** Der Kern deckelt jede Seitengröße auf `repository.pagination.limit` (20).
  AeroACARS holt die Flotte mit `/api/fleet?limit=100` und hört auf zu blättern, sobald eine Seite weniger
  als 100 Einträge hat; der Pilot sähe 20 von 815 Subflotten. Für `/api/fleet` gilt ein ausdrücklich
  angefragtes `limit` deshalb wieder bis 100. Ohne `limit` bleibt es bei 20, mehr als 100 gibt es nicht,
  alle anderen API-Wege behalten den Deckel des Kerns.
- **Fix 11, Quelle „manuell“:** AeroACARS meldet einen von Hand beendeten Flug vor der Abgabe mit
  `source: 0`; davon hängen automatische Annahme, Bezahlung und Wartung ab. Der Kern verwirft `source` jetzt.
  Erlaubt bleibt genau eine Richtung, ACARS → manuell, am eigenen PIREP und nur, wenn der Kern die Anfrage
  angenommen hat. Manuell → ACARS bleibt verworfen.
- **Fix 12, Rufzeichen im Profil:** Der Kern speichert nur noch eine feste Liste von Profilfeldern, das
  Rufzeichen aus dem SPTheme-Formular fehlt darin. Es wird nach erfolgreichem Speichern nachgetragen;
  scheitert das Formular, bleibt es unverändert.

Geprüft am 11.11.2026 auf test.kant.ovh (phpVMS 7.0.13, mit und ohne Routen-Cache), Anfragen durch Router
und Zwischenschichten: ohne 1.12.3 kamen bei `limit=100` 20 Einträge und das Rufzeichen blieb stehen; mit
1.12.3 100 Einträge (Seite 2: Rest), `limit=100000` → 100, ohne `limit` → 20; Quelle nur ACARS → manuell,
fremder, stornierter und angenommener PIREP unverändert; Rufzeichen gesäubert gespeichert, bei ungültigem
Formular unverändert, leer → entfernt.

## Three things phpVMS 7.0.13 would otherwise break (v1.12.3, English)

phpVMS 7.0.13 is a security release that closes three paths this installation relies on. 1.12.3 keeps them
working from the outside without undoing the security change.

- **Fix 10, API page size:** the core now caps every page size at `repository.pagination.limit` (20).
  AeroACARS fetches the fleet with `/api/fleet?limit=100` and stops paging once a page has fewer than 100
  entries. For `/api/fleet` an explicitly requested `limit` is honoured again up to 100; the default stays
  20 and every other API route keeps the core cap.
- **Fix 11, source "manual":** AeroACARS marks a manually ended flight with `source: 0` before filing, which
  drives auto-accept, pay and maintenance. The core now drops `source`. Exactly one direction stays allowed:
  ACARS → manual, on the pilot's own PIREP that is still in progress, and only if the core accepted the
  request.
- **Fix 12, callsign in the profile:** the core only saves a fixed list of profile fields; the callsign from
  the SPTheme form is not on it. It is stored after a successful save and left untouched if the form fails.

Verified on a 7.0.13 test installation with requests through the router and middleware, with and without
route cache.

## Wartende PIREPs im Admin: Seite antwortete mit Fehler 500 (v1.12.4)

- **Fix 13:** `/admin/pireps/pending` brach mit HTTP 500 ab. Der Kern ruft dort `orderBy` auf einer fertigen
  Collection auf (`Method Illuminate\Database\Eloquent\Collection::orderBy does not exist`) und filtert
  zusätzlich die Spalte `status` (Flugphase) statt `state` (Bearbeitungsstand). So in phpVMS 7.0.11 und 7.0.13.
- CoreFixes ersetzt nur diese eine Methode (`AdminPirepControllerFix`). Die Seite zeigt jetzt die wartenden
  PIREPs, neueste zuerst, in derselben Ansicht wie die PIREP-Liste. Alle anderen Admin-PIREP-Seiten bleiben
  unverändert.

## Pending PIREPs in the admin: page answered with error 500 (v1.12.4, English)

- **Fix 13:** `/admin/pireps/pending` failed with HTTP 500. The core calls `orderBy` on a finished collection
  there (`Method Illuminate\Database\Eloquent\Collection::orderBy does not exist`) and also filters the
  column `status` (flight phase) instead of `state` (review state). Same in phpVMS 7.0.11 and 7.0.13.
- CoreFixes replaces only this one method (`AdminPirepControllerFix`). The page now lists the pending PIREPs,
  newest first, in the same view as the PIREP list. All other admin PIREP pages stay unchanged.

## Freiflug/PIREP: Flughafen über fremden Code brach mit Fehler 500 ab (v1.12.5)

- **Fix 14:** Der Kern sucht einen eingegebenen Flughafen-Code nur als ID. Findet er ihn nicht, fragt er vaCentral
  und legt das Ergebnis an. Liefert vaCentral dabei einen Flughafen, der unter seiner ICAO schon in der Datenbank
  steht (z. B. „GL-0012“, Qaqortoq), bricht das Anlegen mit „Duplicate entry“ ab: HTTP 500, etwa beim Freiflug.
- CoreFixes nimmt in diesem Fall den vorhandenen Flughafen (ein gelöschter wird wiederhergestellt). Alle anderen
  Fälle laufen wie im Kern. Betrifft Freiflug, PIREP, Flugimport und Umleitung.

## Free flight/PIREP: airport entered by another code failed with error 500 (v1.12.5, English)

- **Fix 14:** The core looks up an entered airport code only as an ID. If it is not found, it asks vaCentral and
  creates the result. If vaCentral returns an airport that already exists under its ICAO (e.g. "GL-0012",
  Qaqortoq), creating it fails with "Duplicate entry": HTTP 500, for example in the free flight form.
- CoreFixes now uses the existing airport in that case (a soft-deleted one is restored). All other cases behave
  like the core. Applies to free flights, PIREPs, flight import and diversions.

## Buchung gelöscht, Flug noch am Boden: PIREP wird abgebrochen (v1.12.6)

- **Fix 15:** Startet ein Pilot einen Flug im ACARS und löscht danach auf der Webseite die Buchung, ließ der Kern
  den PIREP in Arbeit. Das Flugzeug blieb gesperrt, bis jemand den PIREP von Hand abbrach (GSG 13.11.2026, D-AIUM).
- CoreFixes bricht jetzt beim Löschen einer Buchung den PIREP desselben Piloten auf demselben Flug über
  `PirepService::cancel()` ab, wenn er noch in Arbeit ist und noch nicht abgehoben hat (Status INI, SCH, BST, RDT,
  PBT, OFB, DIR, DIC, GRT, TXI). Alle Listener laufen, das Flugzeug wird frei. Ein Flug ab dem Startlauf (TOF und
  später, auch PSD, EMG, DV) bleibt unangetastet. Auf der Webseite erscheint ein kurzer Hinweis, im Log steht
  immer ein Eintrag.
- Greift bei jeder Löschung am Model (`$bid->delete()`, `BidService::removeBid()`, also auch
  `DELETE /api/user/bids`). Löschungen per Query-Builder (z. B. nach dem Einreichen) und das Aufräumen verwaister
  Buchungen ohne Flug lösen nichts aus.

## Taxi-In: Buchung löschen kostet nicht mehr den Flug (v1.12.7)

- **Fix 15, Nachtrag:** AeroACARS meldet auch das Rollen nach der Landung als TXI. Ein Pilot löschte beim Taxi-In
  nach 954 NM die Buchung, um den nächsten Flug zu planen, und Fix 15 brach den fertigen Flug ab (GSG 11.12.2026).
- Ein PIREP gilt jetzt auch dann als gestartet, wenn eine aufgezeichnete Flugweg-Position schneller als 80 kt oder
  höher als 100 ft über Grund war (Hubschrauber, An-2 und kleine Cessnas fliegen teils langsamer). Rollen bleibt
  weit darunter, Startlauf und Flug nicht. Ein solcher PIREP bleibt beim Löschen der Buchung
  unangetastet, im Log steht ein Eintrag.

## Booking deleted while the flight is still on the ground: the PIREP is cancelled (v1.12.6, English)

- **Fix 15:** If a pilot started a flight in ACARS and then deleted the booking on the website, the core left the
  PIREP in progress. The aircraft stayed blocked until someone cancelled the PIREP by hand (GSG 13.11.2026, D-AIUM).
- CoreFixes now cancels the PIREP of the same pilot on the same flight through `PirepService::cancel()` when a
  booking is deleted, as long as it is in progress and has not taken off (status INI, SCH, BST, RDT, PBT, OFB, DIR,
  DIC, GRT, TXI). All listeners run and the aircraft is released. A flight from the takeoff roll on (TOF and later,
  also PSD, EMG, DV) stays untouched. The website shows a short notice, the log always gets an entry.
- Applies to every model deletion (`$bid->delete()`, `BidService::removeBid()`, so also `DELETE /api/user/bids`).
  Query-builder deletions (e.g. after filing) and the cleanup of orphaned bookings without a flight trigger nothing.

## Taxi-in: deleting the booking no longer costs the flight (v1.12.7, English)

- **Fix 15, follow-up:** AeroACARS also reports taxiing after landing as TXI. A pilot deleted the booking while
  taxiing in after 954 NM to plan the next flight, and Fix 15 cancelled the finished flight (GSG 11.12.2026).
- A PIREP now also counts as started once a recorded flight-path position was faster than 80 kt or higher than
  100 ft above ground (helicopters, the An-2 and small Cessnas partly fly slower). Taxiing stays far below that,
  the takeoff roll and the flight do not. Such a PIREP stays untouched when the booking is
  deleted, the log gets an entry.

## Wetter: hängender Abruf lässt den Wetterkasten nicht mehr leer (v1.14.1)

- **Fix 18:** aviationweather.gov hängt zeitweise einzelne Verbindungen (GSG 11.–13.12.2026: 20× `cURL error 28`
  nach 4 s ohne ein Byte, 1× HTTP 502; sonst antwortet der Dienst in 0,08–0,3 s). Der Kern gab dann `''` zurück,
  METAR oder TAF fehlten im Wetterkasten.
- CoreFixes bindet `App\Contracts\Metar` an `WetterMitRueckfall` (nur wenn `phpvms.metar_lookup` der Kern-Dienst
  AviationWeather ist): zwei Versuche zu je 2 s, wiederholt nur bei Zeitüberschreitung, Verbindungs- oder
  Serverfehler. Ein Abruf dauert damit höchstens so lange wie bisher (4 s).
- Jeder gute Wert wird im Datei-Speicher gemerkt. Scheitern beide Versuche, kommt der letzte gute Wert, solange er
  nicht älter ist als 3 h (METAR) bzw. 6 h (TAF); im Log steht eine Warnung mit dem Alter. Gibt es keinen, bleibt
  es wie bisher leer und `Error reading METAR/TAF` steht im Log. Frische Werte gehen immer vor, die
  Wetter-Ausnahme des Anwendungs-Caches bleibt.

## Weather: a hanging request no longer leaves the weather box empty (v1.14.1, English)

- **Fix 18:** aviationweather.gov sometimes hangs single connections (GSG 11–13 Dec 2026: 20× `cURL error 28`
  after 4 s with zero bytes, 1× HTTP 502; otherwise it answers in 0.08–0.3 s). The core then returned `''` and the
  weather box lost its METAR or TAF.
- CoreFixes binds `App\Contracts\Metar` to `WetterMitRueckfall` (only if `phpvms.metar_lookup` is the core
  AviationWeather service): two attempts of 2 s each, retried only on timeout, connection or server error. A lookup
  takes at most as long as before (4 s).
- Every good value is remembered in the file store. If both attempts fail, the last good value is returned as long
  as it is not older than 3 h (METAR) or 6 h (TAF), with a warning and its age in the log. Without one it stays empty
  as before and `Error reading METAR/TAF` is logged. Fresh values always come first; the application cache's
  weather exception stays.

## Theme-Vorschau: Fehlerseiten, Login und Logout im neuen Theme (v1.15.0)

- **Fix 19:** Thomas sah mitten in der Vorschau einen Fehler 500 im alten Theme. Ursache: `App\Exceptions\Handler::render()`
  ruft für jeden Fehler `SetActiveTheme::setTheme()` und setzt damit das allgemeine Theme. CoreFixes hört auf
  `igaster.laravel-theme.change`; läuft die Anfrage mit der Vorschau, wird sie sofort wiederhergestellt.
- Vor dem Login, nach dem Logout und bei unbekannten Adressen gibt es kein Konto (bei unbekannten Adressen nicht
  einmal eine Sitzung). Darum bekommt ein Vorschau-Konto zusätzlich das Geräte-Cookie `gsg_tv` (1 Jahr, HttpOnly,
  SameSite=Lax), signiert mit `app.key` (Theme|Ablauf|HMAC). Eine globale Zwischenschicht (`ThemeVorschauGeraet`)
  wertet es aus. Gefälschte, abgelaufene oder für ein anderes Theme ausgestellte Cookies wirken nicht.
- `?vorschau=aus` löscht das Cookie. Ohne `GSG_THEME_VORSCHAU` und auf Admin-, API-, Importer-, Install- und
  Update-Wegen tut beides nichts.

## Theme preview: error pages, login and logout in the new theme (v1.15.0, English)

- **Fix 19:** During the preview an HTTP 500 appeared in the old theme. Cause: `App\Exceptions\Handler::render()`
  calls `SetActiveTheme::setTheme()` for every error and so restores the general theme. CoreFixes listens to
  `igaster.laravel-theme.change` and re-applies the preview when the request runs with it.
- Before login, after logout and on unknown URLs there is no account (on unknown URLs not even a session). A preview
  account therefore also gets the device cookie `gsg_tv` (1 year, HttpOnly, SameSite=Lax), signed with `app.key`
  (theme|expiry|HMAC), evaluated by the global middleware `ThemeVorschauGeraet`. Forged, expired or other-theme
  cookies have no effect.
- `?vorschau=aus` deletes the cookie. Without `GSG_THEME_VORSCHAU` and on admin, API, importer, install and update
  paths neither does anything.

## Profilbild hochladen ohne HTTP 500 (v1.15.1)

- **Fix 20:** phpVMS verlangt `intervention/image:^3`, `ProfileController::update()` ruft aber noch die Befehle von
  Version 2 auf (`Intervention\Image\Facades\Image::canvas/make`). Jedes Profilbild endete mit
  `Class "Intervention\Image\Facades\Image" not found` (GSG Live 13.12.2026).
- `ProfileControllerFix` nimmt ein gültiges jpg/png aus der Anfrage, lässt den Kern das übrige Profil speichern und
  verarbeitet das Bild nur, wenn der Kern gespeichert hat: Intervention 3, auf die eingestellte Größe zugeschnitten
  (`phpvms.avatar`, 200×200), gleicher Pfad wie im Kern (`uploads/avatars/<ident>.<endung>`). Endung aus dem erkannten Inhalt (nie
  aus dem Dateinamen), Schreiben über Zwischendatei und Umbenennen, das alte Bild wird erst danach gelöscht; scheitert
  etwas, landet der Pilot mit Fehlermeldung im Formular und das alte Bild bleibt. Andere Dateien weist
  die Kernprüfung wie bisher ab. Ist noch Version 2 installiert, bleibt alles beim Kern.

## Profile picture upload without HTTP 500 (v1.15.1, English)

- **Fix 20:** phpVMS requires `intervention/image:^3` but `ProfileController::update()` still uses the version 2 API,
  so every avatar upload failed with `Class "Intervention\Image\Facades\Image" not found`.
- `ProfileControllerFix` takes a valid jpg/png out of the request, lets the core save the rest of the profile and only
  then processes the image with Intervention 3 (cropped to `phpvms.avatar`, 200×200, same path as the core). Other
  files are rejected by the core validation as before. With version 2 installed the core handles everything.

## Profilbild im Hub-Adminbereich (v1.15.2)

- **Fix 21:** CHHubManager (`/admin/chhubmanager/users/{id}/edit`) rief dieselbe alte Bild-Schnittstelle auf und endete
  beim Hochladen mit HTTP 500. `HubUserControllerFix` geht denselben Weg wie Fix 20; der gemeinsame Teil liegt in
  `Services/ProfilBild.php`. Ohne CHHubManager oder mit Intervention Image 2 ändert sich nichts.

## Profile picture in the hub admin area (v1.15.2, English)

- **Fix 21:** CHHubManager (`/admin/chhubmanager/users/{id}/edit`) used the same outdated image API, so uploading a picture
  failed with HTTP 500. `HubUserControllerFix` works like Fix 20; the shared part lives in `Services/ProfilBild.php`.
  Without CHHubManager, or with Intervention Image 2, nothing changes.

## Deutsch ohne Sprachwunsch (v1.16.0)

- **Fix 22:** Googlebot schickt kein `Accept-Language`. Der Kern nimmt dann die erste Sprache aus `config/languages.php`
  (Englisch), und Google kannte die Seite nur englisch. `DeutschOhneSprachwunsch` setzt in diesem Fall Deutsch.
  Browser mit Sprachangabe und das Cookie `lang` bleiben unberührt.

## German without a language preference (v1.16.0, English)

- **Fix 22:** Googlebot sends no `Accept-Language`, so the core fell back to the first language in
  `config/languages.php` (English). `DeutschOhneSprachwunsch` serves German in that case. Browsers that state a
  language and the `lang` cookie are unaffected.

## Schnelle Tabellenprüfung (v1.17.0)

- **Fix 23:** `Schema::hasTable()` fragt in Laravel 10 alle Tabellen samt Größe ab und sucht in PHP (GSG: ~10 ms je
  Aufruf, rund ein Dutzend Aufrufe je Seite aus verschiedenen Modulen). `Support/SchnelleTabellenpruefung` fragt nur
  nach der einen Tabelle. Nichts wird zwischengespeichert. Vergleich mit dem Kern: `tests/tabellenpruefung.php`.

## Fast table check (v1.17.0, English)

- **Fix 23:** In Laravel 10 `Schema::hasTable()` lists every table with its size and searches in PHP (GSG: ~10 ms per
  call, about a dozen calls per page from various modules). `Support/SchnelleTabellenpruefung` asks for that one table
  only. Nothing is cached. Comparison against the core: `tests/tabellenpruefung.php`.

## Seitenadressen bleiben stehen (v1.18.0)

- **Fix 24:** Der Kern bildet die Adresse einer Seite (`/page/…`) bei jedem Speichern neu aus dem Namen. Wer „Datenschutz /
  Impressum“ im Admin speicherte, machte `/page/impressum` zu 404. `PageAdresseObserver` behält die vorhandene Adresse,
  auch beim Umbenennen. Neue Seiten bekommen ihre Adresse wie bisher aus dem Namen.

## Page addresses stay put (v1.18.0, English)

- **Fix 24:** The core rebuilds a page address (`/page/…`) from its name on every save, so saving a page whose address
  differs from its name broke the old link. `PageAdresseObserver` keeps the existing address, also when renaming. New
  pages still get their address from the name.

## Routen-Cache ohne Lücke, E-Mail-Bestätigung für Gäste (v1.19.0)

- **Fix 25:** Laravels `route:cache` löscht die alte Datei, bevor die neue gebaut ist. Anfragen in dieser Zeit endeten mit
  500/503, auch Positionsmeldungen von AeroACARS. Jetzt bleibt die alte Datei liegen und wird am Ende in einem Schritt
  ersetzt. Scheitert der Bau, gilt sie weiter. `route:clear` allein reißt die Lücke nach wie vor.
- **Fix 26:** `/email/verify` und `/email/resend` ohne Anmeldung führen zur Anmeldung statt zu HTTP 500.

## Route cache without a gap, email verification for guests (v1.19.0, English)

- **Fix 25:** Laravel's `route:cache` deletes the old file before the new one is built, so requests in between failed with
  500/503, including AeroACARS position reports. The old file now stays until it is replaced in one step. If the build
  fails, it remains valid. Running `route:clear` on its own still opens the gap.
- **Fix 26:** `/email/verify` and `/email/resend` send guests to the login page instead of HTTP 500.

## Discord ohne Boarding und Pushback (v1.20.0)

- **Fix 27:** Der Kern hat für alle Flugstatus-Meldungen an Discord nur einen Schalter. Boarding und Pushback werden jetzt
  nicht mehr gesendet. Start, Landung, Umleitung und Storno laufen weiter.

## Discord without boarding and pushback (v1.20.0, English)

- **Fix 27:** The core has a single switch for all flight status messages to Discord. Boarding and pushback are no longer
  sent. Takeoff, landing, diversion and cancellation still are.

## Netzwerk nur bei echtem Treffer (v1.21.0)

- **Fix 28:** DisposableBasic schrieb ins PIREP-Feld „Network Online“ das eingestellte Netz statt des Prüfergebnisses.
  Jeder Pilot mit VATSIM-ID stand so während des Flugs auf „VATSIM“, auch wenn er offline flog, und ein Statuswechsel
  nach der Abgabe machte ein korrektes OFFLINE wieder zu „VATSIM“. Jetzt steht dort das Netz, in dem der Pilot bei einer
  Prüfung tatsächlich gesehen wurde, sonst OFFLINE. Einmal gesehen bleibt es für den Flug stehen.

## Network only on a real match (v1.21.0, English)

- **Fix 28:** DisposableBasic wrote the configured network into the PIREP field "Network Online" instead of the check
  result. Every pilot with a VATSIM ID showed "VATSIM" during the flight even when flying offline, and a status change
  after filing turned a correct OFFLINE back into "VATSIM". The field now shows the network the pilot was actually seen
  on during a check, otherwise OFFLINE. Once seen, it stays for that flight.

## Planstrecke aus dem OFP (v1.22.0)

- **Fix 29:** ACARS-Clients legen den PIREP mit der Distanz aus dem Flugplan an, also der Luftlinie. Bei Routen mit
  großem Umweg war die Planstrecke damit viel zu kurz (FIN62 Tokio–Helsinki über den Pol: 4.225 nm statt 6.277 nm),
  und geflogene Strecke und Fortschritt liefen über den Plan hinaus. Hängt am PIREP ein SimBrief-OFP mit demselben
  Abflug und Ziel, gilt jetzt die Routenlänge aus dem OFP. Das wirkt für laufende und eingereichte PIREPs, unabhängig vom
  ACARS-Client. Angenommene PIREPs bleiben unverändert.

## Planned distance from the OFP (v1.22.0, English)

- **Fix 29:** ACARS clients create the PIREP with the distance from the schedule, which is the great circle. On routes
  with a large detour the planned distance was far too short (FIN62 Tokyo–Helsinki over the pole: 4,225 nm instead of
  6,277 nm), and the flown distance and progress ran past the plan. If a SimBrief OFP with the same departure and
  arrival is attached to the PIREP, the route length from the OFP now applies. This works for flights in progress and
  filed PIREPs, whatever the ACARS client. Accepted PIREPs are left unchanged.

## Startsperre in der Wartung, späte Annahme (v1.23.0)

- **Fix 30:** Mit einer Maschine in Wartung lässt sich kein Flug mehr beginnen, auch nicht mit einem schon
  vorhandenen Flugplan oder einer Buchung. Der Core prüft beim Start nur, ob die Maschine geparkt ist. Der Pilot liest im
  ACARS-Client das Kennzeichen und das Ende der Wartung. Laufende Flüge, Überführungen zur Werft und nachträglich
  eingetragene PIREPs sind nicht betroffen.
- **Fix 31:** Wird ein PIREP erst angenommen, nachdem schon ein späterer Flug zählt, bleiben Standort, Landezeit und
  Sprit der Maschine sowie Standort und letzter PIREP des Piloten stehen. Bisher sprang beides auf das Ziel des älteren
  Fluges zurück. Flugzeit und Flugzahl zählen wie immer.

## Start lock during maintenance, late acceptance (v1.23.0, English)

- **Fix 30:** A flight can no longer be started with an aircraft in maintenance, not even with an existing flight plan
  or bid. The core only checks whether the aircraft is parked. The ACARS client shows the registration and the end of
  the maintenance. Flights in progress, ferry flights to the maintenance base and PIREPs entered afterwards are not
  affected.
- **Fix 31:** If a PIREP is accepted after a later flight has already been counted, the aircraft keeps its location,
  landing time and fuel, and the pilot keeps location and last PIREP. Until now both jumped back to the destination of
  the older flight. Flight time and flight count are credited as always.
