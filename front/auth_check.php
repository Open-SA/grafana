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
use GlpiPlugin\Grafana\DashboardRight;
use GlpiPlugin\Grafana\PluginLog;
use GlpiPlugin\Grafana\UserMapping;

include('../../../inc/includes.php');

/**
 * Identity-validation endpoint for the reverse-proxy mode (README).
 * Called by nginx's auth_request (or Apache's mod_auth_request) as an
 * internal subrequest — never reachable directly by the browser, since the
 * firewall registration (plugin_grafana_boot()) only disables GLPI's own
 * auth enforcement for this path, it doesn't make the path itself public.
 *
 * Asserts identity only — never whether the caller can see any particular
 * dashboard. Grafana's own permissions (already pushed by PermissionSync)
 * are what actually gate that, once nginx forwards the asserted identity.
 *
 * Response: 200 + X-Grafana-User header on success, 401/403 and no header
 * otherwise. nginx must treat anything other than 2xx/401/403 as an error,
 * so every path below ends in one of those three outcomes.
 */

header('Cache-Control: no-store');

$userId = (int) Session::getLoginUserID();
if ($userId <= 0) {
    PluginLog::error('auth_check: rejected (401) — no active GLPI session on the forwarded cookie.');
    header('HTTP/1.1 401 Unauthorized', true, 401);
    return;
}

$config = Config::getConfig();

if (($config['auth_mode'] ?? 'legacy') === 'per_user') {
    // Gate on an existing grant before ever provisioning: hitting this
    // endpoint must not be a backdoor way to get a Grafana account created
    // for a user who was never covered by any DashboardRight grant (see
    // UserMapping's lazy-provisioning design).
    if (!DashboardRight::canUserViewDashboards($userId)) {
        PluginLog::error(sprintf('auth_check: rejected (403) — GLPI user #%d has no dashboard grant.', $userId));
        header('HTTP/1.1 403 Forbidden', true, 403);
        return;
    }

    $mapping = UserMapping::ensureAccount($userId);
    if ($mapping === null) {
        PluginLog::error(sprintf('auth_check: rejected (403) — could not provision/adopt a Grafana account for GLPI user #%d.', $userId));
        header('HTTP/1.1 403 Forbidden', true, 403);
        return;
    }

    $grafanaUsername = $mapping['grafana_username'];
} else {
    // legacy: the single shared Grafana account — the proxy only removes
    // the token from the URL here (MEDIUM #2), the HIGH stays open, same
    // as documented in the design report.
    $grafanaUsername = $config['username'] ?? '';
    if ($grafanaUsername === '') {
        PluginLog::error('auth_check: rejected (403) — legacy mode but no shared Grafana username configured.');
        header('HTTP/1.1 403 Forbidden', true, 403);
        return;
    }
}

PluginLog::info(sprintf('auth_check: accepted (200) — GLPI user #%d as Grafana user "%s".', $userId, $grafanaUsername));
header('X-Grafana-User: ' . $grafanaUsername);
header('HTTP/1.1 200 OK', true, 200);
