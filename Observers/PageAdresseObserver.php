<?php

declare(strict_types=1);

namespace Modules\CoreFixes\Observers;

use App\Models\Page;

/**
 * CORE-FIX 24 — die Adresse einer Seite bleibt beim Speichern stehen.
 *
 * Der Kern (`App\Models\Observers\Sluggable`) bildet `slug` bei JEDEM Speichern
 * neu aus dem Namen. Auf GSG heisst eine Seite „Datenschutz / Impressum“, ihre
 * Adresse aber `impressum`: einmal im Admin gespeichert, und `/page/impressum`
 * war 404 (16.12.2026).
 *
 * Neue Seiten bekommen ihre Adresse weiter vom Kern (`creating`). Muss NACH dem
 * Kern-Observer haengen, siehe `CoreFixesServiceProvider::seitenAdressenHalten()`.
 */
final class PageAdresseObserver
{
    public function updating(Page $page): void
    {
        $bisher = (string) $page->getOriginal('slug');

        if ($bisher !== '') {
            $page->slug = $bisher;
        }
    }
}
