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

use CronTask;
use Glpi\Application\View\TemplateRenderer;

/**
 * Server-side checks behind the config page's Diagnostics tab: confirms
 * what the Setup guide asked an admin to configure, on the GLPI side and —
 * through Grafana's own API — on the Grafana side.
 *
 * run() gathers the data; every check*() method is a pure function of it,
 * so the rules can be unit tested without a Grafana instance.
 *
 * Each result: id (stable, for tests/JS), group, label, status, detail
 * (what was found) and hint (what to check — only where the detail alone
 * doesn't already say how to fix it).
 *
 * Every check always shows up, so nothing silently goes missing: one the
 * configured mode doesn't use is NOT_APPLICABLE, one that applies but
 * couldn't run because an earlier check failed is SKIPPED — both say why.
 */
final class Diagnostics
{
    public const OK      = 'ok';
    public const INFO    = 'info';
    public const WARNING = 'warning';
    public const ERROR   = 'error';
    public const SKIPPED = 'skipped';
    public const NOT_APPLICABLE = 'na';

    public const GROUP_GLPI     = 'glpi';
    public const GROUP_ACCOUNT  = 'account';
    public const GROUP_SETTINGS = 'settings';
    public const GROUP_SECURITY = 'security';

    /**
     * Header the generated GLPI-side nginx config sets (templates/setup/nginx).
     */
    public const PROXY_HEADER = 'X-WEBAUTH-USER';

    /**
     * @return array<string, string> group => translated title, in display order
     */
    public static function getGroupLabels(): array
    {
        return [
            self::GROUP_GLPI     => __('GLPI side', 'grafana'),
            self::GROUP_ACCOUNT  => __('Grafana account', 'grafana'),
            self::GROUP_SETTINGS => __('Grafana settings (grafana.ini)', 'grafana'),
            self::GROUP_SECURITY => __('Security', 'grafana'),
        ];
    }

    /**
     * @return array<string, string> status => translated label
     */
    public static function getStatusLabels(): array
    {
        return [
            self::OK      => __('OK', 'grafana'),
            self::INFO    => __('Information', 'grafana'),
            self::WARNING => __('Warning', 'grafana'),
            self::ERROR   => __('Error', 'grafana'),
            self::SKIPPED => __('Skipped', 'grafana'),
            self::NOT_APPLICABLE => __('Not applicable', 'grafana'),
        ];
    }

    /**
     * The HTML fragment the Diagnostics tab shows (ajax/diagnostics.php).
     *
     * @param list<array{id: string, group: string, label: string, status: string, detail: ?string, hint: ?string}> $results
     */
    public static function render(array $results, ?string $checkedAt = null): string
    {
        return TemplateRenderer::getInstance()->render('@grafana/diagnostics/results.html.twig', [
            'results'       => $results,
            'groups'        => self::getGroupLabels(),
            'status_labels' => self::getStatusLabels(),
            'checked_at'    => $checkedAt ?? date('Y-m-d H:i:s'),
        ]);
    }

    /**
     * @return list<array{id: string, group: string, label: string, status: string, detail: ?string, hint: ?string}>
     */
    public static function run(): array
    {
        /** @var array $CFG_GLPI */
        global $CFG_GLPI;

        $config  = Config::getConfig();
        $jwksUrl = $CFG_GLPI['url_base'] . '/plugins/grafana/front/jwks.php';

        $results = self::checkGlpiSide($config, Config::getProxySecret(), self::loadSyncCronTask());

        if (!Config::isValid()) {
            return array_merge($results, self::checksWithoutConnection($config));
        }

        $client    = new APIClient();
        $user      = $client->getCurrentUser();
        $userError = $user === false ? $client->getLastError() : [];
        $user      = $user === false ? null : $user;

        $settings      = null;
        $settingsError = [];
        if (!empty($user['isGrafanaAdmin'])) {
            $settings = $client->getAdminSettings();
            if ($settings === false) {
                $settingsError = $client->getLastError();
                $settings      = null;
            }
        }

        // Run even with the plugin's proxy off: unless Grafana's settings
        // say [auth.proxy] is off, it may still trust the header (eg. left
        // on after switching the plugin back to the token-in-URL mode).
        $headerName = $settings !== null ? self::setting($settings, 'auth.proxy', 'header_name') : '';
        $headerName = $headerName !== '' ? $headerName : self::PROXY_HEADER;
        if ($user === null) {
            $forged = self::forgedHeaderNotRun($headerName, self::SKIPPED, __('Needs a working login to the Grafana API (above).', 'grafana'));
        } elseif ($settings !== null && !self::isTrue($settings, 'auth.proxy', 'enabled')) {
            $forged = self::result(
                'forged_proxy_header',
                self::GROUP_SECURITY,
                self::forgedHeaderLabel($headerName),
                self::OK,
                __('Grafana\'s [auth.proxy] is disabled: it ignores any user header.', 'grafana'),
            );
        } else {
            $login      = (string) $user['login'];
            $probe      = $client->getUserWithForgedProxyHeader($headerName, $login);
            $probeError = $probe === false ? $client->getLastError() : [];

            $forged = self::checkForgedProxyHeader(
                $config,
                $probe === false ? null : $probe,
                $headerName,
                $login,
                $probe === false ? self::errorMessage($probeError) : null,
                self::apiErrorHint($probeError),
            );
        }

        return array_merge(
            $results,
            self::checkGrafanaAccount(
                $config,
                $user,
                $user === null ? self::errorMessage($userError) : null,
                self::apiErrorHint($userError),
            ),
            self::checkGrafanaSettings(
                $config,
                $user,
                $settings,
                $settings === null && $settingsError !== [] ? self::errorMessage($settingsError) : null,
                $jwksUrl,
                self::apiErrorHint($settingsError),
            ),
            [$forged],
        );
    }

    /**
     * Grafana-side rows when the Connection tab isn't filled in: none of
     * them can run, but they still show up, saying why.
     *
     * @param array<string, mixed> $config
     *
     * @return list<array{id: string, group: string, label: string, status: string, detail: ?string, hint: ?string}>
     */
    public static function checksWithoutConnection(array $config): array
    {
        $reason = __('Needs the Grafana URL, user and password (Connection tab).', 'grafana');

        return [
            self::result('api_login', self::GROUP_ACCOUNT, __('Login to the Grafana API', 'grafana'), self::SKIPPED, $reason),
            ($config['auth_mode'] ?? 'legacy') === 'per_user'
                ? self::result('grafana_admin', self::GROUP_ACCOUNT, self::grafanaAdminLabel(), self::SKIPPED, $reason)
                : self::grafanaAdminNotApplicable(),
            self::result('settings_read', self::GROUP_SETTINGS, __('Grafana settings', 'grafana'), self::SKIPPED, $reason),
            self::forgedHeaderNotRun(self::PROXY_HEADER, self::SKIPPED, $reason),
        ];
    }

    private static function forgedHeaderLabel(string $headerName): string
    {
        return sprintf(__('A forged %s header is rejected', 'grafana'), $headerName);
    }

    /**
     * @return array{id: string, group: string, label: string, status: string, detail: ?string, hint: ?string}
     */
    private static function forgedHeaderNotRun(string $headerName, string $status, string $reason): array
    {
        return self::result('forged_proxy_header', self::GROUP_SECURITY, self::forgedHeaderLabel($headerName), $status, $reason);
    }

    private static function grafanaAdminLabel(): string
    {
        return __('Grafana Admin privileges (required by per-user mode)', 'grafana');
    }

    /**
     * @return array{id: string, group: string, label: string, status: string, detail: ?string, hint: ?string}
     */
    private static function grafanaAdminNotApplicable(): array
    {
        return self::result(
            'grafana_admin',
            self::GROUP_ACCOUNT,
            self::grafanaAdminLabel(),
            self::NOT_APPLICABLE,
            __('Only required by per-user mode; in legacy mode it only lets these checks read Grafana\'s settings.', 'grafana'),
        );
    }

    /**
     * Outcome of APIClient::getUserWithForgedProxyHeader(): a request to the
     * Grafana URL with only the auth proxy's user header — no credentials,
     * no shared secret — must not be logged in as that user.
     *
     * @param array<string, mixed>                       $config
     * @param array{http_code: int, login: ?string}|null $probe  null if Grafana could not be reached
     *
     * @return array{id: string, group: string, label: string, status: string, detail: ?string, hint: ?string}
     */
    public static function checkForgedProxyHeader(
        array $config,
        ?array $probe,
        string $headerName,
        string $login,
        ?string $error = null,
        ?string $hint = null,
    ): array {
        $g     = self::GROUP_SECURITY;
        $label = self::forgedHeaderLabel($headerName);
        $url   = rtrim((string) ($config['url'] ?? ''), '/');

        if ($probe === null) {
            return self::result('forged_proxy_header', $g, $label, self::WARNING, $error ?? __('Unknown error.', 'grafana'), $hint);
        }

        $code = $probe['http_code'];

        if ($code >= 200 && $code < 300 && $probe['login'] === $login) {
            return self::result(
                'forged_proxy_header',
                $g,
                $label,
                self::ERROR,
                sprintf(
                    __('CRITICAL: %1$s logged in as "%2$s" from the header alone, without the shared secret. Anyone who can reach this URL can log in to Grafana as any user.', 'grafana'),
                    $url,
                    $login,
                ),
                empty($config['proxy_enabled'])
                    ? __('The plugin does not use the reverse proxy, yet Grafana trusts the header: unless something else needs it, set [auth.proxy] enabled = false and restart Grafana.', 'grafana')
                    : __('Check the Grafana-side web server config from the Setup guide (the map/SetEnvIf that only keeps the header with the right secret). If the Grafana URL reaches Grafana without going through that web server, it is not protected: firewall Grafana\'s own port and restrict [auth.proxy] whitelist to that web server.', 'grafana'),
            );
        }

        $tested = sprintf(__('Tested at %s; other addresses Grafana may be reachable at are not covered.', 'grafana'), $url);

        if ($code === 401 || $code === 403 || ($code >= 300 && $code < 400)) {
            return self::result('forged_proxy_header', $g, $label, self::OK, sprintf(__('Not logged in (HTTP %d).', 'grafana'), $code) . ' ' . $tested);
        }

        if ($code === 407) {
            return self::result(
                'forged_proxy_header',
                $g,
                $label,
                self::OK,
                __('Rejected by [auth.proxy] whitelist (HTTP 407).', 'grafana') . ' ' . $tested,
            );
        }

        if ($code >= 200 && $code < 300 && $probe['login'] !== null) {
            // Logged in, but not as the forged user (eg. anonymous access).
            return self::result(
                'forged_proxy_header',
                $g,
                $label,
                self::OK,
                sprintf(__('Grafana ignored the header (it answered as "%s").', 'grafana'), (string) $probe['login']) . ' ' . $tested,
            );
        }

        return self::result(
            'forged_proxy_header',
            $g,
            $label,
            self::WARNING,
            sprintf(__('Unexpected answer (HTTP %d): the result could not be confirmed.', 'grafana'), $code),
            self::apiErrorHint(['http_code' => $code]),
        );
    }

    /**
     * @param array<string, mixed>       $config
     * @param array<string, mixed>|null  $cronTask syncpermissions' glpi_crontasks row, null if not registered
     *
     * @return list<array{id: string, group: string, label: string, status: string, detail: ?string, hint: ?string}>
     */
    public static function checkGlpiSide(array $config, string $proxySecret, ?array $cronTask): array
    {
        $results = [];
        $g       = self::GROUP_GLPI;

        $missing = [];
        foreach (['url' => __('Grafana URL', 'grafana'), 'username' => __('Dedicated Grafana user', 'grafana'), 'password' => __('Dedicated Grafana user password', 'grafana')] as $key => $label) {
            if (empty($config[$key])) {
                $missing[] = $label;
            }
        }
        $results[] = $missing === []
            ? self::result('connection_config', $g, __('Connection settings', 'grafana'), self::OK)
            : self::result(
                'connection_config',
                $g,
                __('Connection settings', 'grafana'),
                self::ERROR,
                sprintf(__('Missing in the Connection tab: %s. The Grafana checks below cannot run until they are set.', 'grafana'), implode(', ', $missing)),
            );

        $context = SetupGuide::getContext($config, $proxySecret, '');

        if ($context['proxy_enabled']) {
            $results[] = self::result(
                'proxy_mode',
                $g,
                __('Reverse proxy', 'grafana'),
                self::OK,
                __('Enabled: dashboards are loaded through GLPI\'s web server, with no token in the URL.', 'grafana'),
            );

            $results[] = $proxySecret !== ''
                ? self::result('proxy_secret', $g, __('Proxy shared secret', 'grafana'), self::OK)
                : self::result(
                    'proxy_secret',
                    $g,
                    __('Proxy shared secret', 'grafana'),
                    self::ERROR,
                    __('No secret generated: Grafana cannot tell GLPI\'s requests apart from forged ones. Regenerate it from this tab, then update both web server configs.', 'grafana'),
                );

            $results[] = $context['proxy_base_url_set']
                ? self::result('proxy_base_url', $g, __('Proxy base URL', 'grafana'), self::OK, (string) $context['browser_origin'])
                : self::result(
                    'proxy_base_url',
                    $g,
                    __('Proxy base URL', 'grafana'),
                    self::WARNING,
                    __('Empty: dashboards are loaded from the Grafana URL plus the embed path, instead of from GLPI\'s own web server.', 'grafana'),
                );

            $embedPath = (string) ($config['proxy_embed_path'] ?? '');
            if ($embedPath === '') {
                $results[] = self::result(
                    'proxy_embed_path',
                    $g,
                    __('Embed path', 'grafana'),
                    self::ERROR,
                    __('Empty: dashboards would be requested from the root of the proxy base URL, outside the nginx location that authenticates them.', 'grafana'),
                );
            } elseif ($context['embed_path'] === null) {
                $results[] = self::result(
                    'proxy_embed_path',
                    $g,
                    __('Embed path', 'grafana'),
                    self::WARNING,
                    sprintf(__('"%s" contains characters the Setup guide cannot paste safely into the nginx config; use letters, digits, ".", "_", "~" and "-" only.', 'grafana'), $embedPath),
                );
            } else {
                $results[] = self::result('proxy_embed_path', $g, __('Embed path', 'grafana'), self::OK, $embedPath);
            }
        } else {
            $results[] = self::result(
                'proxy_mode',
                $g,
                __('Reverse proxy', 'grafana'),
                self::INFO,
                __('Disabled: dashboards authenticate with a short-lived token in the iframe URL.', 'grafana'),
            );

            $notUsed = __('Only used in reverse proxy mode, which is disabled.', 'grafana');
            $results[] = self::result('proxy_secret', $g, __('Proxy shared secret', 'grafana'), self::NOT_APPLICABLE, $notUsed);
            $results[] = self::result('proxy_base_url', $g, __('Proxy base URL', 'grafana'), self::NOT_APPLICABLE, $notUsed);
            $results[] = self::result('proxy_embed_path', $g, __('Embed path', 'grafana'), self::NOT_APPLICABLE, $notUsed);
        }

        $results[] = $context['auth_mode'] === 'per_user'
            ? self::checkSyncCronTask($cronTask)
            : self::result(
                'sync_crontask',
                $g,
                __('Permission sync automatic action', 'grafana'),
                self::NOT_APPLICABLE,
                __('Only used in per-user mode: in legacy mode every GLPI user shares one Grafana account.', 'grafana'),
            );

        return $results;
    }

    /**
     * @param array<string, mixed>|null $cronTask
     *
     * @return array{id: string, group: string, label: string, status: string, detail: ?string, hint: ?string}
     */
    public static function checkSyncCronTask(?array $cronTask): array
    {
        $label = __('Permission sync automatic action', 'grafana');

        if ($cronTask === null) {
            return self::result(
                'sync_crontask',
                self::GROUP_GLPI,
                $label,
                self::ERROR,
                __('Not registered: reinstall the plugin (Setup > Plugins) to register it.', 'grafana'),
            );
        }

        if ((int) ($cronTask['state'] ?? CronTask::STATE_DISABLE) === CronTask::STATE_DISABLE) {
            return self::result(
                'sync_crontask',
                self::GROUP_GLPI,
                $label,
                self::ERROR,
                __('Disabled: GLPI group and profile changes are never pushed to Grafana\'s dashboard permissions.', 'grafana'),
            );
        }

        $lastRun = $cronTask['lastrun'] ?? null;
        if (empty($lastRun)) {
            return self::result(
                'sync_crontask',
                self::GROUP_GLPI,
                $label,
                self::WARNING,
                __('Enabled but it has never run.', 'grafana'),
                (int) ($cronTask['mode'] ?? CronTask::MODE_EXTERNAL) === CronTask::MODE_INTERNAL
                    ? __('It is in "GLPI" mode, which only runs while someone is using GLPI. Prefer "CLI" mode, with the system cron calling GLPI\'s cron.php every minute.', 'grafana')
                    : __('It is in "CLI" mode: check that the system cron of the GLPI server calls GLPI\'s cron.php every minute, as the web server user.', 'grafana'),
            );
        }

        return self::result(
            'sync_crontask',
            self::GROUP_GLPI,
            $label,
            self::OK,
            sprintf(__('Last run: %s', 'grafana'), (string) $lastRun),
        );
    }

    /**
     * @param array<string, mixed>      $config
     * @param array<string, mixed>|null $user  GET /api/user, null if it failed
     *
     * @return list<array{id: string, group: string, label: string, status: string, detail: ?string, hint: ?string}>
     */
    public static function checkGrafanaAccount(array $config, ?array $user, ?string $error, ?string $hint = null): array
    {
        $g       = self::GROUP_ACCOUNT;
        $results = [];

        if ($user === null) {
            $results[] = self::result(
                'api_login',
                $g,
                __('Login to the Grafana API', 'grafana'),
                self::ERROR,
                $error ?? __('Unknown error.', 'grafana'),
                $hint,
            );
        } else {
            $results[] = self::result(
                'api_login',
                $g,
                __('Login to the Grafana API', 'grafana'),
                self::OK,
                sprintf(__('Logged in as "%s".', 'grafana'), (string) $user['login']),
            );
        }

        if (($config['auth_mode'] ?? 'legacy') !== 'per_user') {
            $results[] = self::grafanaAdminNotApplicable();
        } else {
            $label = self::grafanaAdminLabel();
            if ($user === null) {
                $results[] = self::result('grafana_admin', $g, $label, self::SKIPPED, __('Needs a working login to the Grafana API (above).', 'grafana'));
            } elseif (!empty($user['isGrafanaAdmin'])) {
                $results[] = self::result('grafana_admin', $g, $label, self::OK);
            } else {
                $results[] = self::result(
                    'grafana_admin',
                    $g,
                    $label,
                    self::ERROR,
                    __('The dedicated user is not a Grafana Admin: it cannot create accounts nor set dashboard permissions for GLPI users.', 'grafana'),
                    __('In Grafana, as an admin: Administration > Users and access > Users > the dedicated user > Grafana Admin: Yes.', 'grafana'),
                );
            }
        }

        return $results;
    }

    /**
     * Compares Grafana's effective settings with what the Setup guide's
     * grafana.ini blocks (templates/setup/grafana_ini) ask for.
     *
     * @param array<string, mixed>                       $config
     * @param array<string, mixed>|null                  $user     GET /api/user, null if it failed
     * @param array<string, array<string, string>>|null  $settings GET /api/admin/settings, null if not read
     *
     * @return list<array{id: string, group: string, label: string, status: string, detail: ?string, hint: ?string}>
     */
    public static function checkGrafanaSettings(
        array $config,
        ?array $user,
        ?array $settings,
        ?string $error,
        string $jwksUrl,
        ?string $hint = null,
    ): array {
        $g     = self::GROUP_SETTINGS;
        $label = __('Grafana settings', 'grafana');

        if ($user === null) {
            return [self::result('settings_read', $g, $label, self::SKIPPED, __('Needs a working login to the Grafana API (above).', 'grafana'))];
        }

        if (empty($user['isGrafanaAdmin'])) {
            return [self::result(
                'settings_read',
                $g,
                $label,
                self::SKIPPED,
                __('Reading Grafana\'s settings requires the dedicated user to be a Grafana Admin.', 'grafana'),
                __('Compare grafana.ini by hand with the blocks in the Setup guide tab.', 'grafana'),
            )];
        }

        if ($settings === null) {
            return [self::result(
                'settings_read',
                $g,
                $label,
                self::WARNING,
                $error ?? __('Unknown error.', 'grafana'),
                $hint,
            )];
        }

        $results = [];

        $results[] = self::isTrue($settings, 'security', 'allow_embedding')
            ? self::result('allow_embedding', $g, '[security] allow_embedding', self::OK)
            : self::result(
                'allow_embedding',
                $g,
                '[security] allow_embedding',
                self::ERROR,
                __('Must be true, or browsers refuse to show Grafana inside GLPI\'s iframe.', 'grafana'),
            );

        $context = SetupGuide::getContext($config, '', $jwksUrl);

        // The other mode's sections: one row each instead of a row per key.
        if ($context['proxy_enabled']) {
            return array_merge($results, self::checkProxySettings($settings, $context), [self::result(
                'jwt_settings',
                $g,
                '[auth.jwt]',
                self::NOT_APPLICABLE,
                __('Only used when the reverse proxy is disabled (token in the iframe URL).', 'grafana'),
            )]);
        }

        return array_merge($results, self::checkJwtSettings($settings, $context), [self::result(
            'proxy_settings',
            $g,
            '[auth.proxy], [live]',
            self::NOT_APPLICABLE,
            __('Only used in reverse proxy mode, which is disabled.', 'grafana'),
        )]);
    }

    /**
     * @param array<string, array<string, string>> $settings
     * @param array<string, mixed>                 $context  SetupGuide::getContext()
     *
     * @return list<array{id: string, group: string, label: string, status: string, detail: ?string, hint: ?string}>
     */
    private static function checkProxySettings(array $settings, array $context): array
    {
        $g       = self::GROUP_SETTINGS;
        $results = [];

        if (!self::isTrue($settings, 'auth.proxy', 'enabled')) {
            // Grafana's defaults for the rest of [auth.proxy] (eg.
            // auto_sign_up = true) would only add noise until it's on;
            // [live] doesn't depend on it.
            return [
                self::result(
                    'proxy_enabled',
                    $g,
                    '[auth.proxy] enabled',
                    self::ERROR,
                    __('Must be true: Grafana ignores the user header GLPI\'s web server sends, so every dashboard shows Grafana\'s login page.', 'grafana'),
                ),
                self::result(
                    'proxy_other',
                    $g,
                    '[auth.proxy] header_name, header_property, auto_sign_up, whitelist',
                    self::SKIPPED,
                    __('Checked once [auth.proxy] is enabled.', 'grafana'),
                ),
                self::checkLiveOrigins($settings, $context),
            ];
        }
        $results[] = self::result('proxy_enabled', $g, '[auth.proxy] enabled', self::OK);

        $headerName = self::setting($settings, 'auth.proxy', 'header_name');
        $results[]  = strcasecmp($headerName, self::PROXY_HEADER) === 0
            ? self::result('proxy_header_name', $g, '[auth.proxy] header_name', self::OK, $headerName)
            : self::result(
                'proxy_header_name',
                $g,
                '[auth.proxy] header_name',
                self::ERROR,
                sprintf(__('Is "%1$s", but GLPI\'s web server sends the user in "%2$s".', 'grafana'), $headerName, self::PROXY_HEADER),
            );

        $headerProperty = self::setting($settings, 'auth.proxy', 'header_property');
        $results[]      = $headerProperty === 'username'
            ? self::result('proxy_header_property', $g, '[auth.proxy] header_property', self::OK, $headerProperty)
            : self::result(
                'proxy_header_property',
                $g,
                '[auth.proxy] header_property',
                self::ERROR,
                sprintf(__('Is "%s", but GLPI sends a Grafana login: it must be "username".', 'grafana'), $headerProperty),
            );

        $results[] = self::isTrue($settings, 'auth.proxy', 'auto_sign_up')
            ? self::result(
                'proxy_auto_sign_up',
                $g,
                '[auth.proxy] auto_sign_up',
                self::WARNING,
                __('Is true: Grafana creates an account for any name it receives in the header. The plugin creates accounts itself, so set it to false.', 'grafana'),
            )
            : self::result('proxy_auto_sign_up', $g, '[auth.proxy] auto_sign_up', self::OK);

        $whitelist = self::setting($settings, 'auth.proxy', 'whitelist');
        $results[] = $whitelist !== ''
            ? self::result('proxy_whitelist', $g, '[auth.proxy] whitelist', self::OK, $whitelist)
            : self::result(
                'proxy_whitelist',
                $g,
                '[auth.proxy] whitelist',
                self::WARNING,
                __('Empty: Grafana accepts the user header from any IP. The shared secret still protects it, but restricting it to the web server in front of Grafana adds a second barrier.', 'grafana'),
            );

        $results[] = self::checkLiveOrigins($settings, $context);

        return $results;
    }

    /**
     * Grafana Live rejects websockets whose Origin isn't Grafana's own
     * root_url (or listed in allowed_origins) with a bare 400 — the
     * production failure that cost the most to track down.
     *
     * @param array<string, array<string, string>> $settings
     * @param array<string, mixed>                 $context
     *
     * @return array{id: string, group: string, label: string, status: string, detail: ?string, hint: ?string}
     */
    private static function checkLiveOrigins(array $settings, array $context): array
    {
        $g             = self::GROUP_SETTINGS;
        $label         = '[live] allowed_origins';
        $browserOrigin = $context['browser_origin'];

        if ($browserOrigin === null) {
            return self::result('live_allowed_origins', $g, $label, self::SKIPPED);
        }

        // root_url may still hold Grafana's %(protocol)s-style placeholders
        // (its default does): fall back to the URL GLPI is configured with.
        $rootOrigin = SetupGuide::origin(self::setting($settings, 'server', 'root_url'))
            ?? SetupGuide::origin((string) $context['grafana_url']);
        if ($rootOrigin !== null && strcasecmp($rootOrigin, $browserOrigin) === 0) {
            return self::result(
                'live_allowed_origins',
                $g,
                $label,
                self::OK,
                __('Not needed: dashboards are loaded from Grafana\'s own origin.', 'grafana'),
            );
        }

        $allowed = array_filter(array_map(
            static fn(string $origin): string => rtrim(trim($origin), '/'),
            preg_split('/[\s,]+/', self::setting($settings, 'live', 'allowed_origins')) ?: [],
        ));
        foreach ($allowed as $origin) {
            if ($origin === '*' || strcasecmp($origin, $browserOrigin) === 0) {
                return self::result('live_allowed_origins', $g, $label, self::OK, implode(', ', $allowed));
            }
        }

        return self::result(
            'live_allowed_origins',
            $g,
            $label,
            self::ERROR,
            sprintf(__('Must include "%s": without it every Grafana Live websocket (live panels, streaming) fails with a bare 400.', 'grafana'), $browserOrigin),
        );
    }

    /**
     * @param array<string, array<string, string>> $settings
     * @param array<string, mixed>                 $context
     *
     * @return list<array{id: string, group: string, label: string, status: string, detail: ?string, hint: ?string}>
     */
    private static function checkJwtSettings(array $settings, array $context): array
    {
        $g = self::GROUP_SETTINGS;

        if (!self::isTrue($settings, 'auth.jwt', 'enabled')) {
            return [
                self::result(
                    'jwt_enabled',
                    $g,
                    '[auth.jwt] enabled',
                    self::ERROR,
                    __('Must be true: Grafana ignores the token in the dashboard URL, so every dashboard shows Grafana\'s login page.', 'grafana'),
                ),
                self::result(
                    'jwt_other',
                    $g,
                    '[auth.jwt] jwk_set_url, url_login, enable_login_token, username_claim, expect_claims',
                    self::SKIPPED,
                    __('Checked once [auth.jwt] is enabled.', 'grafana'),
                ),
            ];
        }
        $results = [self::result('jwt_enabled', $g, '[auth.jwt] enabled', self::OK)];

        $jwkSetUrl = self::setting($settings, 'auth.jwt', 'jwk_set_url');
        $jwksUrl   = (string) $context['jwks_url'];
        $results[] = $jwkSetUrl === $jwksUrl
            ? self::result('jwt_jwk_set_url', $g, '[auth.jwt] jwk_set_url', self::OK, $jwkSetUrl)
            : self::result(
                'jwt_jwk_set_url',
                $g,
                '[auth.jwt] jwk_set_url',
                self::ERROR,
                sprintf(__('Is "%1$s", but this GLPI publishes its keys at "%2$s".', 'grafana'), $jwkSetUrl, $jwksUrl),
            );

        foreach (
            [
                'url_login'          => __('Must be true: the plugin passes the token as the auth_token URL parameter.', 'grafana'),
                'enable_login_token' => __('Must be true, or Grafana does not keep the session the token opened and the dashboard\'s panels fail to load.', 'grafana'),
            ] as $key => $detail
        ) {
            $results[] = self::isTrue($settings, 'auth.jwt', $key)
                ? self::result('jwt_' . $key, $g, '[auth.jwt] ' . $key, self::OK)
                : self::result('jwt_' . $key, $g, '[auth.jwt] ' . $key, self::ERROR, $detail);
        }

        $usernameClaim = self::setting($settings, 'auth.jwt', 'username_claim');
        $results[]     = $usernameClaim === 'sub'
            ? self::result('jwt_username_claim', $g, '[auth.jwt] username_claim', self::OK, $usernameClaim)
            : self::result(
                'jwt_username_claim',
                $g,
                '[auth.jwt] username_claim',
                self::ERROR,
                sprintf(__('Is "%s", but the plugin puts the Grafana login in the "sub" claim.', 'grafana'), $usernameClaim),
            );

        $results[] = self::checkExpectClaims(self::setting($settings, 'auth.jwt', 'expect_claims'), $context);

        return $results;
    }

    /**
     * @param array<string, mixed> $context
     *
     * @return array{id: string, group: string, label: string, status: string, detail: ?string, hint: ?string}
     */
    private static function checkExpectClaims(string $raw, array $context): array
    {
        $g     = self::GROUP_SETTINGS;
        $label = '[auth.jwt] expect_claims';
        $claims = $raw === '' ? [] : json_decode($raw, true);

        if (!is_array($claims)) {
            return self::result('jwt_expect_claims', $g, $label, self::ERROR, sprintf(__('"%s" is not valid JSON.', 'grafana'), $raw));
        }

        if (array_key_exists('sub', $claims) && $context['auth_mode'] === 'per_user') {
            return self::result(
                'jwt_expect_claims',
                $g,
                $label,
                self::ERROR,
                __('Pins "sub": in per-user mode it changes with every GLPI user, so every user but that one is rejected. Remove it.', 'grafana'),
            );
        }

        $grafanaUrl = (string) $context['grafana_url'];
        if (array_key_exists('aud', $claims) && rtrim((string) $claims['aud'], '/') !== $grafanaUrl) {
            return self::result(
                'jwt_expect_claims',
                $g,
                $label,
                self::ERROR,
                sprintf(__('Expects "aud" = "%1$s", but the plugin issues tokens for "%2$s" (the Grafana URL).', 'grafana'), (string) $claims['aud'], $grafanaUrl),
            );
        }

        if (array_key_exists('iss', $claims) && $claims['iss'] !== Token::ISSUER) {
            return self::result(
                'jwt_expect_claims',
                $g,
                $label,
                self::ERROR,
                sprintf(__('Expects "iss" = "%1$s", but the plugin issues tokens as "%2$s".', 'grafana'), (string) $claims['iss'], Token::ISSUER),
            );
        }

        if (!array_key_exists('aud', $claims) || !array_key_exists('iss', $claims)) {
            return self::result(
                'jwt_expect_claims',
                $g,
                $label,
                self::WARNING,
                sprintf(__('Recommended: {"iss": "%1$s", "aud": "%2$s"}, so Grafana rejects tokens not issued by this plugin for this Grafana.', 'grafana'), Token::ISSUER, $grafanaUrl),
            );
        }

        return self::result('jwt_expect_claims', $g, $label, self::OK, $raw);
    }

    /**
     * @return array<string, mixed>|null
     */
    private static function loadSyncCronTask(): ?array
    {
        $task = new CronTask();
        if (!$task->getFromDBbyName(PermissionSync::class, 'syncpermissions')) {
            return null;
        }

        return $task->fields;
    }

    /**
     * "Probably this": what to check for a failed Grafana API call, from
     * cURL's error number or the HTTP status. Null when nothing more useful
     * than the raw error can be said.
     *
     * @param array<string, mixed> $lastError APIClient::getLastError()
     */
    public static function apiErrorHint(array $lastError): ?string
    {
        if ($lastError === []) {
            return null;
        }

        if (($lastError['reason'] ?? null) === 'url_not_allowed') {
            return __('GLPI only contacts URLs matching GLPI_SERVERSIDE_URL_ALLOWLIST. Its default rejects an explicit port (eg. :3000) and credentials in the URL: put Grafana behind the standard port, or extend the allow-list in config/local_define.php.', 'grafana');
        }

        $curlHints = [
            6  => __('The GLPI server cannot resolve Grafana\'s host name: check the Grafana URL for typos, and the DNS the GLPI server uses (not your computer\'s).', 'grafana'),
            7  => __('Nothing accepts connections at that address and port: check that Grafana is running, the port in the Grafana URL, and firewalls between the GLPI server and Grafana.', 'grafana'),
            28 => __('Grafana did not answer in time: usually a firewall silently dropping the connection between the GLPI server and Grafana, or the wrong address.', 'grafana'),
        ];
        $tlsErrnos = [35, 51, 53, 54, 58, 59, 60, 64, 66, 77, 80, 82, 83, 90, 91];

        $errno = (int) ($lastError['curl_errno'] ?? 0);
        if (isset($curlHints[$errno])) {
            return $curlHints[$errno];
        }
        if (in_array($errno, $tlsErrnos, true)) {
            return __('The HTTPS connection failed: the GLPI server most likely does not trust Grafana\'s certificate (self-signed, internal CA, or incomplete chain). Install the CA on the GLPI server, or fix the certificate chain Grafana\'s web server sends.', 'grafana');
        }

        $code = (int) ($lastError['http_code'] ?? 0);

        return match (true) {
            $code === 401 => __('Grafana rejected the user or password: type the password again in the Connection tab (it is never shown, so an outdated one may be saved), check that the user exists and is not disabled, and that grafana.ini does not set [auth.basic] enabled = false.', 'grafana'),
            $code === 403 => __('The user logged in but is not allowed to make this call.', 'grafana'),
            $code === 404 => __('Grafana\'s API is not at that address: the Grafana URL must be Grafana\'s base URL (including its sub-path, if it is served from one), not a dashboard or /api URL.', 'grafana'),
            $code >= 300 && $code < 400 => __('The Grafana URL answers with a redirect (to https, another host, or a login/SSO page): use the address Grafana answers on directly.', 'grafana'),
            $code >= 500 => __('A server error: Grafana itself, or a proxy/load balancer in front of it that cannot reach Grafana. Check Grafana\'s logs and that proxy\'s.', 'grafana'),
            $code >= 200 && $code < 300 => __('Something other than Grafana\'s API answered (an SSO login page, a firewall, a web server\'s default page): check that the Grafana URL points at Grafana itself.', 'grafana'),
            default => null,
        };
    }

    /**
     * @param array<string, mixed> $lastError APIClient::getLastError()
     */
    private static function errorMessage(array $lastError): string
    {
        return (string) ($lastError['exception'] ?? __('Unknown error.', 'grafana'));
    }

    /**
     * @param array<string, array<string, string>> $settings
     */
    private static function setting(array $settings, string $section, string $key): string
    {
        return trim((string) ($settings[$section][$key] ?? ''));
    }

    /**
     * @param array<string, array<string, string>> $settings
     */
    private static function isTrue(array $settings, string $section, string $key): bool
    {
        return strtolower(self::setting($settings, $section, $key)) === 'true';
    }

    /**
     * @return array{id: string, group: string, label: string, status: string, detail: ?string, hint: ?string}
     */
    private static function result(
        string $id,
        string $group,
        string $label,
        string $status,
        ?string $detail = null,
        ?string $hint = null,
    ): array {
        return [
            'id'     => $id,
            'group'  => $group,
            'label'  => $label,
            'status' => $status,
            'detail' => $detail,
            'hint'   => $hint,
        ];
    }
}
