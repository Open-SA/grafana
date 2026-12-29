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
use Session;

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
 * Every check shows up, so nothing silently goes missing: one the
 * configured mode doesn't use is NOT_APPLICABLE, one that applies but
 * couldn't run because an earlier check failed is SKIPPED — both say why.
 * The one exception: with the plugin's reverse proxy off, its checks are
 * hidden unless they found a problem (withoutUnusedProxyChecks()).
 */
final class Diagnostics
{
    public const OK      = 'ok';
    public const INFO    = 'info';
    public const WARNING = 'warning';
    public const ERROR   = 'error';
    public const SKIPPED = 'skipped';
    public const NOT_APPLICABLE = 'na';
    /** Browser-side check the page's JS hasn't run yet. */
    public const PENDING = 'pending';

    public const GROUP_GLPI     = 'glpi';
    public const GROUP_ACCOUNT  = 'account';
    public const GROUP_SETTINGS = 'settings';
    public const GROUP_SECURITY = 'security';
    public const GROUP_BROWSER  = 'browser';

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
            self::GROUP_BROWSER  => __('From this browser, through GLPI\'s web server', 'grafana'),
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
            self::PENDING => __('Running', 'grafana'),
        ];
    }

    /**
     * Tabler icon classes per status — shared by the template and the JS
     * that fills in the browser-side checks.
     *
     * @return array<string, string>
     */
    public static function getStatusIcons(): array
    {
        return [
            self::OK             => 'ti-circle-check text-success',
            self::INFO           => 'ti-info-circle text-info',
            self::WARNING        => 'ti-alert-triangle text-warning',
            self::ERROR          => 'ti-circle-x text-danger',
            self::SKIPPED        => 'ti-circle-dashed text-muted',
            self::NOT_APPLICABLE => 'ti-circle-minus text-muted',
            self::PENDING        => 'ti-hourglass text-muted',
        ];
    }

    /**
     * The HTML fragment the Diagnostics tab shows (ajax/diagnostics.php).
     *
     * @param list<array{id: string, group: string, label: string, status: string, detail: ?string, hint: ?string}> $results
     * @param array<string, mixed>|null $browser browserContext(), for the JS that runs the PENDING checks
     */
    public static function render(array $results, ?string $checkedAt = null, ?array $browser = null): string
    {
        return TemplateRenderer::getInstance()->render('@grafana/diagnostics/results.html.twig', [
            'results'       => $results,
            'groups'        => self::getGroupLabels(),
            'status_labels' => self::getStatusLabels(),
            'status_icons'  => self::getStatusIcons(),
            'checked_at'    => $checkedAt ?? date('Y-m-d H:i:s'),
            'browser'       => $browser,
        ]);
    }

    /**
     * @return list<array{id: string, group: string, label: string, status: string, detail: ?string, hint: ?string}>
     */
    public static function run(): array
    {
        $config = Config::getConfig();

        return self::withoutUnusedProxyChecks($config, self::runChecks($config));
    }

    /**
     * Rows that only matter in reverse proxy mode, hidden when it's off.
     */
    private const PROXY_ONLY_CHECKS = [
        'proxy_secret',
        'proxy_base_url',
        'proxy_embed_path',
        'proxy_settings',
        'forged_proxy_header',
        'browser_proxy_user',
        'browser_live_ws',
    ];

    /**
     * With the plugin's reverse proxy off, its checks are only noise — except
     * a problem they still find: the anti-spoofing check runs anyway, since
     * Grafana may still trust the user header (eg. [auth.proxy] left on
     * after switching back to the token-in-URL mode).
     *
     * @param array<string, mixed>                                                                    $config
     * @param list<array{id: string, group: string, label: string, status: string, detail: ?string, hint: ?string}> $results
     *
     * @return list<array{id: string, group: string, label: string, status: string, detail: ?string, hint: ?string}>
     */
    public static function withoutUnusedProxyChecks(array $config, array $results): array
    {
        if (!empty($config['proxy_enabled'])) {
            return $results;
        }

        return array_values(array_filter(
            $results,
            static fn(array $row): bool => !in_array($row['id'], self::PROXY_ONLY_CHECKS, true)
                || in_array($row['status'], [self::ERROR, self::WARNING], true),
        ));
    }

    /**
     * @param array<string, mixed> $config
     *
     * @return list<array{id: string, group: string, label: string, status: string, detail: ?string, hint: ?string}>
     */
    private static function runChecks(array $config): array
    {
        /** @var array $CFG_GLPI */
        global $CFG_GLPI;

        $jwksUrl = $CFG_GLPI['url_base'] . '/plugins/grafana/front/jwks.php';

        $results = self::checkGlpiSide($config, Config::getProxySecret(), self::loadSyncCronTask(), (string) $CFG_GLPI['url_base']);

        $grafanaUrl = (string) ($config['url'] ?? '');
        $results    = array_merge($results, self::checkGrafanaReachability(
            NetworkAccess::current(),
            $grafanaUrl,
            $grafanaUrl !== '' ? NetworkAccess::resolve($grafanaUrl) : null,
        ));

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
            self::checkBrowserSide(
                $config,
                ($config['auth_mode'] ?? 'legacy') === 'per_user'
                    ? DashboardRight::canUserViewDashboards((int) Session::getLoginUserID())
                    : null,
            ),
        );
    }

    /**
     * The checks only the admin's browser can run: a request and a Grafana
     * Live websocket through GLPI's web server, the same path a dashboard's
     * iframe takes, with the admin's own GLPI session. Rendered PENDING and
     * run by public/js/grafana.js with browserContext().
     *
     * @param array<string, mixed> $config
     * @param bool|null            $canView per-user mode: whether the admin running the checks has a
     *                                      dashboard grant (auth_check rejects them otherwise); null in legacy
     *
     * @return list<array{id: string, group: string, label: string, status: string, detail: ?string, hint: ?string}>
     */
    public static function checkBrowserSide(array $config, ?bool $canView): array
    {
        $g      = self::GROUP_BROWSER;
        $labels = [
            'browser_proxy_user' => __('Grafana\'s API answers through the embed path', 'grafana'),
            'browser_live_ws'    => __('Grafana Live websocket connects through the embed path', 'grafana'),
        ];

        $status = self::PENDING;
        $detail = null;
        if (empty($config['proxy_enabled'])) {
            $status = self::NOT_APPLICABLE;
            $detail = __('Only used in reverse proxy mode: with the token in the URL, the browser talks to Grafana directly.', 'grafana');
        } elseif (self::browserTargets($config) === null) {
            $status = self::SKIPPED;
            $detail = __('Needs a valid embed path (above).', 'grafana');
        } elseif ($canView === false) {
            $status = self::SKIPPED;
            $detail = __('You have no dashboard grant, so in per-user mode GLPI rejects your requests to Grafana by design. Run the checks as a user who can see a dashboard.', 'grafana');
        }

        $results = [];
        foreach ($labels as $id => $label) {
            $results[] = self::result($id, $g, $label, $status, $detail);
        }

        return $results;
    }

    /**
     * Where the browser-side checks go: the iframe's base (Dashboard.php),
     * plus Grafana's /api/user and Live websocket paths.
     *
     * @param array<string, mixed> $config
     *
     * @return array{user_url: string, ws_url: string}|null null without a usable embed path
     */
    public static function browserTargets(array $config): ?array
    {
        $context = SetupGuide::getContext($config, '', '');
        $base    = rtrim((string) ($config['proxy_base_url'] ?? ''), '/');
        $base    = $base !== '' ? $base : (string) $context['grafana_url'];

        if ($context['embed_path'] === null || SetupGuide::origin($base) === null) {
            return null;
        }

        $base .= $context['embed_path'];

        return [
            'user_url' => $base . '/api/user',
            'ws_url'   => (string) preg_replace('#^http#i', 'ws', $base) . '/api/live/ws',
        ];
    }

    /**
     * Everything public/js/grafana.js needs to run and report the PENDING
     * browser-side checks: where to go, which Grafana login to expect, and
     * every message already translated.
     *
     * @return array<string, mixed>|null null when there is nothing to run
     */
    public static function browserContext(): ?array
    {
        $config  = Config::getConfig();
        $targets = self::browserTargets($config);
        if (empty($config['proxy_enabled']) || $targets === null) {
            return null;
        }

        if (($config['auth_mode'] ?? 'legacy') === 'per_user') {
            $mapping  = UserMapping::getForUser((int) Session::getLoginUserID());
            $expected = $mapping['grafana_username'] ?? null;
        } else {
            $expected = (string) ($config['username'] ?? '');
        }

        return $targets + [
            'expected_login' => $expected,
            'status_icons'   => self::getStatusIcons(),
            'status_labels'  => self::getStatusLabels(),
            'messages'       => self::getBrowserMessages(),
        ];
    }

    /**
     * Translated texts for the browser-side checks, keyed by outcome
     * (see grafanaClassifyProxyAnswer() in public/js/grafana.js). Each
     * outcome has a detail ("…") and, where useful, a hint ("…_hint").
     *
     * @return array<string, string>
     */
    public static function getBrowserMessages(): array
    {
        $noLocation = __('The embed path\'s location is probably missing from GLPI\'s web server config (or it was not reloaded), so GLPI answered instead of Grafana. Compare it with the Setup guide.', 'grafana');

        return [
            'summary_problems' => __('Errors: %1$d — warnings: %2$d.', 'grafana'),
            'summary_ok'       => __('No problems found.', 'grafana'),

            'user_ok'               => __('Reached Grafana as "%s".', 'grafana'),
            'user_ok_new'           => __('Reached Grafana as "%s". GLPI had not linked you to a Grafana account yet: it did now (creating it if needed), as opening a dashboard would.', 'grafana'),
            'user_mismatch'         => __('Reached Grafana, but as "%1$s" instead of "%2$s".', 'grafana'),
            'user_mismatch_hint'    => __('Another user value reached Grafana: check that grafana-auth.conf clears X-WEBAUTH-USER before setting it from auth_check.', 'grafana'),
            'cross_origin'          => __('The proxy base URL is on another origin than this page, so the browser cannot read its answer from here. Open %s in a new tab: it should show your Grafana user as JSON.', 'grafana'),
            'redirect'              => __('Redirected instead of reaching Grafana\'s API.', 'grafana'),
            'redirect_hint'         => $noLocation,
            'not_grafana'           => __('Answered (HTTP %d), but not by Grafana\'s API.', 'grafana'),
            'not_grafana_hint'      => $noLocation,
            'grafana_404'           => __('Grafana answered "not found": the request reached it under the wrong path.', 'grafana'),
            'grafana_404_hint'      => __('Check the rewrite in the embed path\'s location (it must strip the embed path), and that the embed path there matches the one set in this plugin.', 'grafana'),
            'auth_401'              => __('GLPI\'s web server rejected the request (HTTP 401): auth_check.php did not see your GLPI session.', 'grafana'),
            'auth_401_hint'         => __('The proxy base URL must be on the same host as GLPI, so the browser sends GLPI\'s session cookie with it. Every rejection is logged in the plugin\'s grafana-errors.log, with its reason.', 'grafana'),
            'auth_403'              => __('GLPI\'s web server rejected the request (HTTP 403): auth_check.php refused your user.', 'grafana'),
            'auth_403_hint'         => __('Per-user mode: your Grafana account could not be created or adopted; legacy mode: no Grafana user is configured. grafana-errors.log has the exact reason.', 'grafana'),
            'grafana_rejected'      => __('Grafana received the request but did not accept the user GLPI\'s web server sent (HTTP %d).', 'grafana'),
            'grafana_rejected_hint' => __('Usually the shared secret: the value in grafana-auth.conf (GLPI side) and the one in the Grafana-side web server config must be identical — after regenerating it, both must be updated. Also check [auth.proxy] in the settings above.', 'grafana'),
            'server_error'          => __('GLPI\'s web server failed (HTTP 500).', 'grafana'),
            'server_error_hint'     => __('With auth_request this usually means auth_check.php itself could not run: check the internal auth_check.php location (PHP-FPM address, SCRIPT_FILENAME) and the web server\'s error.log.', 'grafana'),
            'gateway'               => __('GLPI\'s web server could not reach Grafana (HTTP %d).', 'grafana'),
            'gateway_hint'          => __('Check the address in grafana-upstream.conf: it is how that web server reaches Grafana, not necessarily the public Grafana URL.', 'grafana'),
            'unexpected'            => __('Unexpected answer (HTTP %d).', 'grafana'),
            'network'               => __('The request failed before any answer (%s).', 'grafana'),
            'network_hint'          => __('Mixed content (an http URL on an https page), DNS, or a certificate problem: open the URL in a new tab to see the browser\'s own error.', 'grafana'),

            'ws_ok'          => __('Connected.', 'grafana'),
            'ws_failed'      => __('Refused or closed before connecting (browsers do not expose the reason to the page).', 'grafana'),
            'ws_failed_hint' => __('In order: [live] allowed_origins (settings above); the embed path\'s /api/live/ location must forward Upgrade and Connection; any other proxy in front (eg. Nginx Proxy Manager) must pass them through too. The browser console shows the handshake\'s status.', 'grafana'),
            'ws_timeout'     => __('No answer after %d seconds.', 'grafana'),
            'ws_skipped'     => __('Needs the API request above to work first.', 'grafana'),
        ];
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
     * Where the browser loads dashboards from in proxy mode. It has to be
     * GLPI's own web server: that is where the embed locations live and
     * where the browser sends the GLPI session cookie auth_check needs.
     *
     * @param array<string, mixed> $context    SetupGuide::getContext()
     * @param string|null          $glpiOrigin GLPI's own origin, null if unknown
     *
     * @return array{id: string, group: string, label: string, status: string, detail: ?string, hint: ?string}
     */
    private static function checkProxyBaseUrl(array $context, ?string $glpiOrigin): array
    {
        $g     = self::GROUP_GLPI;
        $label = __('Proxy base URL', 'grafana');
        $hint  = $glpiOrigin !== null
            ? sprintf(__('Set it to GLPI\'s URL (%s) in the Connection tab.', 'grafana'), $glpiOrigin)
            : null;

        if (!$context['proxy_base_url_set']) {
            return self::result(
                'proxy_base_url',
                $g,
                $label,
                self::WARNING,
                __('Empty: dashboards are loaded from the Grafana URL plus the embed path, instead of from GLPI\'s own web server.', 'grafana'),
                $hint,
            );
        }

        $browserOrigin = (string) $context['browser_origin'];
        if ($glpiOrigin === null || strcasecmp($browserOrigin, $glpiOrigin) === 0) {
            return self::result('proxy_base_url', $g, $label, self::OK, $browserOrigin);
        }

        return self::result(
            'proxy_base_url',
            $g,
            $label,
            self::WARNING,
            sprintf(__('Dashboards are loaded from %1$s, not from GLPI (%2$s): unless that web server also serves GLPI, the browser does not send it the GLPI session and dashboard requests skip GLPI\'s embed locations.', 'grafana'), $browserOrigin, $glpiOrigin),
            $hint,
        );
    }

    /**
     * @param array<string, mixed>       $config
     * @param array<string, mixed>|null  $cronTask syncpermissions' glpi_crontasks row, null if not registered
     * @param string                     $glpiUrl  GLPI's own URL ($CFG_GLPI['url_base']), '' if unknown
     *
     * @return list<array{id: string, group: string, label: string, status: string, detail: ?string, hint: ?string}>
     */
    public static function checkGlpiSide(array $config, string $proxySecret, ?array $cronTask, string $glpiUrl = ''): array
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

            $results[] = self::checkProxyBaseUrl($context, SetupGuide::origin($glpiUrl));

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
     * Whether GLPI 12's HTTP client may reach Grafana: its outbound proxy and
     * the private network restriction (see NetworkAccess).
     *
     * @param array{context: string, context_allowed: bool, outbound_proxy: ?string, proxy_excluded: bool, via_proxy: bool, ...} $network NetworkAccess::describe()
     * @param list<string>|null $ips Grafana's addresses as resolved by the GLPI server, null if they couldn't be
     *
     * @return list<array{id: string, group: string, label: string, status: string, detail: ?string, hint: ?string}>
     */
    public static function checkGrafanaReachability(array $network, string $grafanaUrl, ?array $ips): array
    {
        $g          = self::GROUP_GLPI;
        $proxyLabel = __('GLPI\'s outbound proxy', 'grafana');
        $netLabel   = __('Private network access', 'grafana');
        $private    = $ips === null ? [] : array_values(array_filter($ips, [NetworkAccess::class, 'isPrivateIp']));
        $exclusionHint = __('Exclude "Grafana" in Setup > General > System > Proxy exclusions so GLPI connects to it directly.', 'grafana');

        if ($network['outbound_proxy'] === null) {
            $proxy = self::result('outbound_proxy', $g, $proxyLabel, self::OK, __('None configured: GLPI connects to Grafana directly.', 'grafana'));
        } elseif ($network['proxy_excluded']) {
            $proxy = self::result(
                'outbound_proxy',
                $g,
                $proxyLabel,
                self::OK,
                sprintf(__('%s is configured, but "Grafana" is in its exclusions: GLPI connects to Grafana directly.', 'grafana'), $network['outbound_proxy']),
            );
        } else {
            $proxy = self::result(
                'outbound_proxy',
                $g,
                $proxyLabel,
                // Fine for a Grafana on the Internet, unlikely to work for an internal one.
                $private !== [] ? self::WARNING : self::INFO,
                sprintf(__('Requests to Grafana go through %s.', 'grafana'), $network['outbound_proxy']),
                $private !== [] ? $exclusionHint : null,
            );
        }

        if ($network['via_proxy']) {
            $net = self::result(
                'private_network',
                $g,
                $netLabel,
                self::NOT_APPLICABLE,
                __('Requests go through GLPI\'s outbound proxy, which GLPI trusts to filter destinations: the private network restriction does not apply.', 'grafana'),
            );
        } elseif (trim($grafanaUrl) === '') {
            $net = self::result('private_network', $g, $netLabel, self::SKIPPED, __('Needs the Grafana URL (Connection tab).', 'grafana'));
        } elseif ($network['context_allowed']) {
            $net = self::result(
                'private_network',
                $g,
                $netLabel,
                self::OK,
                sprintf(__('%s is allowed in GLPI_SERVERSIDE_URL_ALLOWED_PRIVATE_NETWORKS_CONTEXTS.', 'grafana'), $network['context']),
            );
        } elseif ($ips === null) {
            $net = self::result(
                'private_network',
                $g,
                $netLabel,
                self::SKIPPED,
                __('The GLPI server could not resolve Grafana\'s host name, so whether it is on a private network is unknown.', 'grafana'),
                self::apiErrorHint(['transport' => APIClient::TRANSPORT_DNS]),
            );
        } elseif ($private !== []) {
            $net = self::result(
                'private_network',
                $g,
                $netLabel,
                self::ERROR,
                sprintf(__('Grafana resolves to %s, a private network or loopback address: GLPI refuses to connect to it.', 'grafana'), implode(', ', $private)),
                self::apiErrorHint(['transport' => APIClient::TRANSPORT_BLOCKED]),
            );
        } else {
            $net = self::result(
                'private_network',
                $g,
                $netLabel,
                self::OK,
                sprintf(__('Grafana resolves to %s, a public address: no exception needed.', 'grafana'), implode(', ', $ips)),
            );
        }

        return [$proxy, $net];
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
     * "Probably this": what to check for a failed Grafana API call, from the
     * kind of transport failure (APIClient::classifyTransportError()) or the
     * HTTP status. Null when nothing more useful than the raw error can be said.
     *
     * @param array<string, mixed> $lastError APIClient::getLastError()
     */
    public static function apiErrorHint(array $lastError): ?string
    {
        if ($lastError === []) {
            return null;
        }

        $transportHints = [
            APIClient::TRANSPORT_BLOCKED => __('GLPI refuses server-side requests to private networks and loopback (localhost, 10.x, 172.16-31.x, 192.168.x, …) by default. If Grafana is on one, allow the plugin in config/local_define.php: see the Setup guide tab.', 'grafana'),
            APIClient::TRANSPORT_DNS     => __('The GLPI server cannot resolve Grafana\'s host name: check the Grafana URL for typos, and the DNS the GLPI server uses (not your computer\'s).', 'grafana'),
            APIClient::TRANSPORT_CONNECT => __('Nothing accepts connections at that address and port: check that Grafana is running, the port in the Grafana URL, and firewalls between the GLPI server and Grafana.', 'grafana'),
            APIClient::TRANSPORT_TIMEOUT => __('Grafana did not answer in time: usually a firewall silently dropping the connection between the GLPI server and Grafana, or the wrong address.', 'grafana'),
            APIClient::TRANSPORT_TLS     => __('The HTTPS connection failed: the GLPI server most likely does not trust Grafana\'s certificate (self-signed, internal CA, or incomplete chain). Install the CA on the GLPI server, or fix the certificate chain Grafana\'s web server sends.', 'grafana'),
        ];

        $transport = $lastError['transport'] ?? null;
        if (is_string($transport) && isset($transportHints[$transport])) {
            return $transportHints[$transport];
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
