<?php

declare(strict_types=1);

namespace Modules\CoreFixes\Http\Controllers;

use App\Models\User;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Validator;
use Modules\CHHubManager\Http\Controllers\Admin\UserController;
use Modules\CoreFixes\Services\ProfilBild;

/**
 * Fix 21 (15.12.2026): Profilbild im Hub-Adminbereich (CHHubManager) gab HTTP 500.
 *
 * Dieselbe Ursache wie Fix 20: Das Modul ruft die Fassade von Intervention Image 2 auf, installiert
 * ist 3; sein `catch (\Exception)` fängt die fehlende Klasse nicht. Ablauf wie dort: Bild aus der
 * Anfrage nehmen, das Modul speichert den Rest, danach das Bild. Ein ungültiges Bild bleibt in der
 * Anfrage und wird vom Modul abgelehnt.
 */
final class HubUserControllerFix extends UserController
{
    /**
     * @param  array<string, mixed>  $parameters
     */
    public function callAction($method, $parameters)
    {
        // Das Modul bekommt die Anfrage als Parameter (UpdateUserRequest), nicht über request().
        $request = Arr::first($parameters, static fn ($p) => $p instanceof Request);
        $datei = $request?->file('avatar');
        if ($method !== 'update' || !ProfilBild::brauchtFix() || !$datei instanceof UploadedFile
            || Validator::make(['avatar' => $datei], ['avatar' => 'mimes:jpeg,png,jpg|max:2048'])->fails()) {
            return parent::callAction($method, $parameters);
        }
        ProfilBild::ausAnfrageNehmen($request);
        $antwort = parent::callAction($method, $parameters);

        $id = (int) Arr::first($parameters, static fn ($p) => is_numeric($p));
        $user = User::find($id);
        if ($user === null || !$antwort instanceof RedirectResponse
            || rtrim($antwort->getTargetUrl(), '/') !== rtrim(route('admin.chhubmanager.users.index'), '/')) {
            return $antwort;
        }
        if (!ProfilBild::speichern($user, $datei)) {
            session()->forget('flash_notification');

            return redirect(route('admin.chhubmanager.users.edit', [$id]))->withErrors([
                'avatar' => app()->getLocale() === 'de'
                    ? 'Die Angaben sind gespeichert, aber das Bild konnte nicht verarbeitet werden. Bitte ein anderes jpg- oder png-Bild versuchen.'
                    : 'The details were saved, but the image could not be processed. Please try another jpg or png image.',
            ]);
        }

        return $antwort;
    }
}
