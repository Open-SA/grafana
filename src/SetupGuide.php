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

/**
 * Values the setup guide's generated config blocks (templates/setup/) are
 * rendered with. Anything left null is shown as a visible placeholder in the
 * block instead — the admin fills it in, the plugin never guesses.
 */
class SetupGuide
{
    /**
     * Shape an embed path must have to be pasted into nginx locations,
     * rewrites and sub_filter strings as-is.
     */
    private const SAFE_EMBED_PATH = '#^(/[A-Za-z0-9._~-]+)+$#';

    /**
     * @param array<string, mixed> $config      Plugin config (Config::getConfig())
     * @param string               $proxySecret Decrypted proxy secret (Config::getProxySecret())
     * @param string               $jwksUrl     Absolute URL of front/jwks.php
     *
     * @return array<string, mixed>
     */
    public static function getContext(array $config, string $proxySecret, string $jwksUrl): array
    {
        $grafanaUrl   = rtrim((string) ($config['url'] ?? ''), '/');
        $proxyBaseUrl = rtrim((string) ($config['proxy_base_url'] ?? ''), '/');
        $embedPath    = (string) ($config['proxy_embed_path'] ?? '');
        $embedValid   = preg_match(self::SAFE_EMBED_PATH, $embedPath) === 1;

        // Same fallback Dashboard uses for the iframe's src: an empty proxy
        // base URL means "reuse the Grafana URL".
        $browserBase = $proxyBaseUrl !== '' ? $proxyBaseUrl : $grafanaUrl;

        return [
            'auth_mode'           => (string) ($config['auth_mode'] ?? 'legacy'),
            'proxy_enabled'       => (bool) ($config['proxy_enabled'] ?? false),
            'proxy_base_url_set'  => $proxyBaseUrl !== '',
            'grafana_url'         => $grafanaUrl !== '' ? $grafanaUrl : null,
            'browser_origin'      => self::origin($browserBase),
            'embed_path'          => $embedValid ? $embedPath : null,
            'embed_path_regex'    => $embedValid ? preg_quote($embedPath, '#') : null,
            'embed_path_relative' => $embedValid ? ltrim($embedPath, '/') : null,
            'proxy_secret'        => $proxySecret !== '' ? $proxySecret : null,
            'jwks_url'            => $jwksUrl !== '' ? $jwksUrl : null,
        ];
    }

    /**
     * scheme://host[:port] of a URL — what Grafana Live compares the
     * websocket's Origin header against.
     */
    private static function origin(string $url): ?string
    {
        $parts = parse_url($url);
        if (!is_array($parts) || !isset($parts['scheme'], $parts['host'])) {
            return null;
        }

        return $parts['scheme'] . '://' . $parts['host'] . (isset($parts['port']) ? ':' . $parts['port'] : '');
    }
}
