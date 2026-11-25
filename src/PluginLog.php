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

use Toolbox;

/**
 * Thin wrapper around Toolbox::logInFile(), splitting normal operational
 * events from failures into two separate files — same convention GLPI core
 * itself uses (eg. 'mailgate' vs 'mail-error'): one file to see what the
 * plugin is doing day to day (accounts provisioned, dashboards synced,
 * cron runs), a separate one to grep for just the failures, instead of
 * digging through php-errors.log for an unrelated stack trace.
 *
 * Both respect GLPI's own "Enable logs in files" setting, same as every
 * other file log in the instance — not forced on.
 */
class PluginLog
{
    public static function info(string $message): void
    {
        Toolbox::logInFile('grafana', $message . "\n");
    }

    public static function error(string $message): void
    {
        Toolbox::logInFile('grafana-errors', $message . "\n");
    }
}
