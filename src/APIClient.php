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

use GuzzleHttp\Exception\GuzzleException;
use GuzzleHttp\Exception\ConnectException;
use GuzzleHttp\Exception\RequestException;
use GuzzleHttp\Psr7\Message;
use GuzzleHttp\Client as Guzzle_Client;
use Psr\Http\Message\MessageInterface;
use CommonGLPI;
use GLPIKey;
use GlpiPlugin\Grafana\Config;
use Session;
use Toolbox;

class APIClient extends CommonGLPI
{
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
        $base_uri = $this->getAPIBaseUri();
        if (!Toolbox::isUrlSafe($base_uri)) {
            $this->last_error = [
                'title'     => 'Grafana API error',
                'exception' => __('Configured Grafana URL is not allowed by the URL allow-list.', 'grafana'),
                'reason'    => 'url_not_allowed',
            ];

            return false;
        }

        try {
            $response = (new Guzzle_Client(['base_uri' => $base_uri]))->request('GET', 'user', [
                'allow_redirects' => false,
                'http_errors'     => false,
                'timeout'         => 5,
                'connect_timeout' => 2,
                'headers'         => [
                    'Accept'    => 'application/json',
                    $headerName => $login,
                ],
            ]);
        } catch (GuzzleException $e) {
            $this->last_error = [
                'title'     => 'Grafana API error',
                'exception' => $e->getMessage(),
            ];
            if ($e instanceof RequestException || $e instanceof ConnectException) {
                $this->last_error['curl_errno'] = $e->getHandlerContext()['errno'] ?? null;
            }

            return false;
        }

        $data = json_decode((string) $response->getBody(), true);

        return [
            'http_code' => $response->getStatusCode(),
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
     * Strip every header from a PSR-7 message before it's serialised into
     * last_error / logged. The request carries our Basic Authorization
     * credential; the response carries whatever headers Grafana chooses to
     * send back (cookies, …) that we don't control. Neither should end up in
     * files/_log/php-errors.log or on screen.
     */
    private static function withoutHeaders(MessageInterface $message): MessageInterface
    {
        foreach (array_keys($message->getHeaders()) as $name) {
            $message = $message->withoutHeader($name);
        }

        return $message;
    }

    /**
     * Send an http query to the grafana api
     *
     * @param  string $resource the endpoint to use
     * @param  array  $params   an array containg these possible options:
     *                             - _with_metadata (bool, default false)
     *                             - allow_redirects (bool, default false)
     *                             - timeout (int, default 5)
     *                             - connect_timeout (int, default 2)
     *                             - debug (bool, default false)
     *                             - verify (bool, default based on plugin config), check ssl certificate
     *                             - query (array) url parameters
     *                             - body (string) raw data to send in body
     *                             - json (array) array to pass into the body chich will be json_encoded
     *                             - json (headers) http headers
     * @param  string $method   Http verb (ex: GET, POST, etc)
     * @return array|false  data returned by the api
     */
    public function httpQuery($resource = '', $params = [], $method = 'GET')
    {
        // declare default params
        $default_params = [
            '_with_metadata'  => false,
            'allow_redirects' => false,
            'timeout'         => 5,
            'connect_timeout' => 2,
            'debug'           => false,
            'verify'          => true,
            'query'           => [], // url parameter
            'body'            => '', // raw data to send in body
            'json'            => [], // json data to send
            'headers'         => [
                'content-type' => 'application/json',
                'Accept'                         => 'application/json',
            ],
        ];

        $user_pass_string = $this->api_config['username'] . ':' . (new GLPIKey())->decrypt($this->api_config['password']);
        $base64_token = base64_encode($user_pass_string);

        $default_params['headers']['Authorization'] =  "Basic " . $base64_token;

        // 'json' is the caller's actual API payload — keep it out of the
        // generic empty-value stripping below. An intentionally empty nested
        // array (eg. {"items": []}, to revoke every permission on a
        // dashboard) is meaningful data, not a default to clean up:
        // stripping it collapses 'json' itself down to an empty array,
        // which Guzzle then encodes as the JSON literal "[]" instead of an
        // object, and Grafana rejects that as a malformed body.
        $callerJson = array_key_exists('json', $params) ? $params['json'] : null;
        unset($params['json']);

        // merge default params
        $params = array_replace_recursive($default_params, $params);
        //remove empty values
        $params = plugin_grafana_recursive_remove_empty($params);

        if ($callerJson !== null) {
            $params['json'] = $callerJson;
        }

        $base_uri = $this->getAPIBaseUri();

        // Config save-time validation (front/config.form.php, Config::configUpdate())
        // covers the normal path, but a stale config saved before this check existed, or
        // one touched directly through the console/DB, would still reach here otherwise.
        if (!Toolbox::isUrlSafe($base_uri)) {
            $this->last_error = [
                'title'     => 'Grafana API error',
                'exception' => __('Configured Grafana URL is not allowed by the URL allow-list.', 'grafana'),
                'reason'    => 'url_not_allowed',
            ];
            PluginLog::error(sprintf('%s %s rejected: %s', $method, $resource, $this->last_error['exception']));

            return false;
        }

        // init guzzle
        $http_client = new Guzzle_Client(['base_uri' => $base_uri]);

        // send http request
        try {
            $response = $http_client->request(
                $method,
                $resource,
                $params,
            );
        } catch (GuzzleException $e) {
            $safe_params = $params;
            unset($safe_params['headers']['Authorization']);
            $this->last_error = [
                'title'     => 'Grafana API error',
                'exception' => $e->getMessage(),
                'params'    => $safe_params,
            ];

            // cURL's error number (6 = DNS, 7 = refused, 28 = timeout, 60 =
            // untrusted certificate…) — what Diagnostics turns into a hint.
            if ($e instanceof RequestException || $e instanceof ConnectException) {
                $this->last_error['curl_errno'] = $e->getHandlerContext()['errno'] ?? null;
            }

            if ($e instanceof RequestException) {
                $this->last_error['request'] = Message::toString(self::withoutHeaders($e->getRequest()));

                if ($e->hasResponse()) {
                    $response                     = $e->getResponse();
                    $this->last_error['response']  = Message::toString(self::withoutHeaders($response));
                    $this->last_error['http_code'] = $response->getStatusCode();

                    // session with grafana ko, unset our token
                    if ($response->getStatusCode() == 401) {
                        unset($_SESSION['grafana']['session_token']);
                    }
                }
            }

            if ($e instanceof ConnectException) {
                Session::addMessageAfterRedirect(
                    __('Query to grafana failed because operation timed out. Maybe you should increase the timeout value in plugin configuration', 'grafana'),
                    true,
                    ERROR,
                );
            }

            PluginLog::error(sprintf('%s %s failed: %s', $method, $resource, $e->getMessage()));

            // The full request/response (headers already stripped) next to
            // that line, only while GLPI is in debug mode.
            if (($_SESSION['glpi_use_mode'] ?? null) == Session::DEBUG_MODE) {
                PluginLog::error((string) json_encode(
                    $this->last_error,
                    JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PARTIAL_OUTPUT_ON_ERROR,
                ));
            }

            return false;
        }

        // parse http response
        $http_code = $response->getStatusCode();
        $headers   = $response->getHeaders();

        // cast body as string, guzzle return streams
        $json = (string) $response->getBody();
        $data = json_decode($json, true);

        if (json_last_error() !== JSON_ERROR_NONE) {
            $this->last_error = [
                'title'     => 'Grafana API error',
                'exception' => 'Response is not valid JSON — possible proxy or authentication page intercepting the request',
                'response'  => substr($json, 0, 500),
                // A 3xx lands here too: redirects aren't followed.
                'http_code' => $http_code,
            ];
            PluginLog::error(sprintf('%s %s failed: %s', $method, $resource, $this->last_error['exception']));

            return false;
        }

        //append metadata
        if ($params['_with_metadata']) {
            $data['_headers']   = $headers;
            $data['_http_code'] = $http_code;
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
