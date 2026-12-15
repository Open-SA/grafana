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

use GlpiPlugin\Grafana\Config as GrafanaConfig;
use Session;
use Config;
use GlpiPlugin\Grafana\APIClient;
use GlpiPlugin\Grafana\PermissionSync;
use GlpiPlugin\Grafana\PluginLog;
use GlpiPlugin\Grafana\Token;

include('../../../inc/includes.php');
Session::checkRight("config", UPDATE);

require_once __DIR__ . '/../src/Config.php';

if (isset($_REQUEST["empty_button"])) {
    Session::addMessageAfterRedirect("Success", false, INFO);
    Html::back();
} elseif (!empty($_POST["update_url_params"])) {
    $input = [];
    foreach (array_keys(GrafanaConfig::getUrlParamsPool()) as $key) {
        $input['url_param_' . $key] = ($_POST['url_param_' . $key] ?? '0') === '1' ? 1 : 0;
    }
    Config::setConfigurationValues('plugin:grafana', $input);
    Html::back();
} elseif (!empty($_POST["rotate_keys"])) {
    $key_pair = Token::generateKeyPair();
    if ($key_pair === false) {
        Session::addMessageAfterRedirect(
            __('Could not generate a new RSA key pair.', 'grafana'),
            false,
            ERROR,
        );
        Html::back();
    }

    Config::setConfigurationValues('plugin:grafana', [
        'private_key' => $key_pair['private_key'],
        'public_key'  => $key_pair['public_key'],
    ]);

    Session::addMessageAfterRedirect(
        __('Grafana signing keys rotated successfully.', 'grafana'),
        false,
        INFO,
    );
    Html::back();
} elseif (!empty($_POST["rotate_proxy_secret"])) {
    Config::setConfigurationValues('plugin:grafana', [
        'proxy_secret' => bin2hex(random_bytes(32)),
    ]);

    // Unlike rotating the JWT signing keys, this isn't a quiet security
    // improvement: the old value is still hardcoded in the Grafana-side
    // nginx/Apache config (README) until someone updates it by hand, and
    // until they do, the proxy stops authenticating anyone.
    Session::addMessageAfterRedirect(
        __('Proxy secret regenerated. Update the matching value in your Grafana-side web server config (see README) — until you do, the reverse proxy will stop authenticating users.', 'grafana'),
        false,
        WARNING,
    );
    Html::back();
} elseif (!empty($_POST["update"])) {
    $previousAuthMode = GrafanaConfig::getConfig()['auth_mode'] ?? 'legacy';

    $input = [
        'lightmode'        => (int) ($_POST['lightmode'] ?? 0),
        'token_lifetime'   => max(3, (int) ($_POST['token_lifetime'] ?? 10)),
        'proxy_enabled'    => (int) ($_POST['proxy_enabled'] ?? 0),
        'proxy_embed_path' => GrafanaConfig::normalizeEmbedPath($_POST['proxy_embed_path'] ?? ''),
    ];
    foreach (['url', 'username', 'proxy_base_url'] as $field) {
        if (isset($_POST[$field])) {
            $input[$field] = $_POST[$field];
        }
    }
    if (!empty($_POST['password'])) {
        $input['password'] = $_POST['password'];
    }

    // Only accept a known auth_mode value — anything else (tampering, a
    // stale form from a previous version) is silently ignored rather than
    // stored, leaving the previously saved value untouched.
    if (isset($_POST['auth_mode']) && array_key_exists($_POST['auth_mode'], GrafanaConfig::getAuthModes())) {
        $input['auth_mode'] = $_POST['auth_mode'];
    }

    if (!empty($input['url']) && !Toolbox::isValidWebUrl($input['url'])) {
        Session::addMessageAfterRedirect(
            __('Invalid Grafana URL: must be a valid http or https URL.', 'grafana'),
            false,
            ERROR,
        );
        $url = Toolbox::getItemTypeFormURL('Config') . "?forcetab=" . urlencode(GrafanaConfig::class . '$1');
        Html::redirect($url);
    }

    // isValidWebUrl() only checks the scheme, so a loopback/link-local/private host
    // (eg. http://169.254.169.254) would otherwise pass and GLPI would send the stored
    // Basic credential there on every dashboard load. isUrlSafe() enforces the same
    // instance-wide server-side allow-list core already uses for its own outbound
    // requests (GLPI_SERVERSIDE_URL_ALLOWLIST).
    if (!empty($input['url']) && !Toolbox::isUrlSafe($input['url'])) {
        Session::addMessageAfterRedirect(
            __('Invalid Grafana URL: not allowed by this instance\'s server-side URL allow-list.', 'grafana'),
            false,
            ERROR,
        );
        $url = Toolbox::getItemTypeFormURL('Config') . "?forcetab=" . urlencode(GrafanaConfig::class . '$1');
        Html::redirect($url);
    }

    // proxy_base_url is only ever rendered into the iframe's src attribute — GLPI
    // itself never issues an outbound request to it, so the server-side allow-list
    // (isUrlSafe(), above) doesn't apply here, only the scheme check.
    if (!empty($input['proxy_base_url']) && !Toolbox::isValidWebUrl($input['proxy_base_url'])) {
        Session::addMessageAfterRedirect(
            __('Invalid proxy base URL: must be a valid http or https URL.', 'grafana'),
            false,
            ERROR,
        );
        $url = Toolbox::getItemTypeFormURL('Config') . "?forcetab=" . urlencode(GrafanaConfig::class . '$1');
        Html::redirect($url);
    }

    Config::setConfigurationValues('plugin:grafana', $input);

    // Migration trigger (piece 8): only on the actual legacy -> per_user
    // transition, not on every save while already in per_user mode — this
    // is a one-time catch-up so existing grants are reflected in Grafana
    // from the moment the mode switches, instead of waiting for the next
    // membership change to happen to notice anything is out of sync.
    $newAuthMode = $input['auth_mode'] ?? $previousAuthMode;
    if ($newAuthMode === 'per_user' && $previousAuthMode !== 'per_user') {
        PluginLog::info('Auth mode switched from legacy to per_user — running one-time permissions migration.');

        if (PermissionSync::syncAll()) {
            PluginLog::info('Legacy -> per_user migration completed successfully.');
            Session::addMessageAfterRedirect(
                __('Existing dashboard permissions were migrated to per-user mode.', 'grafana'),
                false,
                INFO,
            );
        } else {
            PluginLog::error('Legacy -> per_user migration finished with at least one failed dashboard — see above.');
            $message = __('Switched to per-user mode but migration failed; save again to retry', 'grafana');
            Session::addMessageAfterRedirect($message, false, WARNING);
        }
    }

    $mode = ($input['lightmode'] ?? 0) ? 'light' : 'dark';
    $apiclient = new APIClient();
    $themeResult = $apiclient->httpQuery(
        'user/preferences',
        ['json' => ['theme' => $mode]],
        'PUT',
    );

    if ($themeResult === false) {
        $err = $apiclient->getLastError();
        $errMsg = $err['exception'] ?? __('Unknown error', 'grafana');
        Session::addMessageAfterRedirect(
            sprintf(__('Configuration saved, but Grafana theme sync failed: %s', 'grafana'), $errMsg),
            false,
            WARNING,
        );
    }

    Session::addMessageAfterRedirect(__('Configuration saved successfully'), true);
    Html::redirect(Toolbox::getItemTypeFormURL('Config'));
} else {
    $url = Toolbox::getItemTypeFormURL('Config') . "?forcetab=" . urlencode(GrafanaConfig::class . '$1');
    Session::addMessageAfterRedirect(__('Theres been some kind of error'), false, ERROR);
    Html::redirect($url);
}
