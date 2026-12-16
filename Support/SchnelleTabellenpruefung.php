<?php

declare(strict_types=1);

namespace Modules\CoreFixes\Support;

use Illuminate\Database\Schema\MySqlBuilder;

/**
 * Fix 23: `Schema::hasTable()` fragt in Laravel 10 nach ALLEN Tabellen samt Größe und sucht dann
 * in PHP (auf GSG ~10 ms je Aufruf). Mehrere Module prüfen so bei jedem Seitenaufruf, ob ihre
 * Tabellen da sind, zusammen rund 100 ms. Hier wird nur nach der einen Tabelle gefragt, wie es
 * neuere Laravel-Fassungen selbst tun. Nichts wird gemerkt, die Antwort ist immer aktuell.
 */
final class SchnelleTabellenpruefung extends MySqlBuilder
{
    public function hasTable($table): bool
    {
        return $this->connection->selectFromWriteConnection(
            "select 1 from information_schema.tables where table_schema = ? and table_name = ? and table_type in ('BASE TABLE', 'SYSTEM VERSIONED') limit 1",
            [$this->connection->getDatabaseName(), $this->connection->getTablePrefix().$table]
        ) !== [];
    }
}
