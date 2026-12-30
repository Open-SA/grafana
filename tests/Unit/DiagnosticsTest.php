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

namespace GlpiPlugin\Grafana\Tests\Unit;

use CronTask;
use GlpiPlugin\Grafana\APIClient;
use GlpiPlugin\Grafana\Diagnostics;
use GlpiPlugin\Grafana\NetworkAccess;
use PHPUnit\Framework\TestCase;

/**
 * The settings checks must ask for exactly what the Setup guide's
 * grafana.ini blocks generate — if one of those blocks changes, the
 * matching rule here (and in Diagnostics) has to follow.
 */
final class DiagnosticsTest extends TestCase
{
    private const SECRET = '0123456789abcdef0123456789abcdef0123456789abcdef0123456789abcdef';
    private const JWKS   = 'https://glpi.example.com/plugins/grafana/front/jwks.php';

    private static function config(array $overrides = []): array
    {
        return $overrides + [
            'url'              => 'https://grafana.example.com/',
            'username'         => 'glpi',
            'password'         => 'encrypted',
            'proxy_base_url'   => 'https://glpi.example.com/',
            'proxy_embed_path' => '/embed',
            'proxy_enabled'    => 1,
            'auth_mode'        => 'per_user',
        ];
    }

    private static function cron(array $overrides = []): array
    {
        return $overrides + ['state' => CronTask::STATE_WAITING, 'lastrun' => '2026-12-16 10:00:00'];
    }

    private static function admin(): array
    {
        return ['login' => 'glpi', 'isGrafanaAdmin' => true];
    }

    /**
     * Mirrors templates/setup/grafana_ini/proxy.html.twig.
     */
    private static function proxySettings(array $overrides = []): array
    {
        return array_replace_recursive([
            'security'   => ['allow_embedding' => 'true'],
            'auth.proxy' => [
                'enabled'         => 'true',
                'header_name'     => 'X-WEBAUTH-USER',
                'header_property' => 'username',
                'auto_sign_up'    => 'false',
                'whitelist'       => '127.0.0.1, ::1',
            ],
            'live'   => ['allowed_origins' => 'https://glpi.example.com'],
            'server' => ['root_url' => 'https://grafana.example.com/'],
        ], $overrides);
    }

    /**
     * Mirrors templates/setup/grafana_ini/jwt.html.twig.
     */
    private static function jwtSettings(array $overrides = []): array
    {
        return array_replace_recursive([
            'security' => ['allow_embedding' => 'true'],
            'auth.jwt' => [
                'enabled'            => 'true',
                'enable_login_token' => 'true',
                'header_name'        => 'X-JWT-Assertion',
                'username_claim'     => 'sub',
                'url_login'          => 'true',
                'jwk_set_url'        => self::JWKS,
                'expect_claims'      => '{"iss": "glpi_plugin", "aud": "https://grafana.example.com"}',
            ],
        ], $overrides);
    }

    /**
     * @param list<array{id: string, status: string}> $results
     *
     * @return array<string, string> id => status
     */
    private static function statuses(array $results): array
    {
        return array_column($results, 'status', 'id');
    }

    /**
     * @param list<array{id: string, detail: ?string}> $results
     */
    private static function detail(array $results, string $id): string
    {
        return (string) (array_column($results, 'detail', 'id')[$id] ?? '');
    }

    public function testGlpiSideAllGoodInProxyPerUserMode(): void
    {
        $this->assertSame([
            'connection_config' => Diagnostics::OK,
            'proxy_mode'        => Diagnostics::OK,
            'proxy_secret'      => Diagnostics::OK,
            'proxy_base_url'    => Diagnostics::OK,
            'proxy_embed_path'  => Diagnostics::OK,
            'sync_crontask'     => Diagnostics::OK,
        ], self::statuses(Diagnostics::checkGlpiSide(self::config(), self::SECRET, self::cron())));
    }

    public function testGlpiSideReportsMissingConnectionSettings(): void
    {
        $results = Diagnostics::checkGlpiSide(self::config(['password' => '']), self::SECRET, self::cron());

        $this->assertSame(Diagnostics::ERROR, self::statuses($results)['connection_config']);
        $this->assertStringContainsString('password', self::detail($results, 'connection_config'));
    }

    public function testGlpiSideProxyProblems(): void
    {
        $statuses = self::statuses(Diagnostics::checkGlpiSide(
            self::config(['proxy_base_url' => '', 'proxy_embed_path' => '']),
            '',
            self::cron(),
        ));

        $this->assertSame(Diagnostics::ERROR, $statuses['proxy_secret']);
        $this->assertSame(Diagnostics::WARNING, $statuses['proxy_base_url']);
        $this->assertSame(Diagnostics::ERROR, $statuses['proxy_embed_path']);

        $unsafe = self::statuses(Diagnostics::checkGlpiSide(self::config(['proxy_embed_path' => '/em bed']), self::SECRET, self::cron()));
        $this->assertSame(Diagnostics::WARNING, $unsafe['proxy_embed_path']);
    }

    public function testGlpiSideProxyBaseUrlMustBeGlpi(): void
    {
        $glpi = 'https://glpi.example.com/glpi';

        $same = Diagnostics::checkGlpiSide(self::config(['proxy_base_url' => 'https://GLPI.example.com']), self::SECRET, self::cron(), $glpi);
        $this->assertSame(Diagnostics::OK, self::statuses($same)['proxy_base_url']);

        // The production mistake: the proxy base URL pointing at Grafana.
        $grafana = Diagnostics::checkGlpiSide(self::config(['proxy_base_url' => 'https://grafana.example.com']), self::SECRET, self::cron(), $glpi);
        $this->assertSame(Diagnostics::WARNING, self::statuses($grafana)['proxy_base_url']);
        $this->assertStringContainsString('https://grafana.example.com', self::detail($grafana, 'proxy_base_url'));
        $hint = (string) array_column($grafana, 'hint', 'id')['proxy_base_url'];
        $this->assertStringContainsString('https://glpi.example.com', $hint);

        $empty = Diagnostics::checkGlpiSide(self::config(['proxy_base_url' => '']), self::SECRET, self::cron(), $glpi);
        $this->assertSame(Diagnostics::WARNING, self::statuses($empty)['proxy_base_url']);
        $this->assertNotNull(array_column($empty, 'hint', 'id')['proxy_base_url']);

        // Unknown GLPI URL: nothing to compare against.
        $unknown = Diagnostics::checkGlpiSide(self::config(['proxy_base_url' => 'https://grafana.example.com']), self::SECRET, self::cron());
        $this->assertSame(Diagnostics::OK, self::statuses($unknown)['proxy_base_url']);
    }

    public function testGlpiSideWithoutProxyAndInLegacyMode(): void
    {
        $statuses = self::statuses(Diagnostics::checkGlpiSide(
            self::config(['proxy_enabled' => 0, 'auth_mode' => 'legacy']),
            self::SECRET,
            null,
        ));

        // Every check still shows up, saying it doesn't apply.
        $this->assertSame([
            'connection_config' => Diagnostics::OK,
            'proxy_mode'        => Diagnostics::INFO,
            'proxy_secret'      => Diagnostics::NOT_APPLICABLE,
            'proxy_base_url'    => Diagnostics::NOT_APPLICABLE,
            'proxy_embed_path'  => Diagnostics::NOT_APPLICABLE,
            'sync_crontask'     => Diagnostics::NOT_APPLICABLE,
        ], $statuses);
    }

    public function testSyncCronTaskStates(): void
    {
        $this->assertSame(Diagnostics::ERROR, Diagnostics::checkSyncCronTask(null)['status']);
        $this->assertSame(Diagnostics::ERROR, Diagnostics::checkSyncCronTask(self::cron(['state' => CronTask::STATE_DISABLE]))['status']);
        $this->assertSame(Diagnostics::WARNING, Diagnostics::checkSyncCronTask(self::cron(['lastrun' => null]))['status']);

        $ok = Diagnostics::checkSyncCronTask(self::cron());
        $this->assertSame(Diagnostics::OK, $ok['status']);
        $this->assertStringContainsString('2026-12-16 10:00:00', (string) $ok['detail']);
    }

    public function testGrafanaAccount(): void
    {
        $failed = Diagnostics::checkGrafanaAccount(self::config(), null, 'Connection refused');
        $this->assertSame(['api_login' => Diagnostics::ERROR, 'grafana_admin' => Diagnostics::SKIPPED], self::statuses($failed));
        $this->assertSame('Connection refused', self::detail($failed, 'api_login'));

        $notAdmin = ['login' => 'glpi', 'isGrafanaAdmin' => false];
        $this->assertSame(
            ['api_login' => Diagnostics::OK, 'grafana_admin' => Diagnostics::ERROR],
            self::statuses(Diagnostics::checkGrafanaAccount(self::config(), $notAdmin, null)),
        );

        // Legacy mode doesn't need Grafana Admin at all.
        $this->assertSame(
            ['api_login' => Diagnostics::OK, 'grafana_admin' => Diagnostics::NOT_APPLICABLE],
            self::statuses(Diagnostics::checkGrafanaAccount(self::config(['auth_mode' => 'legacy']), $notAdmin, null)),
        );
    }

    public function testEveryGrafanaCheckShowsUpWithoutConnection(): void
    {
        $perUser = Diagnostics::checksWithoutConnection(self::config());
        $this->assertSame([
            'api_login'           => Diagnostics::SKIPPED,
            'grafana_admin'       => Diagnostics::SKIPPED,
            'settings_read'       => Diagnostics::SKIPPED,
            'forged_proxy_header' => Diagnostics::SKIPPED,
        ], self::statuses($perUser));
        $this->assertStringContainsString('Connection tab', self::detail($perUser, 'forged_proxy_header'));

        $legacy = self::statuses(Diagnostics::checksWithoutConnection(self::config(['auth_mode' => 'legacy'])));
        $this->assertSame(Diagnostics::NOT_APPLICABLE, $legacy['grafana_admin']);
    }

    public function testSettingsAreSkippedWithoutGrafanaAdmin(): void
    {
        $this->assertSame(
            ['settings_read' => Diagnostics::SKIPPED],
            self::statuses(Diagnostics::checkGrafanaSettings(self::config(), null, null, null, self::JWKS)),
        );
        $this->assertSame(
            ['settings_read' => Diagnostics::SKIPPED],
            self::statuses(Diagnostics::checkGrafanaSettings(self::config(), ['login' => 'glpi', 'isGrafanaAdmin' => false], null, null, self::JWKS)),
        );
        $this->assertSame(
            ['settings_read' => Diagnostics::WARNING],
            self::statuses(Diagnostics::checkGrafanaSettings(self::config(), self::admin(), null, '403 Forbidden', self::JWKS)),
        );
    }

    public function testProxySettingsMatchingTheSetupGuide(): void
    {
        $statuses = self::statuses(Diagnostics::checkGrafanaSettings(self::config(), self::admin(), self::proxySettings(), null, self::JWKS));

        $this->assertSame([
            'allow_embedding'       => Diagnostics::OK,
            'proxy_enabled'         => Diagnostics::OK,
            'proxy_header_name'     => Diagnostics::OK,
            'proxy_header_property' => Diagnostics::OK,
            'proxy_auto_sign_up'    => Diagnostics::OK,
            'proxy_whitelist'       => Diagnostics::OK,
            'live_allowed_origins'  => Diagnostics::OK,
            'jwt_settings'          => Diagnostics::NOT_APPLICABLE,
        ], $statuses);
    }

    public function testProxySettingsProblems(): void
    {
        $statuses = self::statuses(Diagnostics::checkGrafanaSettings(self::config(), self::admin(), self::proxySettings([
            'security'   => ['allow_embedding' => 'false'],
            'auth.proxy' => ['header_name' => 'X-Forwarded-User', 'header_property' => 'email', 'auto_sign_up' => 'true', 'whitelist' => ''],
            'live'       => ['allowed_origins' => ''],
        ]), null, self::JWKS));

        $this->assertSame(Diagnostics::ERROR, $statuses['allow_embedding']);
        $this->assertSame(Diagnostics::ERROR, $statuses['proxy_header_name']);
        $this->assertSame(Diagnostics::ERROR, $statuses['proxy_header_property']);
        $this->assertSame(Diagnostics::WARNING, $statuses['proxy_auto_sign_up']);
        $this->assertSame(Diagnostics::WARNING, $statuses['proxy_whitelist']);
        $this->assertSame(Diagnostics::ERROR, $statuses['live_allowed_origins']);

        // With [auth.proxy] off the rest of that section waits ([live] doesn't depend on it).
        $off = self::statuses(Diagnostics::checkGrafanaSettings(self::config(), self::admin(), self::proxySettings([
            'auth.proxy' => ['enabled' => 'false'],
        ]), null, self::JWKS));
        $this->assertSame([
            'allow_embedding'      => Diagnostics::OK,
            'proxy_enabled'        => Diagnostics::ERROR,
            'proxy_other'          => Diagnostics::SKIPPED,
            'live_allowed_origins' => Diagnostics::OK,
            'jwt_settings'         => Diagnostics::NOT_APPLICABLE,
        ], $off);
    }

    public function testLiveAllowedOrigins(): void
    {
        $check = static fn(array $config, array $settings): string => self::statuses(
            Diagnostics::checkGrafanaSettings(self::config($config), self::admin(), self::proxySettings($settings), null, self::JWKS),
        )['live_allowed_origins'];

        $this->assertSame(Diagnostics::OK, $check([], ['live' => ['allowed_origins' => '*']]));
        $this->assertSame(Diagnostics::OK, $check([], ['live' => ['allowed_origins' => 'https://other.example.com, https://GLPI.example.com/']]));
        $this->assertSame(Diagnostics::ERROR, $check([], ['live' => ['allowed_origins' => 'https://other.example.com']]));

        // Loaded from Grafana's own origin: allowed_origins isn't needed.
        $this->assertSame(Diagnostics::OK, $check(['proxy_base_url' => ''], ['live' => ['allowed_origins' => '']]));

        // root_url still holding Grafana's placeholders falls back to the plugin's Grafana URL.
        $this->assertSame(Diagnostics::ERROR, $check([], [
            'live'   => ['allowed_origins' => ''],
            'server' => ['root_url' => '%(protocol)s://%(domain)s:%(http_port)s/'],
        ]));
    }

    public function testJwtSettingsMatchingTheSetupGuide(): void
    {
        $statuses = self::statuses(Diagnostics::checkGrafanaSettings(self::config(['proxy_enabled' => 0]), self::admin(), self::jwtSettings(), null, self::JWKS));

        $this->assertSame([
            'allow_embedding'         => Diagnostics::OK,
            'jwt_enabled'             => Diagnostics::OK,
            'jwt_jwk_set_url'         => Diagnostics::OK,
            'jwt_url_login'           => Diagnostics::OK,
            'jwt_enable_login_token'  => Diagnostics::OK,
            'jwt_username_claim'      => Diagnostics::OK,
            'jwt_expect_claims'       => Diagnostics::OK,
            'proxy_settings'          => Diagnostics::NOT_APPLICABLE,
        ], $statuses);
    }

    public function testJwtSettingsProblems(): void
    {
        $statuses = self::statuses(Diagnostics::checkGrafanaSettings(self::config(['proxy_enabled' => 0]), self::admin(), self::jwtSettings([
            'auth.jwt' => [
                'jwk_set_url'        => 'https://old-glpi.example.com/plugins/grafana/front/jwks.php',
                'url_login'          => 'false',
                'enable_login_token' => 'false',
                'username_claim'     => 'email',
            ],
        ]), null, self::JWKS));

        $this->assertSame(Diagnostics::ERROR, $statuses['jwt_jwk_set_url']);
        $this->assertSame(Diagnostics::ERROR, $statuses['jwt_url_login']);
        $this->assertSame(Diagnostics::ERROR, $statuses['jwt_enable_login_token']);
        $this->assertSame(Diagnostics::ERROR, $statuses['jwt_username_claim']);

        $off = self::statuses(Diagnostics::checkGrafanaSettings(self::config(['proxy_enabled' => 0]), self::admin(), self::jwtSettings([
            'auth.jwt' => ['enabled' => 'false'],
        ]), null, self::JWKS));
        $this->assertSame([
            'allow_embedding' => Diagnostics::OK,
            'jwt_enabled'     => Diagnostics::ERROR,
            'jwt_other'       => Diagnostics::SKIPPED,
            'proxy_settings'  => Diagnostics::NOT_APPLICABLE,
        ], $off);
    }

    public function testRenderedFragment(): void
    {
        $results = array_merge(
            Diagnostics::checkGlpiSide(self::config(['proxy_embed_path' => '/<b>x</b>']), self::SECRET, self::cron()),
            Diagnostics::checkGrafanaAccount(self::config(), null, '<script>alert(1)</script>'),
        );
        $html = Diagnostics::render($results, '2026-12-16 10:00:00');

        // The JS only inserts a fragment carrying this marker.
        $this->assertStringContainsString('data-grafana-diagnostics', $html);
        $this->assertStringContainsString('Errors: 1 — warnings: 1.', $html);
        $this->assertStringContainsString('2026-12-16 10:00:00', $html);

        // Details come from config values and Grafana's answers: escaped.
        $this->assertStringNotContainsString('<script>', $html);
        $this->assertStringContainsString('&lt;script&gt;', $html);
        $this->assertStringNotContainsString('<b>x</b>', $html);

        $this->assertStringContainsString('data-diagnostic="api_login" data-status="error"', $html);
        $this->assertStringContainsString('GLPI side', $html);
        $this->assertStringContainsString('Grafana account', $html);
        // No settings results: its heading isn't shown.
        $this->assertStringNotContainsString('grafana.ini', $html);

        $this->assertStringContainsString('No problems found.', Diagnostics::render(
            Diagnostics::checkGlpiSide(self::config(), self::SECRET, self::cron()),
        ));
    }

    public function testApiErrorHints(): void
    {
        $this->assertNull(Diagnostics::apiErrorHint([]));
        $this->assertNull(Diagnostics::apiErrorHint(['exception' => 'something odd']));

        $hints = [
            'local_define.php'              => ['transport' => APIClient::TRANSPORT_BLOCKED],
            'resolve'                       => ['transport' => APIClient::TRANSPORT_DNS],
            'accepts connections'           => ['transport' => APIClient::TRANSPORT_CONNECT],
            'did not answer in time'        => ['transport' => APIClient::TRANSPORT_TIMEOUT],
            'certificate'                   => ['transport' => APIClient::TRANSPORT_TLS],
            '[auth.basic]'                  => ['transport' => null, 'http_code' => 401],
            'base URL'                      => ['http_code' => 404],
            'redirect'                      => ['http_code' => 302],
            'proxy/load balancer'           => ['http_code' => 502],
            'SSO login page'                => ['http_code' => 200],
        ];
        foreach ($hints as $expected => $lastError) {
            $this->assertStringContainsString($expected, (string) Diagnostics::apiErrorHint($lastError), json_encode($lastError));
        }

        // The hint reaches the login result.
        $failed = Diagnostics::checkGrafanaAccount(self::config(), null, 'Unauthorized', 'Check the password.');
        $this->assertSame('Check the password.', array_column($failed, 'hint', 'id')['api_login']);
    }

    /**
     * @param list<string>|null $ips
     *
     * @return array<string, array{status: string, detail: ?string, hint: ?string}>
     */
    private static function reachability(array $contexts, string $proxy, array $exclusions, ?array $ips, string $url = 'http://grafana.internal:3000'): array
    {
        $rows = Diagnostics::checkGrafanaReachability(NetworkAccess::describe($contexts, $proxy, 3128, $exclusions), $url, $ips);

        return array_column($rows, null, 'id');
    }

    public function testGrafanaReachability(): void
    {
        // Core defaults, internal Grafana: refused, pointing at the guide.
        $rows = self::reachability(['Agent', 'Auth'], '', [], ['10.0.0.5']);
        $this->assertSame(Diagnostics::OK, $rows['outbound_proxy']['status']);
        $this->assertSame(Diagnostics::ERROR, $rows['private_network']['status']);
        $this->assertStringContainsString('10.0.0.5', (string) $rows['private_network']['detail']);
        $this->assertStringContainsString('Setup guide', (string) $rows['private_network']['hint']);

        // Public Grafana: nothing to allow.
        $this->assertSame(Diagnostics::OK, self::reachability(['Agent'], '', [], ['8.8.8.8'])['private_network']['status']);

        // Context allowed: OK whatever the address.
        $this->assertSame(Diagnostics::OK, self::reachability([NetworkAccess::CONTEXT], '', [], ['127.0.0.1'])['private_network']['status']);

        // Unresolvable host, no Grafana URL.
        $this->assertSame(Diagnostics::SKIPPED, self::reachability([], '', [], null)['private_network']['status']);
        $this->assertSame(Diagnostics::SKIPPED, self::reachability([], '', [], null, '')['private_network']['status']);
    }

    public function testGrafanaReachabilityThroughGlpisOutboundProxy(): void
    {
        // Internal Grafana through the proxy: warn, suggest the exclusion; no private network check.
        $internal = self::reachability([], 'proxy.example.com', [], ['10.0.0.5']);
        $this->assertSame(Diagnostics::WARNING, $internal['outbound_proxy']['status']);
        $this->assertStringContainsString('Proxy exclusions', (string) $internal['outbound_proxy']['hint']);
        $this->assertSame(Diagnostics::NOT_APPLICABLE, $internal['private_network']['status']);

        // Public Grafana through the proxy: just informative.
        $this->assertSame(Diagnostics::INFO, self::reachability([], 'proxy.example.com', [], ['8.8.8.8'])['outbound_proxy']['status']);

        // Excluded: direct connection, so the private network check applies again.
        $excluded = self::reachability([], 'proxy.example.com', [NetworkAccess::CONTEXT], ['10.0.0.5']);
        $this->assertSame(Diagnostics::OK, $excluded['outbound_proxy']['status']);
        $this->assertSame(Diagnostics::ERROR, $excluded['private_network']['status']);
    }

    public function testCronNeverRunHintDependsOnMode(): void
    {
        $internal = Diagnostics::checkSyncCronTask(self::cron(['lastrun' => null, 'mode' => CronTask::MODE_INTERNAL]));
        $external = Diagnostics::checkSyncCronTask(self::cron(['lastrun' => null, 'mode' => CronTask::MODE_EXTERNAL]));

        $this->assertStringContainsString('"GLPI" mode', (string) $internal['hint']);
        $this->assertStringContainsString('system cron', (string) $external['hint']);
    }

    public function testRenderedHints(): void
    {
        $broken = Diagnostics::checkGrafanaSettings(self::config(), self::admin(), self::proxySettings([
            'security' => ['allow_embedding' => 'false'],
        ]), null, self::JWKS);
        $html = Diagnostics::render(array_merge(
            Diagnostics::checkGrafanaAccount(self::config(), null, 'Unauthorized', 'Type the <password> again.'),
            $broken,
        ));

        $this->assertStringContainsString('ti-bulb', $html);
        $this->assertStringContainsString('Type the &lt;password&gt; again.', $html);
        // Settings problems point to the usual "grafana.ini looks right" causes.
        $this->assertStringContainsString('GF_&lt;SECTION&gt;_&lt;KEY&gt;', $html);
        $this->assertStringContainsString('data-grafana-open-tab="setup"', $html);

        // …but not when the settings couldn't be read at all.
        $unread = Diagnostics::render(Diagnostics::checkGrafanaSettings(self::config(), self::admin(), null, '403 Forbidden', self::JWKS));
        $this->assertStringNotContainsString('GF_&lt;SECTION&gt;', $unread);
    }

    public function testForgedProxyHeader(): void
    {
        $check = static fn(?array $probe, array $config = []): array => Diagnostics::checkForgedProxyHeader(
            self::config($config),
            $probe,
            'X-WEBAUTH-USER',
            'glpi',
        );

        $accepted = $check(['http_code' => 200, 'login' => 'glpi']);
        $this->assertSame(Diagnostics::ERROR, $accepted['status']);
        $this->assertSame(Diagnostics::GROUP_SECURITY, $accepted['group']);
        $this->assertStringContainsString('CRITICAL', (string) $accepted['detail']);
        $this->assertStringContainsString('Grafana-side web server', (string) $accepted['hint']);

        // Proxy off in the plugin but trusted by Grafana: the fix is turning it off there.
        $leftOver = $check(['http_code' => 200, 'login' => 'glpi'], ['proxy_enabled' => 0]);
        $this->assertStringContainsString('[auth.proxy] enabled = false', (string) $leftOver['hint']);

        foreach ([401, 403, 302, 407] as $code) {
            $rejected = $check(['http_code' => $code, 'login' => null]);
            $this->assertSame(Diagnostics::OK, $rejected['status'], (string) $code);
            // Honest about what was tested.
            $this->assertStringContainsString('https://grafana.example.com', (string) $rejected['detail']);
        }

        // Logged in, but not as the forged user (anonymous access): the header was ignored.
        $this->assertSame(Diagnostics::OK, $check(['http_code' => 200, 'login' => 'anonymous'])['status']);

        // Something other than Grafana's API, or a server error: not confirmed either way.
        $this->assertSame(Diagnostics::WARNING, $check(['http_code' => 200, 'login' => null])['status']);
        $this->assertSame(Diagnostics::WARNING, $check(['http_code' => 502, 'login' => null])['status']);

        $unreachable = Diagnostics::checkForgedProxyHeader(self::config(), null, 'X-WEBAUTH-USER', 'glpi', 'Connection refused', 'Is it up?');
        $this->assertSame([Diagnostics::WARNING, 'Connection refused', 'Is it up?'], [$unreachable['status'], $unreachable['detail'], $unreachable['hint']]);
    }

    public function testBrowserSideRows(): void
    {
        $this->assertSame(
            ['browser_proxy_user' => Diagnostics::PENDING, 'browser_live_ws' => Diagnostics::PENDING],
            self::statuses(Diagnostics::checkBrowserSide(self::config(), true)),
        );
        $this->assertSame(
            ['browser_proxy_user' => Diagnostics::PENDING, 'browser_live_ws' => Diagnostics::PENDING],
            self::statuses(Diagnostics::checkBrowserSide(self::config(['auth_mode' => 'legacy']), null)),
        );

        $off = Diagnostics::checkBrowserSide(self::config(['proxy_enabled' => 0]), true);
        $this->assertSame([Diagnostics::NOT_APPLICABLE, Diagnostics::NOT_APPLICABLE], array_column($off, 'status'));

        $noEmbed = Diagnostics::checkBrowserSide(self::config(['proxy_embed_path' => '']), true);
        $this->assertSame([Diagnostics::SKIPPED, Diagnostics::SKIPPED], array_column($noEmbed, 'status'));

        // Per-user mode rejects an admin without any grant by design: not a config error.
        $noGrant = Diagnostics::checkBrowserSide(self::config(), false);
        $this->assertSame(Diagnostics::SKIPPED, $noGrant[0]['status']);
        $this->assertStringContainsString('dashboard grant', (string) $noGrant[0]['detail']);
    }

    public function testBrowserTargets(): void
    {
        $this->assertSame([
            'user_url' => 'https://glpi.example.com/embed/api/user',
            'ws_url'   => 'wss://glpi.example.com/embed/api/live/ws',
        ], Diagnostics::browserTargets(self::config()));

        // No proxy base URL: same fallback as the iframe (the Grafana URL).
        $this->assertSame([
            'user_url' => 'http://grafana.internal/embed/api/user',
            'ws_url'   => 'ws://grafana.internal/embed/api/live/ws',
        ], Diagnostics::browserTargets(self::config(['proxy_base_url' => '', 'url' => 'http://grafana.internal/'])));

        $this->assertNull(Diagnostics::browserTargets(self::config(['proxy_embed_path' => '/em bed'])));
    }

    public function testRenderedBrowserContext(): void
    {
        $context = Diagnostics::browserTargets(self::config()) + [
            'expected_login' => 'jdoe"><script>',
            'status_icons'   => Diagnostics::getStatusIcons(),
            'status_labels'  => Diagnostics::getStatusLabels(),
            'messages'       => Diagnostics::getBrowserMessages(),
        ];
        $html = Diagnostics::render(Diagnostics::checkBrowserSide(self::config(), true), null, $context);

        $this->assertStringContainsString('data-diagnostic="browser_proxy_user" data-status="pending"', $html);
        $this->assertStringContainsString('ti-hourglass', $html);
        $this->assertStringNotContainsString('<script>', $html);

        // The attribute decodes back to the exact context the JS needs.
        $this->assertSame(1, preg_match('/data-browser="([^"]*)"/', $html, $match));
        $this->assertSame($context, json_decode(html_entity_decode($match[1], ENT_QUOTES | ENT_HTML5), true));

        // Nothing to run in the browser: no context attribute at all.
        $this->assertStringNotContainsString('data-browser=', Diagnostics::render(Diagnostics::checkBrowserSide(self::config(['proxy_enabled' => 0]), true)));
    }

    public function testEveryJsOutcomeHasATranslatedMessage(): void
    {
        $js = (string) file_get_contents(dirname(__DIR__, 2) . '/public/js/grafana.js');
        preg_match_all("/key: '([a-z_0-9]+)'/", $js, $matches);
        $keys = array_unique($matches[1]);

        $this->assertNotEmpty($keys);
        $this->assertSame([], array_values(array_diff($keys, array_keys(Diagnostics::getBrowserMessages()))));
    }

    public function testProxyChecksAreHiddenWhenTheProxyIsOff(): void
    {
        $tokenMode = self::config(['proxy_enabled' => 0]);
        $results   = array_merge(
            Diagnostics::checkGlpiSide($tokenMode, self::SECRET, self::cron()),
            Diagnostics::checkGrafanaSettings($tokenMode, self::admin(), self::jwtSettings(), null, self::JWKS),
            [Diagnostics::checkForgedProxyHeader($tokenMode, ['http_code' => 401, 'login' => null], 'X-WEBAUTH-USER', 'glpi')],
            Diagnostics::checkBrowserSide($tokenMode, true),
        );

        $ids = array_column(Diagnostics::withoutUnusedProxyChecks($tokenMode, $results), 'id');
        foreach (['proxy_secret', 'proxy_base_url', 'proxy_embed_path', 'proxy_settings', 'forged_proxy_header', 'browser_proxy_user', 'browser_live_ws'] as $hidden) {
            $this->assertNotContains($hidden, $ids);
        }
        // What tells the admin the proxy is off stays.
        $this->assertContains('proxy_mode', $ids);
        $this->assertContains('jwt_enabled', $ids);

        // A problem still shows: Grafana trusting the header with the plugin's proxy off.
        $spoofed = [Diagnostics::checkForgedProxyHeader($tokenMode, ['http_code' => 200, 'login' => 'glpi'], 'X-WEBAUTH-USER', 'glpi')];
        $this->assertSame(['forged_proxy_header'], array_column(Diagnostics::withoutUnusedProxyChecks($tokenMode, $spoofed), 'id'));

        // Proxy on: nothing is hidden, not even what's skipped.
        $proxyMode = self::config();
        $all       = Diagnostics::checkBrowserSide($proxyMode, false);
        $this->assertSame($all, Diagnostics::withoutUnusedProxyChecks($proxyMode, $all));
    }

    public function testExpectClaims(): void
    {
        $check = static fn(string $claims, string $mode = 'per_user'): string => self::statuses(
            Diagnostics::checkGrafanaSettings(
                self::config(['proxy_enabled' => 0, 'auth_mode' => $mode]),
                self::admin(),
                self::jwtSettings(['auth.jwt' => ['expect_claims' => $claims]]),
                null,
                self::JWKS,
            ),
        )['jwt_expect_claims'];

        $pinnedSub = '{"iss": "glpi_plugin", "aud": "https://grafana.example.com", "sub": "glpi"}';
        $this->assertSame(Diagnostics::ERROR, $check($pinnedSub));
        // Legacy always signs as the same user: a pinned sub is harmless there.
        $this->assertSame(Diagnostics::OK, $check($pinnedSub, 'legacy'));

        $this->assertSame(Diagnostics::ERROR, $check('{"iss": "glpi_plugin", "aud": "https://other.example.com"}'));
        $this->assertSame(Diagnostics::ERROR, $check('{"iss": "someone-else", "aud": "https://grafana.example.com"}'));
        $this->assertSame(Diagnostics::ERROR, $check('{not json'));
        $this->assertSame(Diagnostics::WARNING, $check(''));
        $this->assertSame(Diagnostics::WARNING, $check('{"aud": "https://grafana.example.com/"}'));
    }
}
