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
 * @copyright Copyright (C) 2018-2023 by Metabase plugin team.
 * @license   GPLv2 https://www.gnu.org/licenses/gpl-2.0.html
 * @link      https://github.com/Open-Sa/grafana
 * @link      https://github.com/pluginsGLPI/metabase
 * -------------------------------------------------------------------------
 */

use GlpiPlugin\Grafana\Config;
use GlpiPlugin\Grafana\Dashboard;
use GlpiPlugin\Grafana\DashboardRight;
use GlpiPlugin\Grafana\NetworkAccess;
use GlpiPlugin\Grafana\SyncQueue;
use Glpi\Config\ProxyExclusion;
use Glpi\Config\ProxyExclusions;
use Glpi\Http\Firewall;
use Glpi\Http\SessionManager;
use Glpi\Plugin\Hooks;

require_once __DIR__ . '/src/Config.php';

define('PLUGIN_GRAFANA_VERSION', '1.2.0');

// Minimal GLPI version, inclusive
define('PLUGIN_GRAFANA_MIN_GLPI', '12.0.0');
// Maximum GLPI version, exclusive
define('PLUGIN_GRAFANA_MAX_GLPI', '12.0.99');

if (!defined('PLUGINGRAFANA_DIR')) {
    define('PLUGINGRAFANA_DIR', __DIR__);
}

/**
 * Boot del plugin. GLPI 11 lo llama antes de abrir la sesión, a diferencia de
 * plugin_init_grafana(), que corre después.
 *
 * @return void
 */
function plugin_grafana_boot()
{
    // jwks.php lo consume Grafana para validar los JWT, no un usuario de GLPI logueado.
    Firewall::addPluginStrategyForLegacyScripts('grafana', '#^/front/jwks.php$#', Firewall::STRATEGY_NO_CHECK);

    // Stateless: no abre sesión PHP. Tiene que registrarse acá y no en
    // plugin_init_grafana() porque la sesión se abre entre el boot y el init de los
    // plugins; registrarlo en el init haría que cada fetch de las JWKS por parte de
    // Grafana abra una sesión igual.
    SessionManager::registerPluginStatelessPath('grafana', '#^/front/jwks\.php$#');

    // auth_check.php: subrequest interna de auth_request (nginx) / mod_auth_request
    // (apache) para el modo proxy (README). A diferencia de jwks.php, acá SÍ hace
    // falta que la sesión de GLPI se abra normalmente (lee la cookie para decidir
    // identidad) — solo se desactiva el chequeo de auth propio de GLPI, que
    // redirigiría (302) a un usuario sin sesión en vez de devolver un 401 limpio,
    // y auth_request de nginx trata cualquier código que no sea 2xx/401/403 como
    // un error, no como "no autenticado".
    Firewall::addPluginStrategyForLegacyScripts('grafana', '#^/front/auth_check\.php$#', Firewall::STRATEGY_NO_CHECK);
}

/**
 * Init hooks of the plugin.
 * REQUIRED
 *
 * @return void
 */
function plugin_init_grafana()
{
    /**
     * @var array $PLUGIN_HOOKS
     * @var array $CFG_GLPI
     */
    global $PLUGIN_HOOKS, $CFG_GLPI;

    $PLUGIN_HOOKS['secured_configs']['grafana'] = ['password', 'private_key', 'proxy_secret'];

    if (!Plugin::isPluginActive('grafana')) {
        return;
    }

    // Offered in Setup > General > System > "Proxy exclusions": an internal
    // Grafana usually can't be reached through GLPI's outbound proxy.
    if (($CFG_GLPI['possible_proxy_exclusions'] ?? null) instanceof ProxyExclusions) {
        $CFG_GLPI['possible_proxy_exclusions']->addExclusion(new ProxyExclusion(
            NetworkAccess::CONTEXT,
            'Grafana',
            __('calls to the Grafana API (dashboards, permissions, diagnostics)', 'grafana'),
        ));
    }

    // Registered unconditionally here — no Session::getLoginUserID() guard
    // like the UI-only hooks below — because a Profile_User/Group_User
    // change made without an interactive session (REST API, console, an SSO
    // sync job) must still mark the sync queue dirty, or per_user mode's
    // Grafana permissions would silently drift without anyone noticing.
    // Profile_User also covers entity scoping: a user's entity for rights
    // purposes lives on its entities_id column, there is no separate field.
    foreach (['Profile_User', 'Group_User'] as $itemtype) {
        $PLUGIN_HOOKS[Hooks::ITEM_ADD]['grafana'][$itemtype]    = 'plugin_grafana_membership_changed';
        $PLUGIN_HOOKS[Hooks::ITEM_UPDATE]['grafana'][$itemtype] = 'plugin_grafana_membership_changed';
        $PLUGIN_HOOKS[Hooks::ITEM_PURGE]['grafana'][$itemtype]  = 'plugin_grafana_membership_changed';
    }

    // don't load the rest (UI-only hooks) if glpi not logged
    if (!Session::getLoginUserID()) {
        return;
    }

    $PLUGIN_HOOKS['add_css']['grafana'] = 'css/grafana.css';
    $PLUGIN_HOOKS['add_javascript']['grafana'] = 'js/grafana.js';

    // config page
    $PLUGIN_HOOKS['config_page']['grafana'] = 'front/config.php';
    $PLUGIN_HOOKS[Hooks::MENU_TOADD]['grafana'] = ['config' => Config::class];

    // add dashboards
    Plugin::registerClass(Dashboard::class, ['addtabon' => 'Central']);

    // Default central tab — applied once per login session
    $PLUGIN_HOOKS['post_init']['grafana'] = 'plugin_grafana_post_init';
}


/**
 * Get the name and the version of the plugin
 * REQUIRED
 *
 * @return array
 */
function plugin_version_grafana()
{
    return [
        'name'         => 'Grafana',
        'version'      => PLUGIN_GRAFANA_VERSION,
        'author'       => '<a href="http://www.opensa.com.ar">Open Computación S.A.\'</a>',
        'license'      => 'GPLv2+',
        'homepage'     => 'https://github.com/Open-Sa/grafana',
        'requirements' => [
            'glpi' => [
                'min' => PLUGIN_GRAFANA_MIN_GLPI,
                'max' => PLUGIN_GRAFANA_MAX_GLPI,
            ],
            'php' => [
                'min' => '8.3.0',
            ],
        ],
    ];
}

/**
 * Called by GLPI on every page load after full session init.
 * Sets the Grafana tab as the active Central tab for users who match
 * a default-tab actor grant, but only once per login session so that
 * manual tab switches are not overridden on the next page load.
 */
function plugin_grafana_post_init(): void
{
    if (!Session::getLoginUserID() || isset($_SESSION['glpi_grafana_default_tab_set'])) {
        return;
    }

    $_SESSION['glpi_grafana_default_tab_set'] = true;

    if (DashboardRight::isDefaultTabForUser((int) Session::getLoginUserID())) {
        Session::setActiveTab('central', 'GlpiPlugin\Grafana\Dashboard$1');
    }
}

/**
 * Called on any Profile_User/Group_User add/update/purge. Only marks the
 * sync queue dirty — never pushes to Grafana itself, so a mass action
 * touching hundreds of rows in one request stays cheap (see SyncQueue).
 */
function plugin_grafana_membership_changed($item): void
{
    SyncQueue::markDirty();
}
