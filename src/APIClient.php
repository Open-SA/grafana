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

use CommonGLPI;
use Glpi\Toolbox\HttpClient;
use GLPIKey;
use GlpiPlugin\Grafana\Config;
use Session;
use Symfony\Contracts\HttpClient\Exception\ExceptionInterface;
use Symfony\Contracts\HttpClient\Exception\HttpExceptionInterface;
use Symfony\Contracts\HttpClient\Exception\TimeoutExceptionInterface;
use Symfony\Contracts\HttpClient\Exception\TransportExceptionInterface;

class APIClient extends CommonGLPI
{
    /**
     * Kinds of transport failure, from APIClient::classifyTransportError():
     * what Diagnostics turns into a hint (GLPI 12's client has no cURL errno).
     */
    public const TRANSPORT_BLOCKED = 'private_network_blocked';
    public const TRANSPORT_DNS     = 'dns';
    public const TRANSPORT_CONNECT = 'connect';
    public const TRANSPORT_TIMEOUT = 'timeout';
    public const TRANSPORT_TLS     = 'tls';

    /** Seconds without data (also covers a connection that never completes). */
    private const IDLE_TIMEOUT = 5;
    /** Seconds for the whole request. */
    private const MAX_DURATION = 5;

    private $api_config = [];
    private $last_error = [];

    public function __construct()
    {
        // retrieve plugin config
        $this->api_config = Config::getConfig();
    }

    /**
     * Check with grafana API the mandatory actions
     *
     * @return array of [label -> boolean]
     */
    public function status()
    {
        return [
            __('API: login', 'grafana')
            => $this->connect(),
        ];
    }

    /**
     * Attempt an http connection on grafana api
     * if suceed, set auth_token private properties
     *
     * @return bool
     */
    public function connect()
    {
        // /api/user answers for any valid account — /api/search used to be
        // checked here instead, which reported a working login as failed
        // whenever the account simply couldn't see any dashboard yet.
        return $this->getCurrentUser() !== false;
    }

    /**
     * The configured (dedicated) Grafana account, as Grafana sees it:
     * login, isGrafanaAdmin, …
     *
     * @return array<string, mixed>|false
     */
    public function getCurrentUser(): array|false
    {
        $data = $this->httpQuery('user');

        return (is_array($data) && isset($data['login'])) ? $data : false;
    }

    /**
     * GET /api/user the way an attacker reaching the Grafana URL directly
     * would: no Authorization, no cookies, no proxy shared secret — only the
     * auth proxy's user header, set to $login. Grafana must not log anyone
     * in from it (Diagnostics' anti-spoofing check).
     *
     * $login must be an existing account (the dedicated user's own login),
     * so that even a Grafana with auth.proxy auto_sign_up on can't be made to
     * create one by this check. Not routed through httpQuery(): an expected
     * 401 is not an error to log, and no credential may be attached.
     *
     * @return array{http_code: int, login: ?string}|false false if Grafana
     *         could not be reached at all (see getLastError())
     */
    public function getUserWithForgedProxyHeader(string $headerName, string $login): array|false
    {
        try {
            try {
                $response = self::httpClient()->request('GET', 'user', [
                    'base_uri'      => $this->getAPIBaseUri(),
                    'max_redirects' => 0,
                    'timeout'       => self::IDLE_TIMEOUT,
                    'max_duration'  => self::MAX_DURATION,
                    'headers'       => [
                        'Accept'    => 'application/json',
                        $headerName => $login,
                    ],
                ]);
            } catch (HttpExceptionInterface $e) {
                // GLPI's client throws on any 3xx/4xx/5xx; here every status
                // is an answer to look at, not a failure.
                $response = $e->getResponse();
            }

            $http_code = $response->getStatusCode();
            $data      = json_decode($response->getContent(false), true);
        } catch (TransportExceptionInterface $e) {
            $this->last_error = self::transportError($e);

            return false;
        }

        return [
            'http_code' => $http_code,
            'login'     => is_array($data) && isset($data['login']) ? (string) $data['login'] : null,
        ];
    }

    /**
     * Grafana's effective configuration (grafana.ini plus env overrides),
     * section => key => value, every value as a string. Requires the
     * configured account to be a Grafana (server) Admin.
     *
     * @return array<string, array<string, string>>|false
     */
    public function getAdminSettings(): array|false
    {
        $data = $this->httpQuery('admin/settings');

        return is_array($data) ? $data : false;
    }

    public function getFolders()
    {
        $data = $this->httpQuery('search?type=dash-folder');

        return $data;
    }

    public function getDashboard($dashboard_uid)
    {
        return $this->httpQuery("search?type=dash-db&dashboardUIDs=" . urlencode($dashboard_uid));
    }

    public function getDashboards($folder_uid = '')
    {
        if ($folder_uid !== '') {
            $data = $this->httpQuery('search?type=dash-db&folderUIDs=' . urlencode($folder_uid));
        } else {
            $data = $this->httpQuery('search?type=dash-db');
        }
        return $data;
    }


    /**
     * Return the grafana API base uri constructed from config
     *
     * @return string the uri
     */
    public function getAPIBaseUri()
    {
        $url = trim($this->api_config['url'], '/');
        $url .= '/api/';

        return $url;
    }

    /**
     * GLPI's outbound HTTP client, in the plugin's own context.
     *
     * GLPI 12 refuses server-side requests to private networks and loopback
     * unless the context is listed in GLPI_SERVERSIDE_URL_ALLOWED_PRIVATE_NETWORKS_CONTEXTS
     * (config/local_define.php) — the check is made on the resolved address,
     * at connection time. The same context decides whether GLPI's outbound
     * proxy is used (Setup > General > Proxy, "proxy exclusions").
     */
    private static function httpClient(): HttpClient
    {
        return new HttpClient(context: Config::class);
    }

    /**
     * What kind of transport failure a message from GLPI's HTTP client
     * (Symfony's, on cURL) describes. Matched on the message because that's
     * all the client exposes; null when it isn't one of the known kinds.
     */
    public static function classifyTransportError(string $message, bool $isTimeout = false): ?string
    {
        return match (true) {
            (bool) preg_match('/^(Host|IP) ".*" is blocked for /', $message) => self::TRANSPORT_BLOCKED,
            $isTimeout,
            (bool) preg_match('/timed out|Timeout was reached|Idle timeout reached|Max duration was reached/i', $message) => self::TRANSPORT_TIMEOUT,
            (bool) preg_match('/Could not resolve (host|proxy)/i', $message) => self::TRANSPORT_DNS,
            (bool) preg_match('/SSL|TLS|certificate/i', $message) => self::TRANSPORT_TLS,
            (bool) preg_match('/Failed to connect|Could not connect|Connection refused/i', $message) => self::TRANSPORT_CONNECT,
            default => null,
        };
    }

    /**
     * @return array{title: string, exception: string, transport: ?string}
     */
    private static function transportError(TransportExceptionInterface $e): array
    {
        return [
            'title'     => 'Grafana API error',
            'exception' => $e->getMessage(),
            'transport' => self::classifyTransportError($e->getMessage(), $e instanceof TimeoutExceptionInterface),
        ];
    }

    /**
     * Send an http query to the grafana api
     *
     * @param  string $resource the endpoint to use, relative to /api/ (may carry a query string)
     * @param  array  $params   an array containg these possible options:
     *                             - query (array) url parameters
     *                             - json (array) data sent as the JSON body
     * @param  string $method   Http verb (ex: GET, POST, etc)
     * @return array|false  data returned by the api
     */
    public function httpQuery($resource = '', $params = [], $method = 'GET')
    {
        $options = [
            'base_uri'      => $this->getAPIBaseUri(),
            'auth_basic'    => [
                (string) $this->api_config['username'],
                (string) (new GLPIKey())->decrypt($this->api_config['password']),
            ],
            'max_redirects' => 0,
            'timeout'       => self::IDLE_TIMEOUT,
            'max_duration'  => self::MAX_DURATION,
            'headers'       => [
                'Accept' => 'application/json',
            ],
        ];

        if (!empty($params['query'])) {
            $options['query'] = $params['query'];
        }

        // 'json' is the caller's actual API payload, sent as given even when
        // it holds empty arrays: {"items": []} (revoke every permission on a
        // dashboard) is meaningful data. The client sets the content type.
        if (array_key_exists('json', $params)) {
            $options['json'] = $params['json'];
        }

        // send http request
        try {
            $response  = self::httpClient()->request($method, $resource, $options);
            $http_code = $response->getStatusCode();
            $json      = $response->getContent();
        } catch (ExceptionInterface $e) {
            $safe_options = $options;
            unset($safe_options['auth_basic']);

            if ($e instanceof TransportExceptionInterface) {
                $this->last_error = self::transportError($e);
            } else {
                $this->last_error = [
                    'title'     => 'Grafana API error',
                    'exception' => $e->getMessage(),
                ];
            }
            $this->last_error['request'] = sprintf('%s %s', $method, $resource);
            $this->last_error['params']  = $safe_options;

            if ($e instanceof HttpExceptionInterface) {
                // 3xx (redirects aren't followed), 4xx and 5xx. Only the
                // status and body are kept: the response headers are
                // whatever Grafana chooses to send (cookies, …).
                $response                      = $e->getResponse();
                $this->last_error['http_code'] = $response->getStatusCode();
                try {
                    $this->last_error['response'] = $response->getContent(false);
                } catch (TransportExceptionInterface) {
                    // The status is what matters; the body may not be readable.
                }

                // session with grafana ko, unset our token
                if ($response->getStatusCode() == 401) {
                    unset($_SESSION['grafana']['session_token']);
                }
            }

            if (($this->last_error['transport'] ?? null) === self::TRANSPORT_TIMEOUT) {
                Session::addMessageAfterRedirect(
                    __('Query to grafana failed because operation timed out. Maybe you should increase the timeout value in plugin configuration', 'grafana'),
                    true,
                    ERROR,
                );
            }

            PluginLog::error(sprintf('%s %s failed: %s', $method, $resource, $e->getMessage()));

            // The full request/response (credentials and headers left out)
            // next to that line, only while GLPI is in debug mode.
            if (($_SESSION['glpi_use_mode'] ?? null) == Session::DEBUG_MODE) {
                PluginLog::error((string) json_encode(
                    $this->last_error,
                    JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PARTIAL_OUTPUT_ON_ERROR,
                ));
            }

            return false;
        }

        // parse http response
        $data = json_decode($json, true);

        if (json_last_error() !== JSON_ERROR_NONE) {
            $this->last_error = [
                'title'     => 'Grafana API error',
                'exception' => 'Response is not valid JSON — possible proxy or authentication page intercepting the request',
                'response'  => substr($json, 0, 500),
                'http_code' => $http_code,
            ];
            PluginLog::error(sprintf('%s %s failed: %s', $method, $resource, $this->last_error['exception']));

            return false;
        }

        return $data;
    }

    /**
     * Return the error encountered with an http query
     *
     * @return array the error
     */
    public function getLastError()
    {
        return $this->last_error;
    }
}
