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

namespace GlpiPlugin\Grafana;

require_once __DIR__ . '/../vendor/autoload.php';
use CommonDBTM;
use CommonGLPI;
use GlpiPlugin\Grafana\DashboardRight;
use GlpiPlugin\Grafana\APIClient;
use GlpiPlugin\Grafana\Token;
use Central;
use Session;
use Dropdown;
use Glpi\Application\View\TemplateRenderer;

class Dashboard extends CommonDBTM
{
    /**
     * {@inheritDoc}
     * @see CommonGLPI::getTypeName()
     */
    public static function getTypeName($nb = 0)
    {
        return __('Grafana dashboard', 'grafana');
    }

    /**
     * {@inheritDoc}
     * @see CommonGLPI::getTabNameForItem()
     */
    public function getTabNameForItem(CommonGLPI $item, $withtemplate = 0)
    {
        switch ($item->getType()) {
            case 'Central':
                if (DashboardRight::canUserViewDashboards((int) Session::getLoginUserID())) {
                    return self::createTabEntry(self::getTypeName(), 0, null, 'ti ti-chart-infographic');
                }

                break;
        }

        return '';
    }

    /**
     * {@inheritDoc}
     * @see CommonGLPI::displayTabContentForItem()
     */
    public static function displayTabContentForItem(CommonGLPI $item, $tabnum = 1, $withtemplate = 0)
    {
        switch (get_class($item)) {
            case Central::class:
                if (DashboardRight::canUserViewDashboards((int) Session::getLoginUserID())) {
                    self::showForCentral($item, $withtemplate);
                }

                break;
        }

        return true;
    }

    /**
     * Display central tab.
     *
     * @param Central    $item
     * @param int|string $withtemplate
     * @param bool       $is_helpdesk
     *
     * @return void
     */
    public static function showForCentral(Central $item, $withtemplate = 0, $is_helpdesk = false)
    {
        global $CFG_GLPI;

        $userId = (int) Session::getLoginUserID();
        if (!DashboardRight::canUserViewDashboards($userId)) {
            // Every caller must earn the API call: front/selfservice.php has no
            // tab-registration gate of its own (unlike the Central tab, see
            // getTabNameForItem()/displayTabContentForItem() above), so without this
            // a self-service user with zero grants would still trigger a live
            // Grafana request and, on failure, see the raw error.
            return;
        }

        $apiclient = new APIClient();

        $requestedUuid = isset($_GET['uuid']) ? $_GET['uuid'] : null;

        $dashboards = $apiclient->getDashboards();
        $apiError   = null;
        if ($dashboards === false) {
            $apiError   = $apiclient->getLastError();
            $dashboards = [];
        } elseif (is_array($dashboards)) {
            $dashboards = array_filter(
                $dashboards,
                function ($dashboard) use ($userId) {
                    return DashboardRight::canUserViewDashboard($userId, $dashboard['uid']);
                },
            );
        }

        if ($apiError !== null) {
            TemplateRenderer::getInstance()->display('@grafana/dashboard.html.twig', [
                'api_error'    => $apiError,
                'dropdown'     => '',
                'keys_missing' => false,
            ]);
            return;
        }

        if (empty($dashboards)) {
            return;
        }

        $validIds = array_column($dashboards, 'id');
        if ($requestedUuid !== null && in_array((int) $requestedUuid, $validIds, true)) {
            $currentUuid = (int) $requestedUuid;
        } else {
            // Fall back to the actor's configured default dashboard, if any,
            // as long as it's still among the dashboards the user can see.
            $defaultUuid      = DashboardRight::getDefaultDashboardFor($userId);
            $defaultDashboard = $defaultUuid !== null
                ? current(array_filter($dashboards, function ($dashboard) use ($defaultUuid) {
                    return $dashboard['uid'] === $defaultUuid;
                }))
                : false;

            $currentUuid = $defaultDashboard !== false ? $defaultDashboard['id'] : current($dashboards)['id'];
        }

        $dropdown = Dropdown::showFromArray(
            'current_dashboard',
            array_combine(array_column($dashboards, 'id'), array_column($dashboards, 'title')),
            [
                'on_change' => $is_helpdesk
                    ? 'location.href = location.origin+location.pathname+"?uuid="+$(this).val()'
                    : 'reloadTab("uuid=" + $(this).val());',
                'value'     => $currentUuid,
                'display'   => false,
            ],
        );

        $config       = Config::getConfig();
        $proxyEnabled = (bool) ($config['proxy_enabled'] ?? false);

        // The reverse-proxy path (see README) asserts identity itself via
        // the session cookie on every request — there is no JWT to mint, no
        // RSA keys needed, and nothing to refresh client-side.
        $token_string = false;
        if (!$proxyEnabled) {
            if (empty($config['private_key']) || empty($config['public_key'])) {
                TemplateRenderer::getInstance()->display('@grafana/dashboard.html.twig', [
                    'dropdown'     => $dropdown,
                    'keys_missing' => true,
                ]);
                return;
            }

            $token_string = Token::mint($config);
            if ($token_string === false) {
                // Not an API-failure message (api_error, below): this can
                // reach a plain end user with no GLPI admin rights, so it
                // stays generic — no mention of Grafana accounts, tokens,
                // or anything internal.
                $accessError = __("You don't have access to this dashboard yet. Contact an administrator.", 'grafana');
                TemplateRenderer::getInstance()->display('@grafana/dashboard.html.twig', [
                    'dropdown'     => $dropdown,
                    'access_error' => $accessError,
                ]);
                return;
            }
        }

        $currentDashboard = current(array_filter($dashboards, function ($dashboard) use ($currentUuid) {
            return $dashboard['id'] == $currentUuid;
        }));
        $dashboardUrl = $currentDashboard['url'];
        $url          = rtrim($config['url'], '/');
        if ($proxyEnabled) {
            // The browser needs to reach the embed route under the SAME
            // origin that holds the GLPI session cookie (README) — that's
            // essentially never the configured Grafana URL above, which is
            // the real Grafana address used for server-to-server API calls.
            // proxy_base_url lets an admin point the iframe elsewhere (eg.
            // their GLPI URL) without touching the API base; empty falls
            // back to the old behaviour, for setups where nginx/Apache
            // genuinely reverse-proxies Grafana under that same domain.
            $proxyBaseUrl = rtrim($config['proxy_base_url'] ?? '', '/');
            if ($proxyBaseUrl !== '') {
                $url = $proxyBaseUrl;
            }

            // Mirrors whatever location path infra set up on their own
            // nginx/Apache for the authenticated embed route (README) — the
            // plugin can't discover or validate this beyond basic shape
            // (see Config::normalizeEmbedPath()).
            $url .= $config['proxy_embed_path'] ?? '';
        }

        $scheme = parse_url($url, PHP_URL_SCHEME);
        if (!in_array($scheme, ['http', 'https'], true)) {
            TemplateRenderer::getInstance()->display('@grafana/dashboard.html.twig', [
                'dropdown'  => $dropdown,
                'api_error' => ['exception' => __('Invalid Grafana URL configured: must use http or https.', 'grafana')],
            ]);
            return;
        }

        if (strpos($dashboardUrl, '/d/') !== 0) {
            $dashboardUrl = substr($dashboardUrl, strpos($dashboardUrl, '/d/'));
        }
        // The kiosk parameter hides the Grafana header/footer so only the dashboard is shown
        $baseIframeUrl = $url . $dashboardUrl . '?kiosk' . Config::buildGrafanaUrlParams();

        $templateVars = [
            'dropdown'        => $dropdown,
            'keys_missing'    => false,
            'proxy_enabled'   => $proxyEnabled,
            'base_iframe_url' => $baseIframeUrl,
        ];

        if ($proxyEnabled) {
            $templateVars['iframe_src'] = $baseIframeUrl;
        } else {
            $templateVars['iframe_src']     = $baseIframeUrl . '&auth_token=' . $token_string;
            $templateVars['initial_token']  = $token_string;
            $templateVars['refresh_url']    = $CFG_GLPI['url_base'] . '/plugins/grafana/ajax/refresh_token.php';
            $templateVars['token_lifetime'] = max(3, (int) ($config['token_lifetime'] ?? 3));
        }

        TemplateRenderer::getInstance()->display('@grafana/dashboard.html.twig', $templateVars);
    }
}
