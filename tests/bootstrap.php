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

use Glpi\Kernel\Kernel;

// In GLPI 11, GLPI_ROOT is defined by the core's own autoload — it can't be
// predefined here.
$glpi_root = dirname(__DIR__, 3);

define('GLPI_LOG_DIR', __DIR__ . '/files/_logs');
define('GLPI_LOG_LVL', 'DEBUG');

// TU_USER is deliberately not defined: if set, GLPI 11 skips
// config/local_define.php and tests would run against a different config
// than the webserver the functional tests hit.

require $glpi_root . '/vendor/autoload.php';

// inc/includes.php no longer bootstraps anything in GLPI 11 — the kernel has
// to be booted explicitly, same as bin/console does.
// PHPUnit includes this file from inside a function: without "global", $kernel
// would stay local and core code that looks it up as a global (isAPI(),
// User::update()) would fail.
global $kernel;
$kernel = new Kernel();
$kernel->boot();

if (!Plugin::isPluginActive("grafana")) {
    throw new RuntimeException("Plugin grafana is not active in the test database");
}
