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

use Glpi\Application\View\TemplateRenderer;
use GlpiPlugin\Grafana\NetworkAccess;
use GlpiPlugin\Grafana\SetupGuide;
use PHPUnit\Framework\TestCase;

/**
 * The generated blocks must keep every directive that production debugging
 * proved necessary (see README) — a fix made in the README has to be
 * mirrored here, or one of these assertions should start failing.
 */
final class SetupGuideTest extends TestCase
{
    private const SECRET = '0123456789abcdef0123456789abcdef0123456789abcdef0123456789abcdef';
    private const JWKS   = 'https://glpi.example.com/plugins/grafana/front/jwks.php';

    private static function config(array $overrides = []): array
    {
        return $overrides + [
            'url'              => 'https://grafana.example.com/',
            'proxy_base_url'   => 'https://glpi.example.com/',
            'proxy_embed_path' => '/embed',
            'proxy_enabled'    => 1,
            'auth_mode'        => 'per_user',
        ];
    }

    private static function context(array $overrides = []): array
    {
        return SetupGuide::getContext(self::config($overrides), self::SECRET, self::JWKS);
    }

    /** Rendered block as the admin copies it: tags stripped, entities decoded. */
    private static function render(string $block, array $context): string
    {
        $html = TemplateRenderer::getInstance()->render('@grafana/setup/' . $block . '.html.twig', $context);

        return html_entity_decode(strip_tags($html), ENT_QUOTES | ENT_HTML5);
    }

    public function testContextUsesProxyBaseUrlOrigin(): void
    {
        $context = self::context(['proxy_base_url' => 'https://glpi.example.com:8443/glpi/']);

        $this->assertSame('https://glpi.example.com:8443', $context['browser_origin']);
        $this->assertTrue($context['proxy_base_url_set']);
        $this->assertSame('https://grafana.example.com', $context['grafana_url']);
    }

    public function testContextFallsBackToGrafanaUrlLikeTheIframeDoes(): void
    {
        $context = self::context(['proxy_base_url' => '']);

        $this->assertSame('https://grafana.example.com', $context['browser_origin']);
        $this->assertFalse($context['proxy_base_url_set']);
    }

    public function testContextEmbedPathVariants(): void
    {
        $context = self::context(['proxy_embed_path' => '/grafana.embed']);
        $this->assertSame('/grafana.embed', $context['embed_path']);
        $this->assertSame('/grafana\.embed', $context['embed_path_regex']);
        $this->assertSame('grafana.embed', $context['embed_path_relative']);

        foreach (['', '/', "/em'bed", '/em bed', '/embed;', 'embed'] as $unsafe) {
            $context = self::context(['proxy_embed_path' => $unsafe]);
            $this->assertNull($context['embed_path'], "embed path '$unsafe' must not be used as-is");
            $this->assertNull($context['embed_path_regex']);
            $this->assertNull($context['embed_path_relative']);
        }
    }

    public function testContextMissingValuesAreNull(): void
    {
        $context = SetupGuide::getContext(['url' => '', 'proxy_base_url' => ''], '', '');

        $this->assertNull($context['grafana_url']);
        $this->assertNull($context['browser_origin']);
        $this->assertNull($context['proxy_secret']);
        $this->assertNull($context['jwks_url']);
    }

    public function testNginxGlpiServerKeepsProductionFixes(): void
    {
        $text = self::render('nginx/glpi_server', self::context());

        $this->assertStringContainsString('fastcgi_pass <php-fpm>;', $text);
        $this->assertStringContainsString('fastcgi_param REQUEST_METHOD GET;', $text);
        $this->assertStringContainsString('fastcgi_param REQUEST_URI $uri;', $text);
        $this->assertStringContainsString('location /embed/ {', $text);
        $this->assertStringContainsString(
            'proxy_redirect ~^(https?://[^/]+)?/login(.*)$ https://$host/embed/login$2;',
            $text,
        );
        $this->assertStringContainsString("sub_filter 'public/build/' 'embed/public/build/';", $text);
        $this->assertStringContainsString("sub_filter 'public/img/'   'embed/public/img/';", $text);
        $this->assertStringContainsString("sub_filter '\"appSubUrl\":\"\"' '\"appSubUrl\":\"/embed\"';", $text);
        $this->assertSame(2, substr_count($text, 'rewrite ^/embed/(.*)$ /$1 break;'));
        $this->assertStringContainsString('location /embed/api/live/ {', $text);
        $this->assertSame(2, substr_count($text, 'proxy_set_header Connection $connection_upgrade;'));
        foreach (['location /api/ {', 'location /api/live/ {', 'location /apis/ {', 'location /ofrep/ {'] as $location) {
            $this->assertStringContainsString($location, $text);
        }
        $this->assertStringContainsString('location ~ ^/public/plugins/grafana-[\w-]+-app/ {', $text);
    }

    public function testNginxGlpiServerQuotesEmbedPathInRegexOnly(): void
    {
        $text = self::render('nginx/glpi_server', self::context(['proxy_embed_path' => '/grafana.embed']));

        $this->assertStringContainsString('location /grafana.embed/ {', $text);
        $this->assertStringContainsString('rewrite ^/grafana\.embed/(.*)$ /$1 break;', $text);
        $this->assertStringContainsString("'grafana.embed/public/build/'", $text);
    }

    public function testNginxGlpiServerShowsPlaceholderForUnsafeEmbedPath(): void
    {
        $text = self::render('nginx/glpi_server', self::context(['proxy_embed_path' => "/em'bed"]));

        $this->assertStringContainsString('location <embed-path>/ {', $text);
        $this->assertStringNotContainsString("em'bed", $text);
    }

    public function testNginxSnippets(): void
    {
        $auth = self::render('nginx/snippet_auth', self::context());
        $this->assertStringContainsString('auth_request /plugins/grafana/front/auth_check.php;', $auth);
        $this->assertStringContainsString('proxy_set_header X-WEBAUTH-USER "";', $auth);
        $this->assertStringContainsString('proxy_set_header X-Glpi-Grafana-Secret "' . self::SECRET . '";', $auth);

        $missing = self::render('nginx/snippet_auth', SetupGuide::getContext(self::config(), '', self::JWKS));
        $this->assertStringContainsString('proxy_set_header X-Glpi-Grafana-Secret "<proxy-secret>";', $missing);

        $upstream = self::render('nginx/snippet_upstream', self::context());
        $this->assertStringContainsString('proxy_pass <grafana-upstream>;', $upstream);
        $this->assertStringContainsString('proxy_ssl_server_name on;', $upstream);

        $map = self::render('nginx/http_map', self::context());
        $this->assertStringContainsString('map $http_upgrade $connection_upgrade {', $map);
    }

    public function testGrafanaSideBlocks(): void
    {
        $nginx = self::render('nginx/grafana_side', self::context());
        $this->assertStringContainsString('map $http_x_glpi_grafana_secret $trusted_webauth_user {', $nginx);
        $this->assertStringContainsString('"' . self::SECRET . '" $http_x_webauth_user;', $nginx);
        $this->assertStringContainsString('proxy_set_header X-WEBAUTH-USER $trusted_webauth_user;', $nginx);

        $apache = self::render('apache/grafana_side', self::context());
        $this->assertStringContainsString('<VirtualHost *:443>', $apache);
        $this->assertStringContainsString(
            'SetEnvIf X-Glpi-Grafana-Secret "^' . self::SECRET . '$" GLPI_GRAFANA_TRUSTED',
            $apache,
        );
        $this->assertStringContainsString('RequestHeader unset X-WEBAUTH-USER env=!GLPI_GRAFANA_TRUSTED', $apache);
    }

    public function testGrafanaIniBlocks(): void
    {
        $jwt = self::render('grafana_ini/jwt', self::context());
        $this->assertStringContainsString('allow_embedding = true', $jwt);
        $this->assertStringContainsString('jwk_set_url = ' . self::JWKS, $jwt);
        $this->assertStringContainsString(
            'expect_claims = {"iss": "glpi_plugin", "aud": "https://grafana.example.com"}',
            $jwt,
        );
        $this->assertStringNotContainsString('"sub":', $jwt);

        $proxy = self::render('grafana_ini/proxy', self::context());
        $this->assertStringContainsString('header_name = X-WEBAUTH-USER', $proxy);
        $this->assertStringContainsString('auto_sign_up = false', $proxy);
        $this->assertStringContainsString('allowed_origins = https://glpi.example.com', $proxy);
    }

    public function testGuideRendersEveryVariant(): void
    {
        $html = TemplateRenderer::getInstance()->render('@grafana/setup/guide.html.twig', [
            'setup'         => self::context(),
            'crontasks_url' => '/front/crontask.php',
            'log_dir'       => '/var/lib/glpi/_log',
            'network'       => self::network(),
        ]);

        foreach (
            [
                'grafana_setup_nginx_map', 'grafana_setup_nginx_auth', 'grafana_setup_nginx_upstream',
                'grafana_setup_nginx_glpi', 'grafana_setup_ini_proxy', 'grafana_setup_nginx_grafana',
                'grafana_setup_apache_grafana', 'grafana_setup_ini_jwt', 'grafana_setup_jwks_curl',
                'grafana_setup_local_define',
            ] as $id
        ) {
            $this->assertStringContainsString('id="' . $id . '"', $html);
        }
        foreach (['mode:proxy', 'mode:jwt', 'glpi_ws:nginx', 'glpi_ws:apache', 'grafana_ws:apache'] as $condition) {
            $this->assertStringContainsString('data-setup-show="' . $condition . '"', $html);
        }
        $this->assertStringContainsString('data-setup-input="grafana-upstream"', $html);
        $this->assertStringContainsString('data-setup-input="php-fpm"', $html);
        // per_user requirements only show up in per_user mode.
        $this->assertStringContainsString('/front/crontask.php', $html);
        $legacy = TemplateRenderer::getInstance()->render('@grafana/setup/guide.html.twig', [
            'setup'         => self::context(['auth_mode' => 'legacy']),
            'crontasks_url' => '/front/crontask.php',
            'log_dir'       => '/var/lib/glpi/_log',
            'network'       => self::network(),
        ]);
        $this->assertStringNotContainsString('/front/crontask.php', $legacy);
    }

    /**
     * @param array<mixed> $proxyExclusions
     *
     * @return array<string, mixed>
     */
    private static function network(array $contexts = ['Agent', 'Auth'], string $proxy = '', array $proxyExclusions = []): array
    {
        return NetworkAccess::describe($contexts, $proxy, 3128, $proxyExclusions)
            + ['local_define_path' => '/var/www/glpi/config/local_define.php'];
    }

    private static function guide(array $network): string
    {
        return TemplateRenderer::getInstance()->render('@grafana/setup/guide.html.twig', [
            'setup'         => self::context(),
            'crontasks_url' => '/front/crontask.php',
            'log_dir'       => '/var/lib/glpi/_log',
            'network'       => $network,
        ]);
    }

    public function testLocalDefineKeepsTheCurrentContexts(): void
    {
        $block = self::render('glpi/local_define', self::network());

        $this->assertSame(
            "<?php\n"
            . "// /var/www/glpi/config/local_define.php\n"
            . "define('GLPI_SERVERSIDE_URL_ALLOWED_PRIVATE_NETWORKS_CONTEXTS', [\n"
            . "    'Agent',\n"
            . "    'Auth',\n"
            . "    'GlpiPlugin\\Grafana\\Config',\n"
            . "]);\n",
            $block,
        );
        $this->assertSame(0, preg_match('/^\s/', $block), 'The block must not start with blank lines.');
    }

    public function testGuideAsksToAllowThePluginContextOnlyWhenMissing(): void
    {
        $missing = self::guide(self::network());
        $this->assertStringContainsString('id="grafana_setup_local_define"', $missing);
        $this->assertStringContainsString('/var/www/glpi/config/local_define.php', $missing);

        $allowed = self::guide(self::network(['Agent', 'Auth', NetworkAccess::CONTEXT]));
        $this->assertStringNotContainsString('id="grafana_setup_local_define"', $allowed);
        $this->assertStringContainsString('Already allowed', $allowed);
    }

    public function testGuideExplainsGlpisOutboundProxy(): void
    {
        $proxied = self::guide(self::network(proxy: 'proxy.example.com'));
        $this->assertStringContainsString('outbound proxy (proxy.example.com:3128)', $proxied);
        $this->assertStringContainsString('Proxy exclusions', $proxied);

        $excluded = self::guide(self::network(proxy: 'proxy.example.com', proxyExclusions: [NetworkAccess::CONTEXT]));
        $this->assertStringContainsString('is excluded from GLPI&#039;s outbound proxy (proxy.example.com:3128)', $excluded);

        $this->assertStringNotContainsString('proxy.example.com', self::guide(self::network()));
    }

    public function testConfigValuesAreHtmlEscaped(): void
    {
        $html = TemplateRenderer::getInstance()->render(
            '@grafana/setup/grafana_ini/jwt.html.twig',
            self::context(['url' => 'https://grafana.example.com/"><script>alert(1)</script>']),
        );

        $this->assertStringNotContainsString('<script>', $html);
    }
}
