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

use GlpiPlugin\Grafana\APIClient;
use PHPUnit\Framework\TestCase;

/**
 * Transport failure classification, on the messages GLPI 12's HTTP client
 * (Symfony's, on cURL) actually produces — captured against real hosts.
 */
final class APIClientTest extends TestCase
{
    public function testTransportErrorsAreClassified(): void
    {
        $messages = [
            'Host "localhost" is blocked for "http://localhost:3000/api/user".'                                        => APIClient::TRANSPORT_BLOCKED,
            'IP "10.0.0.5" is blocked for "http://grafana.internal/api/user".'                                         => APIClient::TRANSPORT_BLOCKED,
            'Could not resolve host: no-existe.invalid for "http://no-existe.invalid/api/user".'                       => APIClient::TRANSPORT_DNS,
            'Failed to connect to 127.0.0.1 port 1 after 0 ms: Could not connect to server for "http://127.0.0.1:1/api/".' => APIClient::TRANSPORT_CONNECT,
            'Idle timeout reached for "http://10.0.0.123:81/api/user".'                                                => APIClient::TRANSPORT_TIMEOUT,
            'Operation timed out after 2002 milliseconds with 0 bytes received for "http://127.0.0.1:39123/".'         => APIClient::TRANSPORT_TIMEOUT,
            'Failed to connect to 10.0.0.123 port 81 after 2001 ms: Timeout was reached for "http://10.0.0.123:81/".'  => APIClient::TRANSPORT_TIMEOUT,
            'SSL certificate problem: self-signed certificate for "https://self-signed.badssl.com/api/user".'          => APIClient::TRANSPORT_TLS,
            'Unsupported protocol for "ftp://grafana.example.com/api/user"'                                            => null,
        ];

        foreach ($messages as $message => $expected) {
            $this->assertSame($expected, APIClient::classifyTransportError($message), $message);
        }
    }

    public function testTimeoutExceptionWinsOverTheMessage(): void
    {
        $this->assertSame(APIClient::TRANSPORT_TIMEOUT, APIClient::classifyTransportError('anything', true));
    }
}
