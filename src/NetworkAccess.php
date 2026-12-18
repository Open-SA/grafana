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

use Symfony\Component\HttpFoundation\IpUtils;

/**
 * How GLPI 12 lets the plugin reach Grafana's API, for the setup guide and
 * the diagnostics.
 *
 * GLPI's HTTP client (APIClient) runs in the plugin's own context. Two core
 * settings decide what happens to it:
 * - GLPI_SERVERSIDE_URL_ALLOWED_PRIVATE_NETWORKS_CONTEXTS (config/local_define.php):
 *   unless the context is listed, requests to private networks and loopback
 *   are refused, checked on the address actually connected to;
 * - GLPI's outbound proxy (Setup > General > System): used unless the context
 *   is in its exclusions. A proxied request skips the private network check
 *   (GLPI trusts the proxy to filter destinations).
 */
final class NetworkAccess
{
    /** The plugin's context for GLPI's HTTP client. */
    public const CONTEXT = Config::class;

    /**
     * The running instance's settings, through describe().
     *
     * @return array{context: string, context_allowed: bool, allowed_contexts: list<string>, local_define_contexts: list<string>, outbound_proxy: ?string, proxy_excluded: bool, via_proxy: bool}
     */
    public static function current(): array
    {
        /** @var array $CFG_GLPI */
        global $CFG_GLPI;

        return self::describe(
            defined('GLPI_SERVERSIDE_URL_ALLOWED_PRIVATE_NETWORKS_CONTEXTS')
                ? (array) constant('GLPI_SERVERSIDE_URL_ALLOWED_PRIVATE_NETWORKS_CONTEXTS')
                : [],
            (string) ($CFG_GLPI['proxy_name'] ?? ''),
            (int) ($CFG_GLPI['proxy_port'] ?? 0),
            (array) ($CFG_GLPI['proxy_exclusions'] ?? []),
        );
    }

    /**
     * @param array<mixed> $allowedContexts GLPI_SERVERSIDE_URL_ALLOWED_PRIVATE_NETWORKS_CONTEXTS
     * @param string       $proxyName       GLPI's outbound proxy host, '' if none
     * @param array<mixed> $proxyExclusions Contexts that bypass the outbound proxy
     *
     * @return array{context: string, context_allowed: bool, allowed_contexts: list<string>, local_define_contexts: list<string>, outbound_proxy: ?string, proxy_excluded: bool, via_proxy: bool}
     */
    public static function describe(array $allowedContexts, string $proxyName, int $proxyPort, array $proxyExclusions): array
    {
        $allowed        = array_values(array_map('strval', $allowedContexts));
        $contextAllowed = in_array(self::CONTEXT, $allowed, true);
        $proxy          = trim($proxyName) !== '' ? trim($proxyName) . ($proxyPort > 0 ? ':' . $proxyPort : '') : null;
        $excluded       = in_array(self::CONTEXT, array_map('strval', $proxyExclusions), true);

        return [
            'context'               => self::CONTEXT,
            'context_allowed'       => $contextAllowed,
            'allowed_contexts'      => $allowed,
            // Defining the constant replaces the whole list (core's default
            // allows Agent and Auth): the generated block keeps what's there.
            'local_define_contexts' => $contextAllowed ? $allowed : [...$allowed, self::CONTEXT],
            'outbound_proxy'        => $proxy,
            'proxy_excluded'        => $excluded,
            'via_proxy'             => $proxy !== null && !$excluded,
        ];
    }

    /**
     * The addresses a URL's host resolves to from the GLPI server (IPv4 and
     * IPv6), or the host itself if it is an IP literal.
     *
     * @return list<string>|null null if the URL has no host or it doesn't resolve
     */
    public static function resolve(string $url): ?array
    {
        $host = parse_url($url, PHP_URL_HOST);
        if (!is_string($host) || $host === '') {
            return null;
        }

        $host = trim($host, '[]');
        if (filter_var($host, FILTER_VALIDATE_IP) !== false) {
            return [$host];
        }

        $ips = gethostbynamel($host) ?: [];
        // gethostbynamel() is IPv4 only (but reads /etc/hosts, unlike dns_get_record()).
        $records = @dns_get_record($host, DNS_AAAA);
        foreach (is_array($records) ? $records : [] as $record) {
            if (isset($record['ipv6'])) {
                $ips[] = (string) $record['ipv6'];
            }
        }

        return $ips !== [] ? array_values(array_unique($ips)) : null;
    }

    /**
     * Whether GLPI's HTTP client counts the address as private: the same
     * ranges Symfony's NoPrivateNetworkHttpClient refuses.
     */
    public static function isPrivateIp(string $ip): bool
    {
        return IpUtils::checkIp($ip, IpUtils::PRIVATE_SUBNETS);
    }
}
