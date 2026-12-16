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

use GlpiPlugin\Grafana\Config;
use Config as GlpiConfig;

include('../../../inc/includes.php');

Session::checkRight('config', READ);

Html::header(
    Config::getMenuName(),
    $_SERVER['PHP_SELF'],
    'config',
    // Menu entry key registered via MENU_TOADD (Html lowercases it) — 'config'
    // would highlight core's own "General" entry instead.
    Config::class,
    'grafana_config',
);

Config::showForConfig(new GlpiConfig());

Html::footer();
