<?php

declare(strict_types=1);

namespace Modules\CoreFixes\Http\Controllers;

use App\Http\Controllers\Frontend\ProfileController;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\Validator;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * CORE-FIX 7 — oeffentliche Profilpfade antworten mit 404 statt 500.
 *
 * `profile/{id}`, `users/{id}` und `pilots/{id}` zeigen alle auf
 * `ProfileController@show(int $id)`. Kommt dort Text an — praktisch immer
 * ein Schwachstellen-Scanner, im Log 3–4 mal taeglich ueber Wochen —, wirft
 * PHP einen TypeError, der Besucher bekommt HTTP 500 und im Protokoll steht
 * ein Fehler. Richtig ist 404: dieses Profil gibt es nicht.
 *
 * Zwei Wege wurden am 01.09.2026 auf Live ausprobiert und verworfen:
 *
 *   1. `->where('id', '[0-9]+')` auf den drei Routen. Kann hier aus zwei
 *      unabhaengigen Gruenden nicht wirken: `boot()` eines Modul-Providers
 *      laeuft, BEVOR die Routen registriert sind (`getByName()` liefert
 *      null, die Schleife laeuft lautlos ins Leere), und diese Installation
 *      faehrt `route:cache` — die `CompiledRouteCollection` matcht ueber
 *      einen vorkompilierten Matcher, den eine nachtraeglich gesetzte
 *      Einschraenkung nicht mehr erreicht.
 *
 *   2. `show($id)` ohne Parametertyp ueberschreiben. PHP lehnt das ab:
 *      "Declaration of ...::show($id) must be compatible with
 *      ProfileController::show(int $id)" — ein FATAL beim Laden der Klasse,
 *      der JEDE Seite mitnimmt (auf Live passiert, 90 Sekunden lang).
 *
 * Deshalb `callAction()`: Laravel ruft jede Controller-Methode ueber diesen
 * einen Einstieg auf. Seine Signatur ist die von `Illuminate\Routing\Controller`
 * und bleibt unveraendert — geprueft wird VOR dem Aufruf von `show()`, also
 * bevor PHP den `int`-Typ durchsetzen kann.
 */
final class ProfileControllerFix extends ProfileController
{
    /**
     * @param  array<string, mixed>  $parameters
     */
    public function callAction($method, $parameters)
    {
        if ($method === 'show') {
            $id = reset($parameters);

            // Nur Ziffern sind eine Nutzer-ID. Alles andere ist kein Profil,
            // das es je gab — und keine 500 wert.
            if (!is_int($id) && !(is_string($id) && preg_match('/^[0-9]+$/', $id) === 1)) {
                throw new NotFoundHttpException();
            }

            $parameters = [(int) $id];
        }

        if ($method === 'update' && self::brauchtBildFix()) {
            return $this->updateMitAvatar($parameters);
        }

        return parent::callAction($method, $parameters);
    }

    /**
     * Fix 20 (13.12.2026): Profilbild hochladen gab HTTP 500.
     *
     * phpVMS verlangt in composer.json `intervention/image:^3`, der Kern-Code in
     * `ProfileController::update()` ruft aber die Befehle der Version 2 auf
     * (`Intervention\Image\Facades\Image::canvas/make`). Die Fassade gibt es in 3
     * nicht mehr: `Class "Intervention\Image\Facades\Image" not found` (GSG Live,
     * 13.12.2026, Pilot 15). Damit scheiterte jedes Profilbild.
     *
     * Ablauf: Die Bilddatei wird aus der Anfrage genommen, der Kern speichert den Rest
     * des Profils wie bisher (eigene Prüfung, Felder, E-Mail). Nur wenn das ohne
     * Fehlermeldung klappt, rechnen wir das Bild mit der Version-3-Schnittstelle auf
     * die eingestellte Größe (zugeschnitten, mittig) und tragen es ein: gleicher
     * Dateiname und Ordner wie im Kern (`uploads/avatars/<ident>.<endung>`).
     * Ist das Bild kein jpg/png, bleibt es in der Anfrage und die Kernprüfung meldet
     * den Fehler wie immer.
     */
    private function updateMitAvatar(array $parameters)
    {
        $request = request();
        $datei = $request->file('avatar');
        if (!$datei instanceof UploadedFile
            || Validator::make(['avatar' => $datei], ['avatar' => 'mimes:jpeg,png,jpg'])->fails()) {
            return parent::callAction('update', $parameters);
        }
        $request->files->remove('avatar');
        // Laravel merkt sich umgewandelte Dateien (Request::$convertedFiles); ohne Leeren sähe
        // der Kern das Bild weiter über hasFile()/all() und liefe in den alten Code.
        (function (): void { $this->convertedFiles = null; })->call($request);

        $antwort = parent::callAction('update', $parameters);

        // Nur wenn der Kern gespeichert hat (er leitet dann zur Profilseite, sonst zurück
        // zum Formular mit Fehlern), wird das Bild verarbeitet.
        if (!$antwort instanceof \Illuminate\Http\RedirectResponse
            || rtrim($antwort->getTargetUrl(), '/') !== rtrim(route('frontend.profile.index'), '/')) {
            return $antwort;
        }

        $user = Auth::user()?->fresh();
        if ($user === null) {
            return $antwort;
        }
        $w = (int) config('phpvms.avatar.width', 200);
        $h = (int) config('phpvms.avatar.height', 200);
        // Endung aus dem erkannten Inhalt, nie aus dem Dateinamen des Browsers (sonst landet z.B.
        // „bild.php“ als .php im öffentlichen Ordner); Kennung nur aus sicheren Zeichen.
        $endung = ['jpg' => 'jpg', 'jpeg' => 'jpg', 'png' => 'png'][strtolower((string) $datei->guessExtension())] ?? null;
        $kennung = preg_replace('/[^A-Za-z0-9_-]/', '', (string) $user->ident);
        if ($endung === null || $kennung === '') {
            return $this->bildFehler($user->id);
        }
        $name = $kennung.'.'.$endung;
        try {
            $manager = new \Intervention\Image\ImageManager(
                extension_loaded('imagick') ? new \Intervention\Image\Drivers\Imagick\Driver() : new \Intervention\Image\Drivers\Gd\Driver()
            );
            $ordner = public_path('uploads/avatars');
            if (!is_dir($ordner)) {
                @mkdir($ordner, 0775, true);
            }
            // Erst lesen, zuschneiden und in eine Zwischendatei im Zielordner schreiben, dann
            // umbenennen (atomar), dann eintragen; erst danach ein altes Bild mit anderem Namen
            // löschen. Scheitert ein Schritt, bleibt das bisherige Bild unangetastet.
            $daten = (string) $manager->read($datei->getRealPath())->cover($w, $h)->encodeByExtension($endung);
            $zwischen = $ordner.'/.'.$name.'.'.bin2hex(random_bytes(4)).'.tmp';
            if (@file_put_contents($zwischen, $daten) === false || !@rename($zwischen, $ordner.'/'.$name)) {
                @unlink($zwischen);
                throw new \RuntimeException('Bild konnte nicht in '.$ordner.' geschrieben werden');
            }
            $alt = $user->getRawOriginal('avatar');
            $user->avatar = 'avatars/'.$name;
            $user->save();
            // Avatare liegen auf dem öffentlichen Datenträger (public/uploads), nicht auf „local“.
            if ($alt !== null && $alt !== 'avatars/'.$name && !str_contains($alt, '..')) {
                Storage::disk(config('filesystems.public_files', 'public'))->delete($alt);
            }
            Log::info('[CoreFixes] Profilbild gespeichert: '.$user->ident);
        } catch (\Throwable $e) {
            Log::warning('[CoreFixes] Profilbild nicht gespeichert ('.$user->ident.'): '.$e->getMessage());

            return $this->bildFehler($user->id);
        }

        return $antwort;
    }

    /**
     * Bild ging nicht: zurück ins Formular mit Fehlermeldung am Bildfeld. Die Erfolgsmeldung,
     * die der Kern schon gesetzt hat, wird entfernt (übrige Profildaten sind gespeichert).
     */
    private function bildFehler(int $id)
    {
        session()->forget('flash_notification');

        return redirect(route('frontend.profile.edit', $id))->withErrors([
            'avatar' => app()->getLocale() === 'de'
                ? 'Deine Angaben sind gespeichert, aber das Bild konnte nicht verarbeitet werden. Bitte ein anderes jpg- oder png-Bild versuchen.'
                : 'Your details were saved, but the image could not be processed. Please try another jpg or png image.',
        ]);
    }

    /** Nur nötig, wenn Intervention 3 installiert ist (keine v2-Fassade, aber ImageManager::read). */
    private static function brauchtBildFix(): bool
    {
        return !class_exists('Intervention\\Image\\Facades\\Image')
            && class_exists('Intervention\\Image\\ImageManager')
            && method_exists('Intervention\\Image\\ImageManager', 'read');
    }
}
