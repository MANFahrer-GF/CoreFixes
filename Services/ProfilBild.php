<?php

declare(strict_types=1);

namespace Modules\CoreFixes\Services;

use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;

/**
 * Profilbild mit der Version-3-Schnittstelle von Intervention Image speichern. Gemeinsam für
 * das eigene Profil (Fix 20) und den Hub-Adminbereich (Fix 21).
 */
final class ProfilBild
{
    /** Nur nötig, wenn Intervention 3 installiert ist (keine v2-Fassade, aber ImageManager::read). */
    public static function brauchtFix(): bool
    {
        return !class_exists('Intervention\\Image\\Facades\\Image')
            && class_exists('Intervention\\Image\\ImageManager')
            && method_exists('Intervention\\Image\\ImageManager', 'read');
    }

    /**
     * Laravel merkt sich umgewandelte Dateien (Request::$convertedFiles); ohne Leeren sähe
     * der alte Code das Bild weiter über hasFile()/all().
     */
    public static function ausAnfrageNehmen(Request $request): void
    {
        $request->files->remove('avatar');
        (function (): void { $this->convertedFiles = null; })->call($request);
    }

    /** false = nicht gespeichert, das bisherige Bild ist unangetastet (Grund steht im Log). */
    public static function speichern(User $user, UploadedFile $datei): bool
    {
        $w = (int) config('phpvms.avatar.width', 200);
        $h = (int) config('phpvms.avatar.height', 200);
        // Endung aus dem erkannten Inhalt, nie aus dem Dateinamen des Browsers (sonst landet z.B.
        // „bild.php“ als .php im öffentlichen Ordner); Kennung nur aus sicheren Zeichen.
        $endung = ['jpg' => 'jpg', 'jpeg' => 'jpg', 'png' => 'png'][strtolower((string) $datei->guessExtension())] ?? null;
        $kennung = preg_replace('/[^A-Za-z0-9_-]/', '', (string) $user->ident);
        if ($endung === null || $kennung === '') {
            return false;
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
            if ((string) $alt !== '' && $alt !== 'avatars/'.$name && !str_contains($alt, '..')) {
                Storage::disk(config('filesystems.public_files', 'public'))->delete($alt);
            }
            Log::info('[CoreFixes] Profilbild gespeichert: '.$user->ident);
        } catch (\Throwable $e) {
            Log::warning('[CoreFixes] Profilbild nicht gespeichert ('.$user->ident.'): '.$e->getMessage());

            return false;
        }

        return true;
    }
}
