# Latest releases

| ------        | GLPI 12 | GLPI 11 | GLPI 10 |
|-------------|----------|----------|----------|
| **Download**| [1.2.0](https://github.com/Open-SA/grafana/releases/tag/1.2.0)   | [1.1.5](https://github.com/Open-SA/grafana/releases/tag/1.1.5)   | [1.0.4](https://github.com/Open-SA/grafana/releases/tag/1.0.4)   |
| **Branch** | main    | support/glpi11    | support/glpi10  |
| **Status** | Latest  | Supported  | Security fixes only |

1.0.x (GLPI 10) is not listed in the GLPI marketplace: install it from the release zip on GitHub.

## English version

# Grafana integration with GLPI

This plugin is a modified version of the [GLPI metabase plugin](https://github.com/pluginsGLPI/metabase) that allows you to embed Grafana dashboards directly into GLPI.

## Requirements

- GLPI 12.x (for GLPI 11.x, see the `support/glpi11` branch; for GLPI 10.x, the `support/glpi10` branch)
- PHP 8.3+
- A Grafana instance accessible from the GLPI server (on a private network, it has to be allowed: see [Letting GLPI reach Grafana](#letting-glpi-reach-grafana))

## Installation

1. Download the latest release zip from the [Releases page](../../releases).
2. Extract the `grafana` folder into `<glpi_root>/plugins/`.
3. In GLPI: **Setup > Plugins**, find Grafana and click **Install**, then **Enable**.

## Features

- Embed Grafana dashboards directly inside GLPI
- Granular permissions: assign dashboard access per user, group, profile, or entity
- Forward GLPI session data to Grafana as URL variables (user, entity, profile, groups, language)
- Set a default dashboard tab per profile or user
- Dashboard tree view with folder support
- Setup guide that generates the `grafana.ini` and web server config blocks with your instance's values
- Diagnostics tab that checks the GLPI side, Grafana's settings and the reverse proxy chain, with hints on what to fix

## Plugin configuration

### GLPI configuration

The plugin has its own configuration page (**Setup > Grafana**, or the gear icon in Setup > Plugins), split into tabs. Its **Setup guide** tab walks through the whole setup and generates every config block described in this README (`grafana.ini`, nginx, the Grafana-side web server) filled in with your instance's own values — the examples below are the reference behind it.

![Connection tab](./docs/screenshots/connectionTabEn.png "Connection tab of the plugin config page")

The tabs:

- **Connection**
  - **Grafana URL**: Grafana's base URL (including its sub-path, if it is served from one), used by the plugin's server-to-server API calls.
  - **Dedicated Grafana user** and **Dedicated Grafana user password**: the Grafana account the plugin uses to call the API and list the dashboards. In `legacy` mode it is also the account every GLPI user is shown dashboards as — see [Security model](#security-model).
  - **Authentication mode**: see [Auth mode](#auth-mode-legacy-vs-per-user).
- **Reverse proxy**: the opt-in mode that removes the token from the dashboard URL — see [Reverse proxy mode](#reverse-proxy-mode-removing-the-token-from-the-url).
- **JWT / no-proxy mode** (only used without the reverse proxy)
  - **JWT token lifetime (minutes)**: lifetime of the token that authenticates each dashboard in Grafana. Default and minimum are both 3 minutes — raise it if the resulting iframe refresh becomes noticeable; the plugin refreshes the token automatically 2 minutes before it expires. Shorter lifetimes reduce the exposure window if a token is intercepted from a URL or log.
  - **JWKS url**: where Grafana fetches the keys to verify those tokens — the `jwk_set_url` of the next section.
- **Appearance**: **Grafana light mode theme** shows dashboards with Grafana's light theme instead of the dark one.
- **Context variables**: see [Session variables](#session-variables).
- **Setup guide**: the step-by-step setup, with every config block generated from your values.
- **Diagnostics and actions**: see [Diagnostics](#diagnostics) and [Key rotation](#key-rotation).

The **Manage dashboard permissions** button at the top of the page opens the [permissions page](#permissions-configuration).

### Letting GLPI reach Grafana

GLPI 12 only lets server-side requests reach private networks and loopback (`localhost`, `10.x`, `172.16-31.x`, `192.168.x`, …) for the contexts listed in `GLPI_SERVERSIDE_URL_ALLOWED_PRIVATE_NETWORKS_CONTEXTS`. The plugin's API calls run in the `GlpiPlugin\Grafana\Config` context: if Grafana is on such an address (most installs), add it to `<glpi_root>/config/local_define.php`:

```php
<?php
define('GLPI_SERVERSIDE_URL_ALLOWED_PRIVATE_NETWORKS_CONTEXTS', [
    'Agent', // GLPI's own defaults: defining the constant replaces them,
    'Auth',  // so keep them (and any other context already listed)
    'GlpiPlugin\Grafana\Config',
]);
```

If the file already defines the constant, add the plugin's line to that list instead (defining it twice fails). The **Setup guide** tab generates this block with the contexts your instance allows today, and the **Diagnostics** tab checks it.

If GLPI uses an outbound proxy (**Setup > General > System**), the plugin's calls go through it, and an internal Grafana is usually not reachable that way: select **Grafana** in **Proxy exclusions** there so GLPI connects to it directly. The private network restriction above then applies.

### Grafana server configuration

Without the reverse proxy, Grafana authenticates each dashboard with a signed token in the iframe URL. Set this in your `grafana.ini` and restart Grafana (the **Setup guide** tab generates this same block with your URLs filled in; for the reverse proxy, see [its own section](#reverse-proxy-mode-removing-the-token-from-the-url)):

```ini
[security]
allow_embedding = true

[auth.jwt]
enabled = true
enable_login_token = true
header_name = X-JWT-Assertion
username_claim = sub
url_login = true
jwk_set_url = https://your-glpi-url/plugins/grafana/front/jwks.php
# Rejects tokens not issued by this plugin for this Grafana. No sub claim
# here on purpose: in per-user mode it changes with every GLPI user.
expect_claims = {"iss": "glpi_plugin", "aud": "https://your-grafana-url"}
```

- `allow_embedding` goes in `[security]`, not in `[auth.jwt]`: without it, browsers refuse to show Grafana inside GLPI's iframe.
- `jwk_set_url` is the **JWKS url** shown in the **JWT / no-proxy mode** tab.
- `enable_login_token` makes Grafana keep the session the token opened, so the dashboard's panels can load.

**JWT claims:** The plugin issues tokens with `iss` = `glpi_plugin`, an `aud` (audience) claim set to your Grafana URL, a `sub` with the Grafana username, and a `jti` (JWT ID) claim with a unique random value per token. Grafana ignores `iss`/`aud` unless `expect_claims` enforces them, as above. Do **not** pin `"sub"` there: that only works in `legacy` auth mode — in `per_user` mode (see [Auth mode](#auth-mode-legacy-vs-per-user)) every GLPI user gets its own `sub`, so a fixed one rejects everyone except one account. The `jti` claim is currently unused by Grafana and is included for forward compatibility.

**Recommendation — strip auth_token from logs:** The JWT is passed as a URL parameter (`?auth_token=…`), so it may appear in your Grafana reverse proxy's access logs. To prevent this, configure your proxy to redact or omit that parameter from logs. Example for nginx:

```nginx
# Custom log format that strips the auth_token query parameter
log_format grafana_safe '$remote_addr - $remote_user [$time_local] '
                        '"$request_method $uri" $status $body_bytes_sent';
# Use this format for the Grafana upstream's access_log directive
```

For Apache, use a `CustomLog` directive with a format string that logs `%U` (URI path without query string) instead of `%r`.

**About the `kid` (key ID):** The plugin derives the `kid` header automatically from a hash of its current public key, so it changes on its own whenever the key pair is regenerated (e.g. after a reinstall, or by rotating the keys from the config page — see [Key rotation](#key-rotation) below). Do not set `key_id` or `key_file` manually in your `grafana.ini` — the plugin relies on `jwk_set_url` to publish its key dynamically, and a static `key_id`/`key_file` would conflict with that and stop working the next time the key rotates.

**JWKS troubleshooting:** If Grafana logs show `failed to verify JWT: EOF` or a similar JWKS-related error, check the following:
- **The JWKS URL must be reachable directly from Grafana's server**, not just from your browser. Test it from the Grafana host itself:
  ```bash
  curl -v https://your-glpi-url/plugins/grafana/front/jwks.php
  ```
  It should return `200` with a JSON body like `{"keys": [...]}`. A redirect (`3xx`) or an HTML page instead of JSON usually means something in front of GLPI is blocking the request.
- **If your GLPI instance uses SSO/SAML**, make sure `front/jwks.php` is explicitly excluded from the forced-login redirect. SSO integrations commonly intercept every unauthenticated request by default; since Grafana's server (not a logged-in browser) is the one requesting this endpoint, it needs to reach it without triggering an SSO login flow.
- If the URL responds correctly but authentication still fails with a signature error, restart Grafana so it re-fetches the JWKS — it caches the response for a while.

### Session variables

The plugin can forward GLPI session data to Grafana dashboards as URL variables (`var-*`). This allows Grafana to filter or personalize dashboards based on the logged-in user's context.

In the **Context variables** tab of the configuration page, enable the variables you want to forward:

![Context variables tab](./docs/screenshots/contextVarsEn.png "Context variables tab")

Available variables:

| Variable | Description |
|---|---|
| `var-glpi_user_id` | User ID |
| `var-glpi_username` | Username (login) |
| `var-glpi_firstname` | First name |
| `var-glpi_lastname` | Last name |
| `var-glpi_entity_id` | Active entity ID |
| `var-glpi_entity_name` | Active entity name |
| `var-glpi_entity_ids` | All active entity IDs (comma-separated) |
| `var-glpi_profile_id` | Active profile ID |
| `var-glpi_profile_name` | Active profile name |
| `var-glpi_groups` | Groups (comma-separated IDs) |
| `var-glpi_language` | Language |

To use them in Grafana, create dashboard variables with the same names (without the `var-` prefix).

> **Note:** These variables are plain Grafana templating inputs, sent as URL query parameters — they are not an access control mechanism. Grafana does not verify that the value in the URL matches the user who's actually viewing it; it just uses it to filter or personalize the dashboard's panels, the same way any other dashboard variable works. If a dashboard uses one of these variables to restrict what data a panel shows (e.g. filtering by entity), that restriction needs to be enforced on the Grafana/data-source side (e.g. through the account's own data permissions), not assumed from the value GLPI happened to send.

### Permissions configuration

Once everything is configured, click the **Manage dashboard permissions** button at the top of the plugin configuration page to open the permissions management page.

From there you can assign dashboard access individually to users, groups, profiles, or entities. Each entry lets you select which specific dashboards are visible.

![Dashboard permissions page](./docs/screenshots/dashPermsEn.png "Dashboard permissions page")

### Key rotation

The **Diagnostics and actions** tab of the config page includes a **Rotate signing keys now** button. Clicking it generates a fresh RSA key pair and immediately invalidates every unused token — the `kid` served by the JWKS endpoint changes automatically along with it, so there's nothing else to configure on the Grafana side.

Rotation does **not** necessarily end sessions already established in Grafana: if `enable_login_token` is enabled in your `grafana.ini`, users who already exchanged their JWT for a Grafana session cookie keep working normally until that session expires on its own — rotation only affects tokens that haven't been used yet.

### Security model

What the dashboard grants above actually protect depends on the **Authentication mode** (Connection tab — details in [Auth mode](#auth-mode-legacy-vs-per-user) below). The top of the config page shows this same summary, with the saved mode marked.

- **Legacy (single shared Grafana account):** the grants are a **display filter inside GLPI only**. Every GLPI user who holds at least one dashboard grant authenticates to Grafana as the shared dedicated user, so from Grafana's perspective they are all the same user and can potentially reach any dashboard, folder or data source that user can — not just the ones granted in GLPI. Configure that user with the minimum permissions it needs: access only to the folders and dashboards you intend to show inside GLPI, and nothing else.
- **One Grafana account per GLPI user:** each GLPI user gets their own Grafana account and the plugin mirrors its grants onto that account's Grafana permissions, so Grafana itself enforces them. Grant changes are pushed right away; group, profile and entity membership changes reach Grafana with the next run of the permission sync automatic action. Here the dedicated user must be a **Grafana Server Admin**, which makes its credentials, saved in GLPI, the sensitive part: keep access to them restricted.

In both modes, without the [reverse proxy](#reverse-proxy-mode-removing-the-token-from-the-url) each dashboard's URL carries a short-lived token; the reverse proxy removes it.

### Auth mode: legacy vs. per-user

In the **Connection** tab of the config page, **Authentication mode** controls how GLPI users authenticate to Grafana:

| Mode | Behaviour |
|---|---|
| **Legacy (single shared Grafana account)** | The original behaviour described above: every GLPI user with at least one dashboard grant authenticates as the same shared Grafana account. Simple to set up, but that account's own Grafana permissions are the real security boundary, not GLPI's grants. |
| **One Grafana account per GLPI user** | The plugin provisions a dedicated Grafana account for each GLPI user the first time they become covered by a dashboard grant (lazy — most instances will never have one account per GLPI user, only per user who actually sees something), and mirrors this plugin's Group/Profile/Entity/User grants onto that account's own Grafana dashboard permissions. Each GLPI user is then a distinct Grafana user, so Grafana itself enforces exactly what GLPI granted — no shared-account blast radius. |

**Defaults:** a brand new install (no prior configuration of this plugin at all) starts with `per_user` + the reverse proxy enabled already turned on. An existing install being upgraded to a version that includes this feature keeps behaving exactly as it did before (`legacy`, proxy off) — nothing changes automatically, since the proxy needs infrastructure configured first (below), and this distinction is made once, at install/upgrade time, not re-evaluated later.

**Requirements for `per_user` mode:**
- The **Dedicated Grafana user** (Connection tab) must have **Grafana Server Admin** rights (not just an org Admin role) — the plugin uses the `admin/users` API to create accounts on demand, which only a Server Admin can call.
- A GLPI cron task, **Sync Grafana dashboard permissions**, runs periodically (Setup > Automatic actions) to pick up Group/Profile/Entity membership changes (a user added to a group, a profile granted in a new entity, etc.) and push the resulting permission changes to Grafana. This is asynchronous — a membership change in GLPI can take up to one cron cycle to be reflected in Grafana's own permissions.
- Switching the toggle from `legacy` to `per_user` and saving triggers an immediate one-time migration: every dashboard with at least one grant gets its permissions resynced on the spot (no need to wait for the cron), based on GLPI's grants at that moment.

Switching `per_user` to `legacy` does **not** delete the per-user Grafana accounts the plugin created — it simply stops using them; the shared account (legacy mode) takes over authentication again.

### Reverse proxy mode (removing the token from the URL)

By default — in both `legacy` and `per_user` modes — the dashboard iframe's `src` includes the JWT as a URL query parameter (`?auth_token=…`). This is necessary for Grafana's `auth.jwt` method, but it means the token can end up in browser history, referrer headers, or (if you didn't follow the log-redaction recommendation above) access logs.

The **Route dashboards through a reverse proxy** checkbox (Reverse proxy tab) removes the token from the URL entirely, by having your own nginx/Apache in front of Grafana assert the user's identity directly from the GLPI session cookie, instead of from a token in the URL. This requires extra infrastructure configuration (below) and is opt-in — existing installs keep working exactly as before until you enable it.

> **Note:** The proxy only changes how identity reaches Grafana (via a trusted header instead of a token in the URL) — it works independently of the auth mode. In `legacy` mode, every user is still the same shared Grafana account underneath; in `per_user` mode, each GLPI user is its own Grafana account. You can combine the proxy with either auth mode.

> **Tip:** the **Setup guide** tab of the plugin's config page (`https://your-glpi-url/plugins/grafana/front/config.php#setup`) generates every block below with your own values (proxy secret, embed path, GLPI origin…) — prefer it over adapting these examples by hand.

**How it works:** nginx uses a subrequest (`auth_request`) to GLPI's `front/auth_check.php` on every dashboard request. That endpoint reads the GLPI session cookie and returns `200` with an `X-Grafana-User` header (the Grafana username to authenticate as) if the GLPI user is logged in and covered by at least one dashboard grant, or `401`/`403` otherwise. Your proxy then forwards that header to Grafana, which is configured to trust it (`auth.proxy`) instead of expecting a JWT.

![Reverse proxy tab](./docs/screenshots/proxyTabEn.png "Reverse proxy tab")

**Setup steps:**

1. **Proxy base URL and embed path.** The dashboard iframe needs to be loaded from the same origin that already holds your GLPI session cookie — in almost every real deployment that's your **GLPI URL**, not the Grafana URL above (that field stays pointed at Grafana's real address, used for the plugin's server-to-server API calls). Set:
   - **Proxy base URL**: your GLPI URL (e.g. `https://your-glpi-url`). Leave empty only if nginx/Apache genuinely reverse-proxies Grafana under the very same domain as the Grafana URL field above — the two URLs being identical is the exception, not the rule.
   - **Proxy embed path**: the location path your web server config below uses for the authenticated embed route (e.g. `/embed`). Neither field is something the plugin computes or validates beyond basic shape — they're a plain mirror of whatever you set up in your own web server config in step 2.
2. **Configure your web server — on whatever serves your GLPI URL**, not Grafana's. The `auth_check.php` subrequest needs to read the GLPI session cookie, which the browser only ever sends to GLPI's own origin; nginx/Apache can still forward the actual dashboard content to Grafana over the network from there, Grafana doesn't need to be on the same host. Example for **nginx**:

   This example is more involved than a single `location` block — it's been through a real production debugging pass (dashboards with live data, not just the iframe's initial load), and each piece below exists because removing it broke something concrete. Add this once, in the `http {}` block of `nginx.conf` (skip if some other site already defines it):

   ```nginx
   # Needed by every websocket-upgrading location below (Grafana Live).
   map $http_upgrade $connection_upgrade {
       default upgrade;
       ''      close;
   }
   ```

   Two small include files keep the per-location blocks below from repeating themselves — adjust the upstream address/scheme to your own Grafana:

   ```nginx
   # /etc/nginx/snippets/grafana-auth.conf
   auth_request /plugins/grafana/front/auth_check.php;
   auth_request_set $grafana_user $upstream_http_x_grafana_user;
   # Strip any client-supplied value first, then set our own — never
   # trust this header coming from the browser.
   proxy_set_header X-WEBAUTH-USER "";
   proxy_set_header X-WEBAUTH-USER $grafana_user;
   # Lets the Grafana-side config (step 4 below) tell this GLPI-originated
   # request apart from someone hitting Grafana's own URL directly. Copy
   # the exact value from the plugin's config page ("Proxy shared
   # secret") — never type it by hand on either side.
   proxy_set_header X-Glpi-Grafana-Secret "your-plugin-config-proxy-secret";
   ```

   ```nginx
   # /etc/nginx/snippets/grafana-upstream.conf
   proxy_pass http://your-grafana-host:3000; # Grafana's real address, reached over the network
   # Sends the upstream's host name in the TLS handshake (SNI) when
   # proxy_pass is https://; ignored on http://. Without it, a Grafana
   # behind a proxy serving several TLS sites (Nginx Proxy Manager, a
   # shared nginx…) fails the handshake and every request gets a 502.
   proxy_ssl_server_name on;
   ```

   ```nginx
   server {
       # ... your existing GLPI server block (the one serving your GLPI URL) ...

       # Internal-only: the auth_request subrequest target. Never exposed
       # directly — nginx calls this internally, the browser never does.
       location = /plugins/grafana/front/auth_check.php {
           internal;
           fastcgi_pass unix:/run/php/php8.3-fpm.sock; # same pool as the rest of GLPI
           include fastcgi_params;
           fastcgi_param SCRIPT_FILENAME $document_root/index.php;
           fastcgi_param SCRIPT_NAME /index.php;
           # Required: auth_request otherwise forwards the ORIGINAL
           # request's HTTP method into this subrequest. Any POST through
           # /api/ (every panel's actual data query, e.g. /api/ds/query)
           # would then reach this endpoint as a body-less POST too, and
           # go through GLPI's own CSRF check, which rejects it with a
           # 403 whenever the browser doesn't mark it as same-origin —
           # breaking every panel's data load. The check only asks "is
           # this session allowed?": GET is always the right method.
           # This is a plain nginx auth_request + GLPI
           # interaction, unrelated to Grafana's version or your network
           # topology — skipping it is the single most common way this
           # whole setup silently half-breaks (iframe loads, no data).
           fastcgi_param REQUEST_METHOD GET;
           # Overrides the $request_uri that "include fastcgi_params"
           # just set above: $request_uri stays fixed to the ORIGINAL
           # client request's URI for the whole life of an auth_request
           # subrequest, so without this override GLPI's router would see
           # the outer "/embed/..." (or "/api/...") URL instead of this
           # location's own path. $uri does get recalculated per
           # subrequest, which is what makes this work.
           fastcgi_param REQUEST_URI $uri;
           fastcgi_pass_request_body off;
           fastcgi_param CONTENT_LENGTH "";
       }

       # Authenticated embed route — must match "Proxy embed path" above.
       # root_url/serve_from_sub_path are intentionally left untouched in
       # grafana.ini (Grafana still thinks it's served from "/"), so this
       # location compensates for the "/embed" prefix itself: strip it
       # before proxying, and patch the handful of asset/app-state
       # references in the response that assume being served from "/".
       location /embed/ {
           include snippets/grafana-auth.conf;

           # sub_filter needs to see uncompressed text to match against.
           proxy_set_header Accept-Encoding "";
           gunzip on;
           proxy_hide_header Content-Encoding;

           # On an auth failure (eg. a missing/wrong proxy secret, see
           # step 4), Grafana redirects to its own native login with a
           # relative "Location: /login?redirectTo=..." header. nginx
           # auto-completes that into an absolute URL using the scheme
           # of its connection to Grafana (plain http), not the browser's
           # (https) — the browser then blocks it as mixed content and
           # the iframe goes blank. Force https and the real host, and
           # keep the "/embed" prefix so the redirect lands back in this
           # same location instead of GLPI's own (unrelated) /login.
           proxy_redirect ~^(https?://[^/]+)?/login(.*)$ https://$host/embed/login$2;

           proxy_buffer_size 128k;
           proxy_buffers 4 256k;
           proxy_busy_buffers_size 256k;

           sub_filter_once off;
           sub_filter_types text/html text/css application/javascript application/json;
           # Static assets/images resolve via plain relative-URL
           # resolution against <base href="/">, which stays "/" — add
           # the prefix back so they still resolve under /embed/.
           sub_filter 'public/build/' 'embed/public/build/';
           sub_filter 'public/img/'   'embed/public/img/';
           # Tells Grafana's own frontend (React Router's basename, and
           # its plugin/module loader) what prefix to expect. Without
           # this, the dashboard HTML loads but the page immediately
           # shows Grafana's own "Page not found".
           sub_filter '"appSubUrl":""' '"appSubUrl":"/embed"';

           rewrite ^/embed/(.*)$ /$1 break;
           include snippets/grafana-upstream.conf;
       }

       # Grafana Live (WebSocket) under the "/embed" prefix: once
       # appSubUrl is set above, Grafana's own Live client starts
       # requesting the websocket at "/embed/api/live/ws" instead of
       # "/api/live/ws" — needs its own location with the upgrade
       # headers, since /embed/ above doesn't do a websocket upgrade.
       location /embed/api/live/ {
           include snippets/grafana-auth.conf;
           proxy_http_version 1.1;
           proxy_set_header Upgrade $http_upgrade;
           proxy_set_header Connection $connection_upgrade;
           rewrite ^/embed/(.*)$ /$1 break;
           include snippets/grafana-upstream.conf;
       }

       # Plain (non-prefixed) API — Grafana's own frontend still calls
       # this directly for a lot of its own API traffic (not everything
       # goes through appSubUrl), so it needs the same auth_request.
       location /api/ {
           include snippets/grafana-auth.conf;
           include snippets/grafana-upstream.conf;
       }

       # Plain (non-prefixed) Grafana Live — some Live client code paths
       # still build the websocket URL without the appSubUrl prefix;
       # keep both this and /embed/api/live/ above.
       location /api/live/ {
           include snippets/grafana-auth.conf;
           proxy_http_version 1.1;
           proxy_set_header Upgrade $http_upgrade;
           proxy_set_header Connection $connection_upgrade;
           include snippets/grafana-upstream.conf;
       }

       # Grafana's aggregated (Kubernetes-style) API, used by App
       # Platform features on Grafana 10.3+/11+. Harmless to include even
       # on an older Grafana that never calls it.
       location /apis/ {
           include snippets/grafana-auth.conf;
           include snippets/grafana-upstream.conf;
       }

       # Feature-flag evaluation (OpenFeature). Low-impact if left
       # broken — dashboards still render, only client-side feature
       # flags fail to evaluate — but cheap to proxy correctly.
       location /ofrep/ {
           include snippets/grafana-auth.conf;
           include snippets/grafana-upstream.conf;
       }

       # Grafana's bundled "App Platform" apps (explore-traces,
       # lokiexplore, metrics-drilldown, pyroscope, and any future one
       # following the same naming convention) build their asset URLs
       # from window.location.origin instead of respecting appSubUrl —
       # they need a plain pass-through at the real, un-prefixed
       # public/plugins/ path, with no auth_request.
       location ~ ^/public/plugins/grafana-[\w-]+-app/ {
           include snippets/grafana-upstream.conf;
       }
   }
   ```

   Requires the `ngx_http_auth_request_module` — on Debian/Ubuntu, the default `nginx`/`nginx-light` package doesn't include it; `nginx-extras` or `nginx-full` do (same nginx, just compiled with more modules — your config and other sites keep working after switching). After installing, **restart** nginx rather than reload (`systemctl restart nginx`) — a plain `reload` keeps the old binary running in memory and won't pick up the new module.

   **If there's another reverse proxy/load balancer in front of this nginx** (an edge proxy terminating TLS, Nginx Proxy Manager, Cloudflare, a cloud LB, etc.) — not Grafana's own front door, but something sitting in front of the GLPI vhost above — make sure it forwards `Upgrade`/`Connection` request headers unmodified. Some of these (Nginx Proxy Manager in particular) have a "trust upstream forwarded headers"-style toggle that, left off, silently strips those two headers before they ever reach this config; the symptom is a generic `400 Bad Request` on the Grafana Live websocket with no indication of where it came from, even though every `location` above is correct. This has nothing to do with any `location` block — it's a property of whatever sits in front of this nginx, if anything does.

   **Apache on the GLPI side:** there is no built-in Apache equivalent of nginx's `auth_request`, which this whole mode relies on to ask GLPI, on every request, which user is logged in:
   - `mod_lua` cannot make subrequests and has no HTTP client.
   - `mod_authnz_fcgi` (2.4.10+) is the closest module — it delegates the decision to a FastCGI "authorizer" — but it forwards the original request's `SCRIPT_FILENAME`, `REQUEST_URI` and `REQUEST_METHOD` with no way to override them, and only talks TCP. It cannot call GLPI's `auth_check.php` through PHP-FPM (and would reproduce the POST/CSRF problem described above); it would need a separate authorizer application, which this plugin does not ship.

   If GLPI is served by Apache, either put nginx in front of it for the embed path (the config above, proxying everything else to Apache), or keep the proxy disabled and use the token-in-URL mode. The Grafana side (step 4) works with Apache.

   The key invariant of the GLPI-side config: the `X-WEBAUTH-USER` value is always stripped from the inbound request first, then set only from the `auth_check.php` subrequest's result — a client can never forge it.

3. **Configure Grafana** (`grafana.ini`):

   ```ini
   [auth.proxy]
   enabled = true
   header_name = X-WEBAUTH-USER
   header_property = username
   auto_sign_up = false
   whitelist = 127.0.0.1, ::1

   [live]
   allowed_origins = https://your-glpi-url
   ```

   - `whitelist` must list the IP(s) your nginx/Apache connects to Grafana from — Grafana only trusts the proxy header from these addresses.
   - `auto_sign_up = false` is deliberate: in `per_user` mode the plugin already creates accounts via the Admin API, so Grafana should never silently create one on its own from an unrecognized header value; in `legacy` mode the shared account already exists too.
   - `auth.proxy` can coexist with `auth.jwt` (used when the proxy checkbox is off) — leave `[auth.jwt]` as configured earlier; Grafana tries `auth.proxy` first for requests carrying the trusted header, and that header only reaches Grafana through the `/embed` location above.
   - **`[live] allowed_origins` is required, not optional, whenever "Proxy base URL" differs from "Grafana URL"** (the normal case — see step 1): the browser's dashboard page runs on your GLPI origin, so the `Origin` header on Grafana Live's websocket upgrade request is your GLPI URL, not Grafana's own. Grafana Live only validates `Origin` against its own `root_url` by default; without this, every websocket connection fails with a generic `400 Bad Request` that gives no indication this is the cause. This setting is unrelated to `auth.proxy`/the reverse proxy nginx config above — it's a separate Grafana-side check, so no nginx change fixes it.
   - Restart Grafana after changing `grafana.ini`.

4. **Protect direct access to Grafana against identity spoofing — mandatory, not optional.** `auth.proxy`'s `whitelist` above only restricts by source IP, and in most deployments everything that reaches Grafana — the legitimate embedded traffic from GLPI's web server, *and* anyone hitting your Grafana URL directly — arrives from the same place (typically `localhost`, since whatever fronts Grafana itself usually proxies to it over loopback). The whitelist can't tell those two apart. Without this step, **anyone who can reach your Grafana URL directly can set `X-WEBAUTH-USER` themselves and authenticate as any Grafana user — including an admin — with no GLPI session at all.**

   Close this with the **Proxy shared secret** shown (with a copy button) on the plugin's config page — a random value the plugin generates for you, already sent as the `X-Glpi-Grafana-Secret` header by the `grafana-auth.conf` snippet in step 2. Configure whatever directly serves your Grafana URL (its own web server, likely on a different host than GLPI's) to only trust `X-WEBAUTH-USER` when that secret is present and correct. Example for **nginx**:

   ```nginx
   # On the server that directly fronts your Grafana URL — not the GLPI
   # vhost from step 2, the other side.
   map $http_x_glpi_grafana_secret $trusted_webauth_user {
       default                            "";
       "your-plugin-config-proxy-secret"  $http_x_webauth_user;
   }

   server {
       # ... your existing Grafana server block ...

       location / {
           # Only ever forwards X-WEBAUTH-USER when the secret above
           # matched — a direct request to this URL, lacking it, always
           # gets "" here regardless of what X-WEBAUTH-USER value the
           # client itself tried to send, and falls through to Grafana's
           # own native login instead.
           proxy_set_header X-WEBAUTH-USER $trusted_webauth_user;
           proxy_pass http://localhost:3000; # Grafana itself
       }
   }
   ```

   Unconditionally clearing `X-WEBAUTH-USER` here (`proxy_set_header X-WEBAUTH-USER "";` with nothing else) is **not** a safe alternative — it would also block the legitimate header coming from GLPI's embed flow, since both arrive at this point indistinguishably. The `map` above is what lets the legitimate one through while still rejecting a spoofed one. If you ever regenerate the secret from the plugin's config page, update this value to match — until you do, the proxy stops authenticating anyone (regenerating does **not** affect native Grafana logins, only the proxy path).

   Example for **Apache** (requires `mod_setenvif` and `mod_headers`). It only uses standard Apache directives, but unlike the nginx one it has **not** been tested against a real installation — verify it before relying on it:

   ```apache
   # On the server that directly fronts your Grafana URL — not GLPI's.
   <VirtualHost *:443>
       # ... your existing Grafana virtual host ...

       # Keep X-WEBAUTH-USER only when the shared secret matches; a direct
       # request lacking it gets the header removed (native login).
       SetEnvIf X-Glpi-Grafana-Secret "^your-plugin-config-proxy-secret$" GLPI_GRAFANA_TRUSTED
       RequestHeader unset X-WEBAUTH-USER env=!GLPI_GRAFANA_TRUSTED

       # ... your existing ProxyPass / ProxyPassReverse to Grafana ...
   </VirtualHost>
   ```

5. Enable the **Route dashboards through a reverse proxy** checkbox in the **Reverse proxy** tab and save.
6. Open the **Diagnostics and actions** tab and check that it reports no errors (see [Diagnostics](#diagnostics) below).

### Several GLPI instances with the same Grafana

One Grafana can serve more than one GLPI (eg. production and a test instance), with these limits:

- **Reverse proxy mode:** each GLPI generates its own proxy shared secret. Add one line per GLPI to the `map` of the web server in front of Grafana instead of replacing the existing one, and list every GLPI origin in `[live] allowed_origins` (comma-separated).
- **Token mode (JWT):** `[auth.jwt]` accepts a single `jwk_set_url`, so only one GLPI can sign the tokens Grafana accepts.
- **Per-user mode:** each GLPI syncs dashboard permissions as if it were the only one; on the same dashboards, the last sync overwrites the other's. Give each GLPI its own dashboards.

### Diagnostics

The **Diagnostics and actions** tab of the config page checks the **saved** configuration — on the GLPI side, through Grafana's API, and from your own browser — and changes nothing. The checks run when the tab is opened (and with its **Run the checks** button), not on every load of the config page, since they call Grafana.

Every row is green (OK), yellow (warning) or red (error), with what was found and, where useful, a 💡 hint on what to check. A check the configured mode doesn't use is marked *Not applicable*, and one that couldn't run because an earlier one failed is marked *Skipped* — both say why. With the reverse proxy disabled, its checks are hidden, unless they find a problem.

![Diagnostics tab](./docs/screenshots/checksTabEn.png "Diagnostics and actions tab")

| Group | What it checks |
|---|---|
| GLPI side | Grafana URL, user and password are saved; whether GLPI's outbound proxy is used for Grafana, and whether Grafana's address needs the private network exception (see [Letting GLPI reach Grafana](#letting-glpi-reach-grafana)); in proxy mode, the shared secret, the proxy base URL (that it is GLPI's own URL) and the embed path; in `per_user` mode, that the permission sync automatic action is registered, enabled and has run. |
| Grafana account | The dedicated user can log in to Grafana's API; in `per_user` mode, that it is a Grafana Admin. API errors come with a hint by cause (DNS, connection refused, timeout, untrusted certificate, wrong password, wrong URL, redirect, address refused by GLPI because it is on a private network). |
| Grafana settings (grafana.ini) | The settings Grafana is actually running with, compared with what the Setup guide asks for: `allow_embedding`, then `[auth.proxy]` and `[live] allowed_origins` in proxy mode, or `[auth.jwt]` (`jwk_set_url` pointing to this GLPI, `url_login`, `enable_login_token`, `username_claim`, `expect_claims`) otherwise. Requires the dedicated user to be a Grafana Admin; without it this group is skipped and `grafana.ini` has to be compared by hand. |
| Security | Sends Grafana's URL a request with only the `X-WEBAUTH-USER` header (the dedicated user's own login — no password, no shared secret): Grafana must **not** log it in. Also runs with the proxy disabled, in case `[auth.proxy]` was left enabled in Grafana. Only the configured Grafana URL is tested; other addresses Grafana may be reachable at are not. |
| From this browser (proxy mode) | A request to `<proxy base URL><embed path>/api/user` and a Grafana Live websocket to `<embed path>/api/live/ws`, with your GLPI session — the same path a dashboard's iframe takes. Tells apart a rejection by GLPI's web server (`auth_check.php`), by Grafana (usually a shared secret mismatch), a missing nginx location, and an unreachable upstream. Browsers don't expose why a websocket failed, so that row lists the usual causes in order. In `per_user` mode, run it as a user with at least one dashboard grant: GLPI rejects everyone else by design. |

Not covered: whether **Grafana's server** can reach the JWKS URL (see *JWKS troubleshooting* above), and anything only visible in Grafana's or the web server's own logs — rejected `auth_check.php` requests are logged in the plugin's `grafana-errors.log`, in GLPI's log directory.

---

## Español

Este plugin es una versión modificada del [plugin de Metabase para GLPI](https://github.com/pluginsGLPI/metabase) que permite incrustar tableros de Grafana directamente en GLPI.

## Requisitos

- GLPI 12.x (para GLPI 11.x, ver la rama `support/glpi11`; para GLPI 10.x, la rama `support/glpi10`)
- PHP 8.3+
- Una instancia de Grafana accesible desde el servidor de GLPI (si está en una red privada, hay que habilitarla: ver [Permitir que GLPI llegue a Grafana](#permitir-que-glpi-llegue-a-grafana))

## Instalación

1. Descargar el zip de la última versión desde la [página de Releases](../../releases).
2. Extraer la carpeta `grafana` dentro de `<raiz_glpi>/plugins/`.
3. En GLPI: **Configuración > Complementos**, buscar Grafana y hacer clic en **Instalar**, luego en **Activar**.

## Funcionalidades

- Incrustar tableros de Grafana directamente dentro de GLPI
- Permisos granulares: asignar acceso a tableros por usuario, grupo, perfil o entidad
- Enviar datos de sesión de GLPI a Grafana como variables de URL (usuario, entidad, perfil, grupos, idioma)
- Establecer un tablero por defecto por perfil o usuario
- Vista de árbol de tableros con soporte de carpetas
- Guía de configuración que genera los bloques de `grafana.ini` y del servidor web con los valores de tu instancia
- Pestaña de diagnóstico que chequea el lado de GLPI, la configuración de Grafana y la cadena del reverse proxy, con pistas de qué corregir

## Configuración del plugin

### Configuración en GLPI

El plugin tiene su propia página de configuración (**Configuración > Grafana**, o el ícono de engranaje en Configuración > Plugins), organizada en pestañas. Su pestaña **Guía de configuración** recorre toda la puesta en marcha y genera cada bloque de configuración descrito en este README (`grafana.ini`, nginx, el servidor web del lado de Grafana) ya completado con los valores de tu instancia — los ejemplos de abajo son la referencia detrás de esa guía.

![Pestaña Conexión](./docs/screenshots/connectionTabEs.png "Pestaña Conexión de la página de configuración del plugin")

Las pestañas:

- **Conexión**
  - **URL de Grafana**: la URL base de Grafana (incluida su subruta, si se sirve desde una), usada por las llamadas de API servidor-a-servidor del plugin.
  - **Usuario dedicado de Grafana** y **Contraseña del usuario dedicado de Grafana**: la cuenta de Grafana que usa el plugin para llamar a la API y listar los tableros. En modo `legacy` es además la cuenta con la que todos los usuarios de GLPI ven los tableros — ver [Modelo de seguridad](#modelo-de-seguridad).
  - **Modo de autenticación**: ver [Modo de autenticación](#modo-de-autenticación-legacy-vs-por-usuario).
- **Proxy inverso**: el modo opcional que saca el token de la URL del tablero — ver [Modo reverse proxy](#modo-reverse-proxy-sacar-el-token-de-la-url).
- **JWT / modo sin proxy** (solo se usa sin el proxy inverso)
  - **Duración del token JWT (minutos)**: duración del token que autentica cada tablero en Grafana. El valor por defecto y el mínimo son ambos 3 minutos — aumentarlo si el refresh del iframe que esto provoca se vuelve molesto; el plugin renueva el token automáticamente 2 minutos antes de que expire. Tiempos más cortos reducen la ventana de exposición si un token es interceptado desde una URL o un log.
  - **URL JWKS**: de dónde Grafana obtiene las claves para verificar esos tokens — el `jwk_set_url` de la sección siguiente.
- **Apariencia**: **Tema claro de Grafana** muestra los tableros con el tema claro de Grafana en lugar del oscuro.
- **Variables de contexto**: ver [Variables de sesión](#variables-de-sesión).
- **Guía de configuración**: la puesta en marcha paso a paso, con cada bloque de configuración generado con tus valores.
- **Diagnóstico y acciones**: ver [Diagnóstico](#diagnóstico) y [Rotación de claves](#rotación-de-claves).

El botón **Gestionar permisos de tableros**, arriba de todo en la página, abre la [página de permisos](#configuración-de-permisos).

### Permitir que GLPI llegue a Grafana

GLPI 12 solo deja que los requests del lado del servidor lleguen a redes privadas y loopback (`localhost`, `10.x`, `172.16-31.x`, `192.168.x`, …) para los contextos listados en `GLPI_SERVERSIDE_URL_ALLOWED_PRIVATE_NETWORKS_CONTEXTS`. Las llamadas a la API del plugin corren en el contexto `GlpiPlugin\Grafana\Config`: si Grafana está en una dirección así (la mayoría de las instalaciones), hay que agregarlo en `<raiz_glpi>/config/local_define.php`:

```php
<?php
define('GLPI_SERVERSIDE_URL_ALLOWED_PRIVATE_NETWORKS_CONTEXTS', [
    'Agent', // los valores por defecto de GLPI: definir la constante los reemplaza,
    'Auth',  // así que hay que mantenerlos (y cualquier otro contexto que ya esté)
    'GlpiPlugin\Grafana\Config',
]);
```

Si el archivo ya define la constante, agregar la línea del plugin a esa lista (definirla dos veces falla). La pestaña **Guía de configuración** genera este bloque con los contextos que tu instancia permite hoy, y la pestaña **Diagnóstico** lo verifica.

Si GLPI usa un proxy de salida (**Configuración > General > Sistema**), las llamadas del plugin pasan por él, y a un Grafana interno normalmente no se llega por ahí: elegir **Grafana** en **Exclusiones del proxy** para que GLPI se conecte directo. En ese caso aplica la restricción de redes privadas de arriba.

### Configuración del servidor Grafana

Sin el proxy inverso, Grafana autentica cada tablero con un token firmado en la URL del iframe. Poner esto en el `grafana.ini` y reiniciar Grafana (la pestaña **Guía de configuración** genera este mismo bloque con tus URLs ya completadas; para el proxy inverso, ver [su propia sección](#modo-reverse-proxy-sacar-el-token-de-la-url)):

```ini
[security]
allow_embedding = true

[auth.jwt]
enabled = true
enable_login_token = true
header_name = X-JWT-Assertion
username_claim = sub
url_login = true
jwk_set_url = https://tu-url-de-glpi/plugins/grafana/front/jwks.php
# Rechaza los tokens que no emitió este plugin para este Grafana. Sin claim
# sub a propósito: en modo por usuario cambia con cada usuario de GLPI.
expect_claims = {"iss": "glpi_plugin", "aud": "https://tu-url-de-grafana"}
```

- `allow_embedding` va en `[security]`, no en `[auth.jwt]`: sin eso, los navegadores se niegan a mostrar Grafana dentro del iframe de GLPI.
- `jwk_set_url` es la **URL JWKS** que se muestra en la pestaña **JWT / modo sin proxy**.
- `enable_login_token` hace que Grafana conserve la sesión que abrió el token, para que carguen los paneles del tablero.

**Claims JWT:** El plugin emite los tokens con `iss` = `glpi_plugin`, un claim `aud` (audience) con la URL de Grafana, un `sub` con el usuario de Grafana, y un claim `jti` (JWT ID) con un valor aleatorio único por token. Grafana ignora `iss`/`aud` a menos que `expect_claims` los exija, como arriba. **No** fijar `"sub"` ahí: eso solo funciona en modo `legacy` — en modo `per_user` (ver [Modo de autenticación](#modo-de-autenticación-legacy-vs-por-usuario)) cada usuario de GLPI tiene su propio `sub`, así que uno fijo rechaza a todos menos a una cuenta. El claim `jti` no es utilizado actualmente por Grafana y se incluye por compatibilidad futura.

**Recomendación — limpiar auth_token de los logs:** El JWT se envía como parámetro de URL (`?auth_token=…`), por lo que puede aparecer en los logs de acceso del reverse proxy de Grafana. Para evitarlo, configurar el proxy para redactar u omitir ese parámetro de los logs. Ejemplo para nginx:

```nginx
# Formato de log personalizado que omite el query string
log_format grafana_safe '$remote_addr - $remote_user [$time_local] '
                        '"$request_method $uri" $status $body_bytes_sent';
# Usar este formato en la directiva access_log del upstream de Grafana
```

Para Apache, usar una directiva `CustomLog` con un formato que registre `%U` (ruta sin query string) en lugar de `%r`.

**Sobre el `kid` (key ID):** El plugin deriva el header `kid` automáticamente a partir de un hash de su clave pública actual, así que cambia solo cada vez que se regenera el par de claves (por ejemplo, después de un reinstall, o rotando las claves desde la página de configuración — ver [Rotación de claves](#rotación-de-claves) más abajo). No configures `key_id` ni `key_file` manualmente en tu `grafana.ini` — el plugin depende de `jwk_set_url` para publicar su clave de forma dinámica, y un `key_id`/`key_file` estático entraría en conflicto con eso y dejaría de funcionar la próxima vez que rote la clave.

**Troubleshooting de JWKS:** Si los logs de Grafana muestran `failed to verify JWT: EOF` o un error similar relacionado al JWKS, revisá lo siguiente:
- **La URL del JWKS tiene que ser alcanzable directamente desde el servidor de Grafana**, no solo desde tu navegador. Probala desde el propio host de Grafana:
  ```bash
  curl -v https://tu-url-de-glpi/plugins/grafana/front/jwks.php
  ```
  Debería devolver `200` con un body JSON tipo `{"keys": [...]}`. Un redirect (`3xx`) o una página HTML en vez de JSON usualmente significa que algo delante de GLPI está bloqueando la request.
- **Si tu instancia de GLPI usa SSO/SAML**, asegurate de excluir explícitamente `front/jwks.php` del redirect de login forzado. Las integraciones de SSO suelen interceptar por defecto cualquier request sin sesión; como quien pide este endpoint es el servidor de Grafana (no un navegador logueado), necesita poder alcanzarlo sin disparar el flujo de login de SSO.
- Si la URL responde bien pero la autenticación sigue fallando con un error de firma, reiniciá Grafana para que vuelva a pedir el JWKS — lo cachea por un tiempo.

### Variables de sesión

El plugin puede enviar datos de la sesión de GLPI a los tableros de Grafana como variables de URL (`var-*`). Esto permite que Grafana filtre o personalice los tableros según el contexto del usuario conectado.

En la pestaña **Variables de contexto** de la página de configuración, activar las variables que se quieran enviar:

![Pestaña Variables de contexto](./docs/screenshots/contextVarsEs.png "Pestaña Variables de contexto")

Variables disponibles:

| Variable | Descripción |
|---|---|
| `var-glpi_user_id` | ID de usuario |
| `var-glpi_username` | Nombre de usuario (login) |
| `var-glpi_firstname` | Nombre |
| `var-glpi_lastname` | Apellido |
| `var-glpi_entity_id` | ID de entidad activa |
| `var-glpi_entity_name` | Nombre de entidad activa |
| `var-glpi_entity_ids` | Todos los IDs de entidades activas (separados por coma) |
| `var-glpi_profile_id` | ID de perfil activo |
| `var-glpi_profile_name` | Nombre de perfil activo |
| `var-glpi_groups` | Grupos (IDs separados por coma) |
| `var-glpi_language` | Idioma |

Para usarlas en Grafana, crear variables de tablero con los mismos nombres (sin el prefijo `var-`).

> **Nota:** Estas variables son simples parámetros de templating de Grafana, enviados como query params en la URL — no son un mecanismo de control de acceso. Grafana no verifica que el valor de la URL corresponda al usuario que realmente está viendo el tablero; simplemente lo usa para filtrar o personalizar los paneles del tablero, igual que cualquier otra variable de tablero. Si un panel usa alguna de estas variables para restringir qué datos muestra (por ejemplo, filtrando por entidad), esa restricción tiene que estar garantizada del lado de Grafana/el data source (por ejemplo, con los permisos de datos propios de la cuenta), y no asumirse a partir del valor que GLPI haya enviado.

### Configuración de permisos

Una vez configurado todo, hacer clic en el botón **Gestionar permisos de tableros**, arriba de todo en la página de configuración del plugin, para abrir la página de gestión de permisos.

Desde ahí se puede asignar acceso a tableros individualmente a usuarios, grupos, perfiles o entidades. Cada entrada permite seleccionar qué tableros específicos son visibles.

![Página de permisos de tableros](./docs/screenshots/dashPermsEs.png "Página de permisos de tableros")

### Rotación de claves

La pestaña **Diagnóstico y acciones** de la página de configuración incluye un botón **Rotar las claves de firma ahora**. Al hacer clic se genera un nuevo par de claves RSA y se invalida inmediatamente todo token no utilizado — el `kid` que sirve el endpoint JWKS cambia automáticamente junto con él, así que no hay nada más que configurar del lado de Grafana.

La rotación **no** necesariamente termina las sesiones ya establecidas en Grafana: si `enable_login_token` está activo en tu `grafana.ini`, los usuarios que ya intercambiaron su JWT por una cookie de sesión de Grafana siguen funcionando normalmente hasta que esa sesión expire por su cuenta — la rotación solo afecta a los tokens que todavía no se usaron.

### Modelo de seguridad

Lo que protegen realmente los permisos de tableros de arriba depende del **Modo de autenticación** (pestaña Conexión — detalle en [Modo de autenticación](#modo-de-autenticación-legacy-vs-por-usuario) más abajo). Arriba de todo en la página de configuración se muestra este mismo resumen, con el modo guardado marcado.

- **Legacy (una única cuenta de Grafana compartida):** los permisos son únicamente un **filtro de visualización dentro de GLPI**. Todo usuario de GLPI que tenga al menos un permiso de tablero se autentica en Grafana como el usuario dedicado compartido, así que para Grafana todos son el mismo usuario y potencialmente pueden llegar a cualquier tablero, carpeta o fuente de datos a la que llegue ese usuario — no solo a los habilitados en GLPI. Configurar ese usuario con los permisos mínimos necesarios: acceso solo a las carpetas y tableros que se quieran mostrar dentro de GLPI, y nada más.
- **Una cuenta de Grafana por usuario de GLPI:** cada usuario de GLPI tiene su propia cuenta de Grafana y el plugin replica sus permisos en los permisos de esa cuenta, así que es Grafana mismo el que los hace cumplir. Los cambios de permisos se envían en el momento; los cambios de pertenencia a grupos, perfiles y entidades llegan a Grafana con la próxima ejecución de la acción automática de sincronización de permisos. Acá el usuario dedicado tiene que ser **Grafana Server Admin**, lo que convierte a sus credenciales, guardadas en GLPI, en la parte sensible: restringir el acceso a ellas.

En los dos modos, sin el [proxy inverso](#modo-reverse-proxy-sacar-el-token-de-la-url) la URL de cada tablero lleva un token de corta duración; el proxy inverso lo saca.

### Modo de autenticación: legacy vs. por usuario

En la pestaña **Conexión** de la página de configuración, **Modo de autenticación** controla cómo se autentican los usuarios de GLPI contra Grafana:

| Modo | Comportamiento |
|---|---|
| **Legacy (una única cuenta de Grafana compartida)** | El comportamiento original descrito arriba: todo usuario de GLPI con al menos un permiso de tablero se autentica con la misma cuenta compartida de Grafana. Simple de configurar, pero el límite de seguridad real son los permisos propios de esa cuenta en Grafana, no los permisos de GLPI. |
| **Una cuenta de Grafana por usuario de GLPI** | El plugin provisiona una cuenta dedicada de Grafana para cada usuario de GLPI la primera vez que queda cubierto por un permiso de tablero (de forma perezosa — la mayoría de las instancias nunca van a tener una cuenta por cada usuario de GLPI, solo por los que realmente ven algo), y refleja los permisos de Grupo/Perfil/Entidad/Usuario de este plugin en los permisos propios de esa cuenta dentro de Grafana. Cada usuario de GLPI pasa a ser un usuario distinto en Grafana, así que es Grafana mismo el que hace cumplir exactamente lo que GLPI otorgó — sin el riesgo de una cuenta compartida. |

**Valores por defecto:** una instalación nueva (sin ninguna configuración previa de este plugin) arranca directamente con `per_user` y el reverse proxy ya activado. Una instalación existente que se actualiza a una versión que incluye esta feature sigue comportándose exactamente igual que antes (`legacy`, proxy apagado) — no cambia nada solo, ya que el proxy necesita la infraestructura configurada primero (abajo), y esta distinción se hace una sola vez, al instalar/actualizar, no se vuelve a evaluar después.

**Requisitos del modo `per_user`:**
- El **Usuario dedicado de Grafana** (pestaña Conexión) debe tener permisos de **Grafana Server Admin** (no alcanza con un rol Admin de organización) — el plugin usa la API `admin/users` para crear cuentas bajo demanda, y solo un Server Admin puede llamarla.
- Una tarea cron de GLPI, **Sincronizar permisos de tableros de Grafana (modo de autenticación por usuario)**, corre periódicamente (Configuración > Acciones automáticas) para detectar cambios de membresía en Grupos/Perfiles/Entidades (un usuario agregado a un grupo, un perfil otorgado en una nueva entidad, etc.) y empujar los cambios de permisos resultantes a Grafana. Esto es asíncrono — un cambio de membresía en GLPI puede tardar hasta un ciclo de cron en reflejarse en los permisos propios de Grafana.
- Cambiar el toggle de `legacy` a `per_user` y guardar dispara una migración inmediata de una sola vez: todo tablero con al menos un permiso se resincroniza en el momento (sin esperar al cron), en base a los permisos de GLPI en ese instante.

Cambiar de `per_user` a `legacy` **no** borra las cuentas de Grafana por usuario que el plugin creó — simplemente deja de usarlas; la cuenta compartida (modo legacy) vuelve a encargarse de la autenticación.

### Modo reverse proxy (sacar el token de la URL)

Por defecto — tanto en modo `legacy` como `per_user` — la URL del iframe del tablero incluye el JWT como parámetro de query (`?auth_token=…`). Esto es necesario para el método `auth.jwt` de Grafana, pero significa que el token puede terminar en el historial del navegador, en headers de referrer, o (si no se siguió la recomendación de limpieza de logs de arriba) en logs de acceso.

El checkbox **Cargar los tableros a través de un proxy inverso** (pestaña Proxy inverso) saca el token de la URL por completo, haciendo que el propio nginx/Apache delante de Grafana afirme la identidad del usuario directamente desde la cookie de sesión de GLPI, en vez de desde un token en la URL. Esto requiere configuración adicional de infraestructura (abajo) y es opt-in — las instalaciones existentes siguen funcionando exactamente igual que antes hasta que se active.

> **Nota:** El proxy solo cambia cómo llega la identidad a Grafana (vía un header de confianza en vez de un token en la URL) — funciona de forma independiente del modo de autenticación. En modo `legacy`, todos los usuarios siguen siendo la misma cuenta compartida de Grafana por debajo; en modo `per_user`, cada usuario de GLPI es su propia cuenta de Grafana. El proxy se puede combinar con cualquiera de los dos modos.

> **Consejo:** la pestaña **Guía de configuración** de la página de config del plugin (`https://tu-url-de-glpi/plugins/grafana/front/config.php#setup`) genera cada bloque de abajo con tus propios valores (secreto del proxy, embed path, origen de GLPI…) — conviene usarla en vez de adaptar estos ejemplos a mano.

**Cómo funciona:** nginx usa una subrequest (`auth_request`) contra `front/auth_check.php` de GLPI en cada request al tablero. Ese endpoint lee la cookie de sesión de GLPI y devuelve `200` con un header `X-Grafana-User` (el nombre de usuario de Grafana con el que autenticar) si el usuario de GLPI tiene sesión iniciada y está cubierto por al menos un permiso de tablero, o `401`/`403` en caso contrario. El proxy reenvía ese header a Grafana, que está configurado para confiar en él (`auth.proxy`) en vez de esperar un JWT.

![Pestaña Proxy inverso](./docs/screenshots/proxyTabEs.png "Pestaña Proxy inverso")

**Pasos de configuración:**

1. **URL base y ruta de embebido del proxy** (pestaña **Proxy inverso**). El iframe del tablero tiene que cargarse desde el mismo origen que ya tiene la cookie de sesión de GLPI — en casi cualquier instalación real, eso es la **URL de GLPI**, no la URL de Grafana de arriba (ese campo sigue apuntando a la dirección real de Grafana, usada para las llamadas de API servidor-a-servidor del plugin). Configurar:
   - **URL base del proxy**: la URL de GLPI (por ejemplo `https://tu-url-de-glpi`). Dejar vacío solo si nginx/Apache reversea Grafana genuinamente bajo el mismo dominio que el campo URL de Grafana — que ambas URLs sean iguales es la excepción, no la regla.
   - **Ruta de embebido del proxy**: la ruta de location que usa la configuración del servidor web de abajo para la ruta de embed autenticada (por ejemplo `/embed`). Ninguno de los dos campos es algo que el plugin calcule o valide más allá de su forma básica — son un simple reflejo de lo que se configure en el paso 2.
2. **Configurar el servidor web — en lo que sea que sirva la URL de GLPI**, no la de Grafana. La subrequest de `auth_check.php` necesita leer la cookie de sesión de GLPI, que el navegador solo manda al origen propio de GLPI; desde ahí, nginx/Apache puede igual reenviar el contenido real del tablero a Grafana cruzando la red — Grafana no necesita estar en el mismo host. Ejemplo para **nginx**:

   Este ejemplo es más extenso que un solo bloque `location` — pasó por una sesión real de debugging en producción (tableros con datos reales, no solo la carga inicial del iframe), y cada pieza de abajo existe porque sacarla rompió algo concreto. Agregar esto una sola vez, en el bloque `http {}` de `nginx.conf` (omitir si algún otro sitio ya lo define):

   ```nginx
   # Lo necesita cada location con upgrade de websocket de abajo (Grafana Live).
   map $http_upgrade $connection_upgrade {
       default upgrade;
       ''      close;
   }
   ```

   Dos archivos de include chicos evitan repetir lo mismo en cada location — ajustar la dirección/esquema del upstream a tu propio Grafana:

   ```nginx
   # /etc/nginx/snippets/grafana-auth.conf
   auth_request /plugins/grafana/front/auth_check.php;
   auth_request_set $grafana_user $upstream_http_x_grafana_user;
   # Limpiar cualquier valor que mande el cliente primero, después
   # setear el propio — nunca confiar en este header si viene del navegador.
   proxy_set_header X-WEBAUTH-USER "";
   proxy_set_header X-WEBAUTH-USER $grafana_user;
   # Permite que la config del lado de Grafana (paso 4 de abajo) distinga
   # este request originado en GLPI de alguien que le pega directo a la
   # URL de Grafana. Copiar el valor exacto desde la página de config del
   # plugin ("Secreto compartido del proxy") — nunca tipearlo a mano en ninguno de
   # los dos lados.
   proxy_set_header X-Glpi-Grafana-Secret "tu-proxy-secret-de-la-config-del-plugin";
   ```

   ```nginx
   # /etc/nginx/snippets/grafana-upstream.conf
   proxy_pass http://tu-host-de-grafana:3000; # dirección real de Grafana, cruzando la red
   # Manda el nombre del host del upstream en el handshake TLS (SNI)
   # cuando el proxy_pass es https://; con http:// no hace nada. Sin
   # esto, un Grafana detrás de un proxy que sirve varios sitios TLS
   # (Nginx Proxy Manager, un nginx compartido…) corta el handshake y
   # todos los requests dan 502.
   proxy_ssl_server_name on;
   ```

   ```nginx
   server {
       # ... tu bloque server existente de GLPI (el que sirve tu URL de GLPI) ...

       # Solo interno: destino de la subrequest de auth_request. Nunca
       # expuesto directamente — nginx lo llama internamente, el navegador
       # nunca lo hace.
       location = /plugins/grafana/front/auth_check.php {
           internal;
           fastcgi_pass unix:/run/php/php8.3-fpm.sock; # mismo pool que el resto de GLPI
           include fastcgi_params;
           fastcgi_param SCRIPT_FILENAME $document_root/index.php;
           fastcgi_param SCRIPT_NAME /index.php;
           # Obligatorio: auth_request, por defecto, reenvía el método
           # HTTP del request ORIGINAL a esta subrequest. Cualquier POST
           # que pase por /api/ (la consulta real de datos de cualquier
           # panel, ej. /api/ds/query) llegaría entonces como POST acá
           # también, sin body, y pasaría por el chequeo CSRF propio de
           # GLPI, que lo rechaza con un 403 cada vez que el navegador no
           # lo marca como del mismo origen — rompiendo la carga de datos
           # de todos los paneles. El chequeo solo pregunta "¿esta sesión
           # tiene permiso?": GET siempre es el método correcto. Esto
           # es pura interacción nginx auth_request + GLPI, no depende de
           # la versión de Grafana ni de la topología de red — saltearse
           # esto es la forma más común en que todo este setup queda
           # rota a medias en silencio (el iframe carga, pero sin datos).
           fastcgi_param REQUEST_METHOD GET;
           # Pisa el $request_uri que "include fastcgi_params" acaba de
           # setear arriba: $request_uri queda fijo con la URI del
           # request ORIGINAL del cliente durante toda la vida de una
           # subrequest de auth_request, así que sin este override el
           # router de GLPI vería la URL externa "/embed/..." (o
           # "/api/...") en vez de la ruta propia de este location. $uri
           # sí se recalcula por subrequest, que es lo que hace que esto
           # funcione.
           fastcgi_param REQUEST_URI $uri;
           fastcgi_pass_request_body off;
           fastcgi_param CONTENT_LENGTH "";
       }

       # Ruta de embed autenticada — debe coincidir con "Ruta de embebido del proxy"
       # arriba. root_url/serve_from_sub_path quedan intencionalmente sin
       # tocar en grafana.ini (Grafana sigue creyendo que se sirve desde
       # "/"), así que este location compensa el prefijo "/embed" él
       # mismo: lo pela antes de proxyar, y parchea a mano las pocas
       # referencias de assets/estado de la app en la respuesta que
       # asumen que se sirve desde "/".
       location /embed/ {
           include snippets/grafana-auth.conf;

           # sub_filter necesita ver el texto sin comprimir para poder matchear.
           proxy_set_header Accept-Encoding "";
           gunzip on;
           proxy_hide_header Content-Encoding;

           # Ante un fallo de autenticación (por ejemplo, un secreto de
           # proxy ausente o incorrecto, ver paso 4), Grafana redirige a
           # su propio login nativo con un header relativo
           # "Location: /login?redirectTo=...". nginx lo completa solo a
           # una URL absoluta usando el esquema de su conexión hacia
           # Grafana (http plano), no el del browser (https) — el
           # browser lo bloquea como mixed content y el iframe queda en
           # blanco. Forzamos https y el host real, y mantenemos el
           # prefijo "/embed" para que el redirect vuelva a caer en este
           # mismo location en vez del /login propio (y no relacionado) de GLPI.
           proxy_redirect ~^(https?://[^/]+)?/login(.*)$ https://$host/embed/login$2;

           proxy_buffer_size 128k;
           proxy_buffers 4 256k;
           proxy_busy_buffers_size 256k;

           sub_filter_once off;
           sub_filter_types text/html text/css application/javascript application/json;
           # Los assets/imágenes estáticas resuelven vía resolución de URL
           # relativa contra <base href="/">, que queda en "/" — hay que
           # volver a agregar el prefijo para que sigan resolviendo bajo /embed/.
           sub_filter 'public/build/' 'embed/public/build/';
           sub_filter 'public/img/'   'embed/public/img/';
           # Le dice al frontend de Grafana (el basename de React Router,
           # y su cargador de plugins/módulos) qué prefijo esperar. Sin
           # esto, el HTML del tablero carga pero la página muestra de
           # inmediato el "Página no encontrada" propio de Grafana.
           sub_filter '"appSubUrl":""' '"appSubUrl":"/embed"';

           rewrite ^/embed/(.*)$ /$1 break;
           include snippets/grafana-upstream.conf;
       }

       # Grafana Live (WebSocket) bajo el prefijo "/embed": una vez
       # seteado el appSubUrl de arriba, el cliente de Grafana Live
       # empieza a pedir el websocket en "/embed/api/live/ws" en vez de
       # "/api/live/ws" — necesita su propio location con los headers de
       # upgrade, porque /embed/ de arriba no hace upgrade de websocket.
       location /embed/api/live/ {
           include snippets/grafana-auth.conf;
           proxy_http_version 1.1;
           proxy_set_header Upgrade $http_upgrade;
           proxy_set_header Connection $connection_upgrade;
           rewrite ^/embed/(.*)$ /$1 break;
           include snippets/grafana-upstream.conf;
       }

       # API sin prefijo — el propio frontend de Grafana sigue llamando
       # esta ruta directo para buena parte de su tráfico de API (no todo
       # pasa por appSubUrl), así que necesita el mismo auth_request.
       location /api/ {
           include snippets/grafana-auth.conf;
           include snippets/grafana-upstream.conf;
       }

       # Grafana Live sin prefijo — algunos caminos del cliente de Live
       # siguen armando la URL del websocket sin el prefijo appSubUrl;
       # mantener este location junto con /embed/api/live/ de arriba.
       location /api/live/ {
           include snippets/grafana-auth.conf;
           proxy_http_version 1.1;
           proxy_set_header Upgrade $http_upgrade;
           proxy_set_header Connection $connection_upgrade;
           include snippets/grafana-upstream.conf;
       }

       # API agregada estilo Kubernetes de Grafana, usada por las
       # features de App Platform en Grafana 10.3+/11+. No molesta
       # incluirla aunque el Grafana sea más viejo y nunca la llame.
       location /apis/ {
           include snippets/grafana-auth.conf;
           include snippets/grafana-upstream.conf;
       }

       # Evaluación de feature flags (OpenFeature). Bajo impacto si queda
       # rota — los tableros igual renderizan, solo fallan los feature
       # flags del lado del cliente — pero es barato proxyarla bien.
       location /ofrep/ {
           include snippets/grafana-auth.conf;
           include snippets/grafana-upstream.conf;
       }

       # Apps embebidas de "App Platform" de Grafana (explore-traces,
       # lokiexplore, metrics-drilldown, pyroscope, y cualquier futura que
       # siga la misma convención de nombre) arman sus URLs de assets
       # desde window.location.origin en vez de respetar appSubUrl —
       # necesitan un pass-through plano a la ruta real, sin prefijo,
       # de public/plugins/, sin auth_request.
       location ~ ^/public/plugins/grafana-[\w-]+-app/ {
           include snippets/grafana-upstream.conf;
       }
   }
   ```

   Requiere el módulo `ngx_http_auth_request_module` — en Debian/Ubuntu, el paquete `nginx`/`nginx-light` por defecto no lo incluye; `nginx-extras` o `nginx-full` sí (es el mismo nginx, compilado con más módulos — la config y el resto de los sitios siguen andando después de cambiarlo). Después de instalarlo, hay que **reiniciar** nginx, no solo recargar (`systemctl restart nginx`) — un `reload` deja el binario viejo corriendo en memoria y no toma el módulo nuevo.

   **Si hay otro reverse proxy/balanceador delante de este nginx** (un proxy de borde que termina TLS, Nginx Proxy Manager, Cloudflare, un LB de nube, etc. — no la puerta de entrada propia de Grafana, sino algo delante del vhost de GLPI de arriba), asegurarse de que reenvíe los headers `Upgrade`/`Connection` del request sin tocarlos. Algunos de estos (Nginx Proxy Manager en particular) tienen un toggle tipo "confiar en los headers reenviados por el upstream" que, apagado, pisa silenciosamente esos dos headers antes de que lleguen a esta config; el síntoma es un `400 Bad Request` genérico en el websocket de Grafana Live sin ninguna pista de dónde viene, aunque cada `location` de arriba esté bien. Esto no tiene nada que ver con ningún bloque `location` — es una propiedad de lo que sea que esté delante de este nginx, si es que hay algo.

   **Apache del lado de GLPI:** Apache no tiene un equivalente nativo del `auth_request` de nginx, que es en lo que se apoya todo este modo para preguntarle a GLPI, en cada request, qué usuario tiene sesión:
   - `mod_lua` no puede hacer subrequests ni tiene cliente HTTP.
   - `mod_authnz_fcgi` (2.4.10+) es el módulo más parecido — delega la decisión a un "autorizador" FastCGI — pero reenvía el `SCRIPT_FILENAME`, el `REQUEST_URI` y el `REQUEST_METHOD` del request original sin forma de cambiarlos, y solo habla TCP. No puede llamar a `auth_check.php` de GLPI a través de PHP-FPM (y reproduciría el problema de POST/CSRF descrito arriba); necesitaría una aplicación autorizadora aparte, que este plugin no incluye.

   Si GLPI está servido por Apache: o se pone nginx delante para la ruta de embed (la config de arriba, reenviando todo lo demás a Apache), o se deja el proxy apagado y se usa el modo con token en la URL. El lado de Grafana (paso 4) sí funciona con Apache.

   El invariante clave de la config del lado de GLPI: el valor de `X-WEBAUTH-USER` siempre se limpia primero del request entrante, y solo después se setea desde el resultado de la subrequest a `auth_check.php` — un cliente nunca puede falsificarlo.

3. **Configurar Grafana** (`grafana.ini`):

   ```ini
   [auth.proxy]
   enabled = true
   header_name = X-WEBAUTH-USER
   header_property = username
   auto_sign_up = false
   whitelist = 127.0.0.1, ::1

   [live]
   allowed_origins = https://tu-url-de-glpi
   ```

   - `whitelist` debe listar la(s) IP(s) desde las que el propio nginx/Apache se conecta a Grafana — Grafana solo confía en el header del proxy si viene de estas direcciones.
   - `auto_sign_up = false` es deliberado: en modo `per_user` el plugin ya crea las cuentas vía la API de Admin, así que Grafana nunca debería crear una silenciosamente a partir de un valor de header no reconocido; en modo `legacy` la cuenta compartida ya existe también.
   - `auth.proxy` puede convivir con `auth.jwt` (usado cuando el checkbox del proxy está apagado) — dejar `[auth.jwt]` configurado como antes; Grafana prueba `auth.proxy` primero para requests que traen el header de confianza, y ese header solo llega a Grafana a través de la location `/embed` de arriba.
   - **`[live] allowed_origins` es obligatorio, no opcional, cada vez que "URL base del proxy" es distinto de "URL de Grafana"** (el caso normal — ver paso 1): la página del tablero corre en el origen de GLPI, así que el header `Origin` del upgrade de websocket de Grafana Live es la URL de GLPI, no la propia de Grafana. Grafana Live por defecto solo valida el `Origin` contra su propio `root_url`; sin esto, cada conexión de websocket falla con un `400 Bad Request` genérico que no da ninguna pista de que esta sea la causa. Este ajuste no tiene relación con `auth.proxy`/la config de nginx de arriba — es un chequeo aparte del lado de Grafana, así que ningún cambio de nginx lo arregla.
   - Reiniciar Grafana después de cambiar `grafana.ini`.

4. **Proteger el acceso directo a Grafana contra suplantación de identidad — obligatorio, no opcional.** El `whitelist` de `auth.proxy` de arriba solo restringe por IP de origen, y en la mayoría de las instalaciones todo lo que llega a Grafana —el tráfico legítimo embebido que viene del servidor web de GLPI, **y** cualquiera que le pegue directo a la URL de Grafana— llega desde el mismo lugar (típicamente `localhost`, porque lo que sea que esté delante de Grafana suele reenviarle por loopback). El whitelist no puede distinguir entre ambos casos. Sin este paso, **cualquiera que pueda llegar directo a la URL de Grafana puede setear `X-WEBAUTH-USER` él mismo y autenticarse como cualquier usuario de Grafana —incluido un admin— sin ninguna sesión de GLPI.**

   Esto se cierra con el **Secreto compartido del proxy** que se muestra (con botón de copiar) en la pestaña **Proxy inverso** de la página de config del plugin — un valor aleatorio que el plugin genera solo, que ya se manda como header `X-Glpi-Grafana-Secret` desde el snippet `grafana-auth.conf` del paso 2. Configurar lo que sea que sirva directamente la URL de Grafana (su propio servidor web, probablemente en otro host que el de GLPI) para que solo confíe en `X-WEBAUTH-USER` cuando ese secreto esté presente y sea correcto. Ejemplo para **nginx**:

   ```nginx
   # En el servidor que sirve directamente tu URL de Grafana — no el
   # vhost de GLPI del paso 2, el otro lado.
   map $http_x_glpi_grafana_secret $trusted_webauth_user {
       default                            "";
       "tu-proxy-secret-de-la-config-del-plugin"  $http_x_webauth_user;
   }

   server {
       # ... tu bloque server existente de Grafana ...

       location / {
           # Solo reenvía X-WEBAUTH-USER cuando el secreto de arriba
           # coincidió — un request directo a esta URL, sin el secreto,
           # siempre obtiene "" acá sin importar qué valor de
           # X-WEBAUTH-USER haya intentado mandar el cliente, y cae al
           # login nativo de Grafana.
           proxy_set_header X-WEBAUTH-USER $trusted_webauth_user;
           proxy_pass http://localhost:3000; # Grafana mismo
       }
   }
   ```

   Limpiar `X-WEBAUTH-USER` incondicionalmente acá (`proxy_set_header X-WEBAUTH-USER "";` y nada más) **no** es una alternativa segura — también bloquearía el header legítimo que viene del embed de GLPI, porque ambos llegan a este punto de forma indistinguible. El `map` de arriba es lo que deja pasar el legítimo sin dejar de rechazar uno falsificado. Si en algún momento se regenera el secreto desde la página de config del plugin, hay que actualizar este valor para que coincida — hasta que se haga, el proxy deja de autenticar a cualquiera (regenerarlo no afecta los logins nativos de Grafana, solo el camino del proxy).

   Ejemplo para **Apache** (requiere `mod_setenvif` y `mod_headers`). Usa solo directivas estándar de Apache, pero a diferencia del de nginx **no** se probó contra una instalación real — verificarlo antes de confiar en él:

   ```apache
   # En el servidor que sirve directamente tu URL de Grafana — no el de GLPI.
   <VirtualHost *:443>
       # ... tu virtual host existente de Grafana ...

       # Conserva X-WEBAUTH-USER solo si el secreto compartido coincide; a un
       # request directo sin el secreto se le saca el header (login nativo).
       SetEnvIf X-Glpi-Grafana-Secret "^tu-proxy-secret-de-la-config-del-plugin$" GLPI_GRAFANA_TRUSTED
       RequestHeader unset X-WEBAUTH-USER env=!GLPI_GRAFANA_TRUSTED

       # ... tu ProxyPass / ProxyPassReverse existente hacia Grafana ...
   </VirtualHost>
   ```

5. Activar el checkbox **Cargar los tableros a través de un proxy inverso** en la pestaña **Proxy inverso** y guardar.
6. Abrir la pestaña **Diagnóstico y acciones** y verificar que no informe errores (ver [Diagnóstico](#diagnóstico) más abajo).

### Varios GLPI con el mismo Grafana

Un mismo Grafana puede atender a más de un GLPI (por ejemplo, producción y una instancia de pruebas), con estos límites:

- **Modo reverse proxy:** cada GLPI genera su propio secreto compartido del proxy. Agregar una línea por GLPI en el `map` del servidor web delante de Grafana, en vez de reemplazar la que ya está, y poner el origen de cada GLPI en `[live] allowed_origins` (separados por comas).
- **Modo token (JWT):** `[auth.jwt]` acepta un solo `jwk_set_url`, así que solo un GLPI puede firmar los tokens que acepta Grafana.
- **Modo por usuario:** cada GLPI sincroniza los permisos de los tableros como si fuera el único; sobre los mismos tableros, el último sync pisa al del otro. Darle a cada GLPI sus propios tableros.

### Diagnóstico

La pestaña **Diagnóstico y acciones** de la página de configuración revisa la configuración **guardada** — del lado de GLPI, a través de la API de Grafana y desde tu propio navegador — y no modifica nada. Los checks corren al abrir la pestaña (y con su botón **Ejecutar los checks**), no en cada carga de la página de configuración, porque le pegan a Grafana.

Cada fila queda en verde (OK), amarillo (Advertencia) o rojo (Error), con lo que se encontró y, cuando sirve, una pista 💡 de qué revisar. Un check que el modo configurado no usa queda como *No aplica*, y uno que no pudo correr porque falló otro anterior queda como *Omitido* — los dos dicen por qué. Con el reverse proxy desactivado, sus checks se ocultan, salvo que encuentren un problema.

![Pestaña Diagnóstico](./docs/screenshots/checksTabEs.png "Pestaña Diagnóstico y acciones")

| Grupo | Qué revisa |
|---|---|
| Lado de GLPI | URL, usuario y contraseña de Grafana guardados; si GLPI usa su proxy de salida para Grafana, y si la dirección de Grafana necesita la excepción de redes privadas (ver [Permitir que GLPI llegue a Grafana](#permitir-que-glpi-llegue-a-grafana)); en modo proxy, el secreto compartido, la URL base del proxy (que sea la URL del propio GLPI) y la ruta de embebido; en modo `per_user`, que la acción automática de sincronización de permisos esté registrada, activa y haya corrido. |
| Cuenta de Grafana | Que el usuario dedicado pueda loguearse en la API de Grafana; en modo `per_user`, que sea Grafana Admin. Los errores de API vienen con una pista según la causa (DNS, conexión rechazada, timeout, certificado no confiable, contraseña incorrecta, URL incorrecta, redirect, dirección rechazada por GLPI por estar en una red privada). |
| Configuración de Grafana (grafana.ini) | La configuración con la que Grafana está corriendo realmente, comparada con lo que pide la guía: `allow_embedding`, y después `[auth.proxy]` y `[live] allowed_origins` en modo proxy, o `[auth.jwt]` (`jwk_set_url` apuntando a este GLPI, `url_login`, `enable_login_token`, `username_claim`, `expect_claims`) si no. Requiere que el usuario dedicado sea Grafana Admin; sin eso el grupo queda como *Omitido* y hay que comparar el `grafana.ini` a mano. |
| Seguridad | Le manda a la URL de Grafana un request con solo el header `X-WEBAUTH-USER` (el login del propio usuario dedicado — sin contraseña ni secreto compartido): Grafana **no** tiene que loguearlo. Corre también con el proxy desactivado, por si `[auth.proxy]` quedó activo en Grafana. Solo se prueba la URL de Grafana configurada; otras direcciones por las que se pueda llegar a Grafana no. |
| Desde este navegador (modo proxy) | Un request a `<proxy base URL><embed path>/api/user` y un websocket de Grafana Live a `<embed path>/api/live/ws`, con tu sesión de GLPI — el mismo camino que recorre el iframe de un tablero. Distingue un rechazo del servidor web de GLPI (`auth_check.php`), uno de Grafana (normalmente el secreto compartido no coincide), un location de nginx faltante y un upstream inalcanzable. Los navegadores no exponen por qué falló un websocket, así que esa fila lista las causas habituales en orden. En modo `per_user`, correrlo con un usuario que tenga al menos un permiso sobre un tablero: GLPI rechaza a cualquier otro a propósito. |

No cubre: si **el servidor de Grafana** llega a la URL del JWKS (ver *Troubleshooting de JWKS* más arriba), ni lo que solo se ve en los logs de Grafana o del servidor web — los requests rechazados por `auth_check.php` quedan registrados en el `grafana-errors.log` del plugin, en el directorio de logs de GLPI.
