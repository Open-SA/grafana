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

use GlpiPlugin\Grafana\Config;
use GlpiPlugin\Grafana\NetworkAccess;
use PHPUnit\Framework\TestCase;

final class NetworkAccessTest extends TestCase
{
    public function testContextIsThePluginConfigClass(): void
    {
        // What admins paste into local_define.php and pick in the proxy exclusions.
        $this->assertSame('GlpiPlugin\Grafana\Config', NetworkAccess::CONTEXT);
        $this->assertSame(Config::class, NetworkAccess::CONTEXT);
    }

    public function testDescribeWithCoreDefaults(): void
    {
        $network = NetworkAccess::describe(['Agent', 'Auth'], '', 0, []);

        $this->assertFalse($network['context_allowed']);
        $this->assertSame(['Agent', 'Auth', NetworkAccess::CONTEXT], $network['local_define_contexts']);
        $this->assertNull($network['outbound_proxy']);
        $this->assertFalse($network['via_proxy']);
    }

    public function testDescribeWhenAlreadyAllowed(): void
    {
        $network = NetworkAccess::describe(['Agent', NetworkAccess::CONTEXT], '', 0, []);

        $this->assertTrue($network['context_allowed']);
        $this->assertSame(['Agent', NetworkAccess::CONTEXT], $network['local_define_contexts'], 'Not added twice.');
    }

    public function testDescribeOutboundProxy(): void
    {
        $proxied = NetworkAccess::describe([], 'proxy.example.com', 3128, ['Agent']);
        $this->assertSame('proxy.example.com:3128', $proxied['outbound_proxy']);
        $this->assertFalse($proxied['proxy_excluded']);
        $this->assertTrue($proxied['via_proxy']);

        $excluded = NetworkAccess::describe([], 'proxy.example.com', 3128, [NetworkAccess::CONTEXT]);
        $this->assertTrue($excluded['proxy_excluded']);
        $this->assertFalse($excluded['via_proxy']);
    }

    public function testPrivateAddressesMatchGlpisHttpClient(): void
    {
        foreach (['127.0.0.1', '10.1.2.3', '172.16.0.1', '192.168.1.10', '169.254.169.254', '100.64.0.1', '::1', 'fd00::1'] as $ip) {
            $this->assertTrue(NetworkAccess::isPrivateIp($ip), $ip);
        }
        foreach (['8.8.8.8', '1.1.1.1', '2606:4700:4700::1111'] as $ip) {
            $this->assertFalse(NetworkAccess::isPrivateIp($ip), $ip);
        }
    }

    public function testResolveIpLiteralsWithoutDns(): void
    {
        $this->assertSame(['10.0.0.5'], NetworkAccess::resolve('http://10.0.0.5:3000/'));
        $this->assertSame(['::1'], NetworkAccess::resolve('http://[::1]:3000/'));
        $this->assertNull(NetworkAccess::resolve('not a url'));
        $this->assertNull(NetworkAccess::resolve('http://no-such-host.invalid/'));
    }
}
