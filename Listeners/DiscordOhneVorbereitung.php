<?php

declare(strict_types=1);

namespace Modules\CoreFixes\Listeners;

use App\Models\Enums\PirepStatus;
use App\Models\Pirep;
use App\Notifications\Messages\Broadcast\PirepStatusChanged;
use Illuminate\Notifications\Events\NotificationSending;

/**
 * Fix 27: Boarding und Pushback nicht mehr nach Discord (Thomas 17.12.2026).
 *
 * Der Kern kennt fuer alle Statusmeldungen nur EINEN Schalter
 * (`notifications.discord_pirep_status`). Wer ihn ausschaltet, verliert auch
 * Start, Umleitung und Storno. `false` bricht den Versand ab, `null` laesst
 * ihn und alle weiteren Listener laufen.
 */
final class DiscordOhneVorbereitung
{
    public function handle(NotificationSending $event): ?bool
    {
        if (!$event->notification instanceof PirepStatusChanged || !$event->notifiable instanceof Pirep) {
            return null;
        }

        return in_array($event->notifiable->status, [PirepStatus::BOARDING, PirepStatus::PUSHBACK_TOW], true)
            ? false
            : null;
    }
}
