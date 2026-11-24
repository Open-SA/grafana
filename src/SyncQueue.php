<?php

/**
 * -------------------------------------------------------------------------
 * Grafana plugin for GLPI
 * -------------------------------------------------------------------------
 *
 * LICENSE
 *
 * This file is part of Grafana.
 *
 * Grafana is free software; you can redistribute it and/or modify
 * it under the terms of the GNU General Public License as published by
 * the Free Software Foundation; either version 2 of the License, or
 * (at your option) any later version.
 *
 * Grafana is distributed in the hope that it will be useful,
 * but WITHOUT ANY WARRANTY; without even the implied warranty of
 * MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE.  See the
 * GNU General Public License for more details.
 *
 * You should have received a copy of the GNU General Public License
 * along with Grafana. If not, see <http://www.gnu.org/licenses/>.
 * -------------------------------------------------------------------------
 * @copyright Copyright (C) 2025 by Grafana plugin team.
 * @license   GPLv2 https://www.gnu.org/licenses/gpl-2.0.html
 * @link      https://github.com/Open-Sa/grafana
 * -------------------------------------------------------------------------
 */

namespace GlpiPlugin\Grafana;

use Config as GlpiConfig;

/**
 * Tracks whether a GLPI-side membership change (Profile_User/Group_User,
 * which also covers entity scoping — see PermissionSync::usersInEntity())
 * happened since the last full permission resync, for the cron to drain
 * asynchronously (see piece 7).
 *
 * Deliberately just a flag, not a per-dashboard/per-user queue: hooks must
 * stay cheap (a mass action can touch hundreds of rows in one request), and
 * a full resync is itself cheap (one Grafana API call per dashboard with
 * grants, see the per-dashboard timing already measured for the migration
 * step) — there is no real need for finer-grained targeting.
 */
class SyncQueue
{
    private const CONFIG_KEY = 'sync_pending_since';

    /**
     * Called from the Profile_User/Group_User hooks. Never pushes to
     * Grafana itself — only the cron (piece 7) does that, so a burst of
     * calls within one mass action stays cheap (a local config write each,
     * no network call to Grafana). Always overwrites the timestamp, even if
     * already dirty: this is what lets the cron tell apart "nothing changed
     * since I started" from "something changed again while I was running" —
     * see markedSince().
     */
    public static function markDirty(): void
    {
        GlpiConfig::setConfigurationValues('plugin:grafana', [
            self::CONFIG_KEY => (string) time(),
        ]);
    }

    public static function isDirty(): bool
    {
        return self::markedSince() !== null;
    }

    /**
     * @return int|null unix timestamp of the last markDirty() call, or null
     *                   if nothing is pending
     */
    public static function markedSince(): ?int
    {
        $value = Config::getConfig()[self::CONFIG_KEY] ?? '';

        return $value !== '' ? (int) $value : null;
    }

    /**
     * Clear the flag. Only safe to call once a full resync covering
     * everything marked dirty before it started has actually finished (see
     * piece 7) — clearing it any earlier could drop a change that happened
     * mid-run.
     */
    public static function clear(): void
    {
        GlpiConfig::setConfigurationValues('plugin:grafana', [
            self::CONFIG_KEY => '',
        ]);
    }
}
