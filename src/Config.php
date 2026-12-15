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

use CommonDBTM;
use Config as GlpiConfig;
use CommonGLPI;
use GLPIKey;
use Session;
use GlpiPlugin\Grafana\APIClient;
use Glpi\Application\View\TemplateRenderer;

class Config extends CommonDBTM
{
    public static $rightname = 'config';

    public static function getTypeName($nb = 0)
    {
        return __('Grafana', 'grafana');
    }

    public static function getMenuName()
    {
        return __('Grafana', 'grafana');
    }

    public static function getIcon()
    {
        return 'ti ti-chart-infographic';
    }

    /**
     * Return the current config of the plugin store in the glpi config table
     *
     * @return array config with keys => values
     */
    public static function getConfig()
    {
        return GlpiConfig::getConfigurationValues('plugin:grafana');
    }

    public static function getConfigFrom(string $from)
    {
        return GlpiConfig::getConfigurationValues($from);
    }

    /**
     * The reverse-proxy shared secret, decrypted — generated once at
     * install/upgrade (see hook.php), stored encrypted via secured_configs
     * like private_key. Lets the Grafana-side nginx/Apache config (README)
     * tell GLPI-originated traffic apart from a request hitting Grafana's
     * own URL directly, instead of trusting X-WEBAUTH-USER unconditionally.
     */
    public static function getProxySecret(): string
    {
        $secret = self::getConfig()['proxy_secret'] ?? '';
        if ($secret === '') {
            return '';
        }

        return (new GLPIKey())->decrypt($secret);
    }

    /**
     * Normalize the proxy embed path an admin typed in — mirrors whatever
     * nginx/apache location they set up themselves (see README), the
     * plugin has no way to discover or validate it beyond basic shape.
     * Leading slash, no trailing slash, empty stays empty.
     */
    public static function normalizeEmbedPath(string $path): string
    {
        $path = trim($path);
        if ($path === '') {
            return '';
        }

        $path = '/' . ltrim($path, '/');

        return rtrim($path, '/');
    }

    public function getTabNameForItem(CommonGLPI $item, $withtemplate = 0)
    {
        switch ($item->getType()) {
            case 'Config':
                return self::createTabEntry(self::getTypeName(), 0, -1, 'ti ti-chart-infographic');
        }

        return '';
    }

    public static function displayTabContentForItem(
        CommonGLPI $item,
        $tabnum = 1,
        $withtemplate = 0,
    ) {
        switch (get_class($item)) {
            case GlpiConfig::class:
                return self::showForConfig($item, $withtemplate);
        }

        return true;
    }

    public static function showForConfig(GlpiConfig $config, $withtemplate = 0)
    {
        /** @var array $CFG_GLPI */
        global $CFG_GLPI;

        if (!Session::haveRight("config", UPDATE)) {
            return false;
        }

        $current_config = self::getConfig();
        $is_valid       = self::isValid();
        $api_status     = null;
        $last_error     = null;

        if ($is_valid) {
            $apiclient  = new APIClient();
            $api_status = $apiclient->status();
            $error      = $apiclient->getLastError();
            if (count($error)) {
                $last_error = $error;
            }
        }

        TemplateRenderer::getInstance()->display('@grafana/config.html.twig', [
            'form_url'        => $CFG_GLPI['root_doc'] . '/plugins/grafana/front/config.form.php',
            'current_config'  => $current_config,
            'jwks_url'        => $CFG_GLPI['url_base'] . '/plugins/grafana/front/jwks.php',
            'proxy_secret'    => self::getProxySecret(),
            'is_valid'        => $is_valid,
            'api_status'      => $api_status,
            'last_error'      => $last_error,
            'dashboards_url'  => $CFG_GLPI['root_doc'] . '/plugins/grafana/front/dashboards.php',
            'rights_url'      => $CFG_GLPI['root_doc'] . '/plugins/grafana/front/rights.php',
            'url_params_pool' => self::getUrlParamsPool(),
            'auth_modes'      => self::getAuthModes(),
        ]);

        return true;
    }

    /**
     * Check if current saved config is valid
     * @param  boolean $with_api also check api status
     * @return boolean
     */
    public static function isValid($with_api = false)
    {
        $current_config = self::getConfig();
        $valid_config   = (!empty($current_config['url'])
            && !empty($current_config['password']));

        $valid_api = true;
        if ($with_api) {
            $apiclient = new APIClient();
            $valid_api = !in_array(false, $apiclient->status());
        }

        return ($valid_config && $valid_api);
    }

    /**
     * Valid `auth_mode` values and their translated labels.
     *
     * - legacy: every GLPI user authenticates to Grafana as the single
     *   configured Grafana user — the current/original behaviour.
     * - per_user: each GLPI user gets its own Grafana account, with
     *   permissions mirrored from this plugin's dashboard grants.
     *
     * @return array<string, string>
     */
    public static function getAuthModes(): array
    {
        return [
            'legacy'   => __('Legacy (single shared Grafana account)', 'grafana'),
            'per_user' => __('One Grafana account per GLPI user', 'grafana'),
        ];
    }

    /**
     * Hook called when updating plugin configuration.
     *
     * @param array $input
     * @return array
     * @see Config::prepareInputForUpdate()
     */
    public static function configUpdate($input)
    {
        if (isset($input['password'])) {
            if (empty($input['password'])) {
                unset($input['password']);
            }
        }

        if (isset($input['token_lifetime'])) {
            $input['token_lifetime'] = max(3, (int) $input['token_lifetime']);
        }

        if (isset($input['proxy_embed_path'])) {
            $input['proxy_embed_path'] = self::normalizeEmbedPath($input['proxy_embed_path']);
        }

        if (isset($input['auth_mode']) && !array_key_exists($input['auth_mode'], self::getAuthModes())) {
            unset($input['auth_mode']);
        }

        if (!empty($input['url']) && !\Toolbox::isValidWebUrl($input['url'])) {
            \Session::addMessageAfterRedirect(
                __('Invalid Grafana URL: must be a valid http or https URL.', 'grafana'),
                false,
                ERROR,
            );
            unset($input['url']);
        }

        // Same server-side allow-list core enforces on its own outbound requests
        // (GLPI_SERVERSIDE_URL_ALLOWLIST) — isValidWebUrl() above only checks the scheme,
        // so a loopback/link-local/private host would otherwise pass.
        if (!empty($input['url']) && !\Toolbox::isUrlSafe($input['url'])) {
            \Session::addMessageAfterRedirect(
                __('Invalid Grafana URL: not allowed by this instance\'s server-side URL allow-list.', 'grafana'),
                false,
                ERROR,
            );
            unset($input['url']);
        }

        return $input;
    }

    /**
     * Full pool of GLPI session fields that can be forwarded to Grafana as URL variables.
     * Keys become the Grafana variable name (prepended with "var-").
     *
     * @return array<string, string>  key => translated label
     */
    public static function getUrlParamsPool(): array
    {
        return [
            'glpi_user_id'      => __('User ID', 'grafana'),
            'glpi_username'     => __('Username (login)', 'grafana'),
            'glpi_firstname'    => __('First name', 'grafana'),
            'glpi_lastname'     => __('Last name', 'grafana'),
            'glpi_entity_id'    => __('Active entity ID', 'grafana'),
            'glpi_entity_name'  => __('Active entity name', 'grafana'),
            'glpi_entity_ids'   => __('All active entity IDs (comma-separated)', 'grafana'),
            'glpi_profile_id'   => __('Active profile ID', 'grafana'),
            'glpi_profile_name' => __('Active profile name', 'grafana'),
            'glpi_groups'       => __('Groups (comma-separated IDs)', 'grafana'),
            'glpi_language'     => __('Language', 'grafana'),
        ];
    }

    /**
     * Read the current session and return a value for each pool key.
     *
     * @return array<string, string>
     */
    public static function getSessionUrlParamValues(): array
    {
        /** @var array $CFG_GLPI */
        return [
            'glpi_user_id'      => (string) Session::getLoginUserID(),
            'glpi_username'     => (string) ($_SESSION['glpiname'] ?? ''),
            'glpi_firstname'    => (string) ($_SESSION['glpifirstname'] ?? ''),
            'glpi_lastname'     => (string) ($_SESSION['glpirealname'] ?? ''),
            'glpi_entity_id'    => (string) ($_SESSION['glpiactive_entity'] ?? ''),
            'glpi_entity_name'  => (string) ($_SESSION['glpiactive_entity_name'] ?? ''),
            'glpi_entity_ids'   => implode(',', (array) ($_SESSION['glpiactiveentities'] ?? [])),
            'glpi_profile_id'   => (string) ($_SESSION['glpiactiveprofile']['id'] ?? ''),
            'glpi_profile_name' => (string) ($_SESSION['glpiactiveprofile']['name'] ?? ''),
            'glpi_groups'       => implode(',', (array) ($_SESSION['glpigroups'] ?? [])),
            'glpi_language'     => (string) ($_SESSION['glpilanguage'] ?? ''),
        ];
    }

    /**
     * Build the Grafana URL query string for all enabled session params.
     * Returns a string like "&var-glpi_entity_id=42&var-glpi_user_id=5",
     * or an empty string if nothing is enabled.
     *
     * @return string
     */
    public static function buildGrafanaUrlParams(): string
    {
        $config = self::getConfig();
        $values = self::getSessionUrlParamValues();
        $parts  = [];

        foreach (array_keys(self::getUrlParamsPool()) as $key) {
            if (!empty($config['url_param_' . $key]) && ($values[$key] ?? '') !== '') {
                $parts[] = 'var-' . rawurlencode($key) . '=' . rawurlencode($values[$key]);
            }
        }

        return $parts ? '&' . implode('&', $parts) : '';
    }

    public static function displayDashboardJson($dashboard_id)
    {
        $apiclient = new APIClient();
        $result    = $apiclient->getDashboard($dashboard_id);

        if ($result === false || empty($result)) {
            TemplateRenderer::getInstance()->display('@grafana/dashboard_json.html.twig', [
                'api_error'   => $apiclient->getLastError(),
                'json_pretty' => '',
            ]);
            return;
        }

        $dashboard = $result[0];

        $json = preg_replace(
            "/(^|\G) {4}/m",
            "   ",
            json_encode($dashboard, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
        ) ?: '';

        TemplateRenderer::getInstance()->display('@grafana/dashboard_json.html.twig', [
            'api_error'   => null,
            'json_pretty' => $json,
            'dashboard'   => $dashboard,
        ]);
    }
}
