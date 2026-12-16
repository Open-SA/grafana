# Latest releases

| ------        | GLPI 11 | GLPI 10 |
|-------------|----------|----------|
| **Download**| [1.1.3](https://github.com/Open-SA/grafana/releases/tag/1.1.3)   | [1.0.3](https://github.com/Open-SA/grafana/releases/tag/1.0.3)   |
| **Branch** | main    | support/glpi10  |
| **Status** | Latest  | Supported |

## English version

# Grafana integration with GLPI

This plugin is a modified version of the [GLPI metabase plugin](https://github.com/pluginsGLPI/metabase) that allows you to embed Grafana dashboards directly into GLPI.

## Requirements

- GLPI 11.x (for GLPI 10.x support, see the `support/glpi10` branch)
- PHP 8.2+
- A Grafana instance accessible from the GLPI server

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

On the plugin's configuration page, you will need to provide the following information:

![Plugin config page](./docs/screenshots/configPageEn.png "Plugin config page")

<ol>
  <li><b>Grafana URL:</b> The URL of the Grafana server you want to connect to.</li>
  <li>& 3. <b>Grafana Credentials:</b> The <b>username</b> and <b>password</b> of a Grafana user. The plugin will use this account to connect to the API, retrieve the list of dashboards, and authenticate users to view them inside GLPI. You can control which dashboards are available by limiting this user's access within Grafana.</li>
  <li value="4"><b>JWKS URL:</b> This URL is required later when you configure authentication in Grafana.</li>
  <li><b>Use Light Theme:</b> Check this box to make the plugin use Grafana's light theme instead of the default dark theme.</li>
  <li><b>Token lifetime:</b> Duration in minutes of the JWT token used to authenticate with Grafana. Default and minimum are both 3 minutes — raise it if the resulting iframe refresh (see below) becomes noticeable; the plugin refreshes the token automatically 2 minutes before it expires. Shorter lifetimes reduce the exposure window if a token is intercepted from a URL or log. Only applies without the reverse proxy (see below); proxy mode authenticates per request instead and ignores this setting.</li>
</ol>

### Grafana server configuration

You'll need to modify the following parameters in your grafana.ini file.

![allowEmbedding](./docs/screenshots/allowEmbedding.png "Allow embedding")
![grafana.ini](./docs/screenshots/grafanaConfig.png "grafana.ini")

Most parameters are self-explanatory, but here are a few key points:
- Note that the **allow_embedding** option is not in the same configuration block as the other options.
5. **Login URL:** Use the **JWKS URL** provided by the Grafana plugin in the previous section (point 4).
6. **expect_claims:** Do **not** pin `"sub"` to the plugin's username as the screenshot above shows — that only works in `legacy` auth mode. In `per_user` mode (see [Auth mode](#auth-mode-legacy-vs-per-user)) every GLPI user gets its own `sub`, so a fixed one rejects everyone except the shared account. Use the issuer and audience instead (see below).

**JWT claims:** The plugin issues tokens with `iss` = `glpi_plugin`, an `aud` (audience) claim set to your Grafana URL, a `sub` with the Grafana username, and a `jti` (JWT ID) claim with a unique random value per token. Grafana ignores `iss`/`aud` unless you explicitly enforce them; to do so, set this in your `[auth.jwt]` section in `grafana.ini`:

```ini
expect_claims = {"iss": "glpi_plugin", "aud": "https://your-grafana-url"}
```

The `jti` claim is currently unused by Grafana and is included for forward compatibility.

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

On the configuration page, enable the variables you want to forward:

![Session variables config](./docs/screenshots/sessionVarsEn.png "Session variables configuration")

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

Once everything is configured, click the **Permissions** button on the plugin configuration page to open the permissions management page.

From there you can assign dashboard access individually to users, groups, profiles, or entities. Each entry lets you select which specific dashboards are visible.

![Permissions page](./docs/screenshots/permissionsPageEn.png "Permissions management page")
![Permissions entry](./docs/screenshots/permissionsEntryEn.png "Adding a permissions entry")

### Key rotation

The **Diagnostics and actions** tab of the config page includes a **Rotate signing keys now** button. Clicking it generates a fresh RSA key pair and immediately invalidates every unused token — the `kid` served by the JWKS endpoint changes automatically along with it, so there's nothing else to configure on the Grafana side.

Rotation does **not** necessarily end sessions already established in Grafana: if `enable_login_token` is enabled in your `grafana.ini`, users who already exchanged their JWT for a Grafana session cookie keep working normally until that session expires on its own — rotation only affects tokens that haven't been used yet.

### Security model

> **Important:** The per-dashboard grants described above are a **display filter inside GLPI only**. The real security boundary in Grafana is the permission set of the dedicated Grafana user configured in the plugin. See [Auth mode](#auth-mode-legacy-vs-per-user) below for an alternative where Grafana itself enforces per-user permissions.
>
> Any GLPI user who holds at least one dashboard grant will authenticate to Grafana as that shared dedicated user. From Grafana's perspective, all of them are the same user, and they can potentially access any dashboard, folder, or data source that dedicated user can reach — not just the ones granted in GLPI.
>
> To reduce the exposure surface, configure the dedicated Grafana user with the minimum permissions it needs: grant it access only to the folders and dashboards you intend to show inside GLPI, and nothing else.

### Auth mode: legacy vs. per-user

On the config page, **Auth mode** controls how GLPI users authenticate to Grafana:

| Mode | Behaviour |
|---|---|
| **Legacy (single shared Grafana account)** | The original behaviour described above: every GLPI user with at least one dashboard grant authenticates as the same shared Grafana account. Simple to set up, but that account's own Grafana permissions are the real security boundary, not GLPI's grants. |
| **One Grafana account per GLPI user** | The plugin provisions a dedicated Grafana account for each GLPI user the first time they become covered by a dashboard grant (lazy — most instances will never have one account per GLPI user, only per user who actually sees something), and mirrors this plugin's Group/Profile/Entity/User grants onto that account's own Grafana dashboard permissions. Each GLPI user is then a distinct Grafana user, so Grafana itself enforces exactly what GLPI granted — no shared-account blast radius. |

**Defaults:** a brand new install (no prior configuration of this plugin at all) starts with `per_user` + the reverse proxy enabled already turned on. An existing install being upgraded to a version that includes this feature keeps behaving exactly as it did before (`legacy`, proxy off) — nothing changes automatically, since the proxy needs infrastructure configured first (below), and this distinction is made once, at install/upgrade time, not re-evaluated later.

**Requirements for `per_user` mode:**
- The Grafana credential configured in the plugin (point 2 above) must have **Grafana Server Admin** rights (not just an org Admin role) — the plugin uses the `admin/users` API to create accounts on demand, which only a Server Admin can call.
- A GLPI cron task, **Sync Grafana dashboard permissions**, runs periodically (Setup > Automatic actions) to pick up Group/Profile/Entity membership changes (a user added to a group, a profile granted in a new entity, etc.) and push the resulting permission changes to Grafana. This is asynchronous — a membership change in GLPI can take up to one cron cycle to be reflected in Grafana's own permissions.
- Switching the toggle from `legacy` to `per_user` and saving triggers an immediate one-time migration: every dashboard with at least one grant gets its permissions resynced on the spot (no need to wait for the cron), based on GLPI's grants at that moment.

Switching `per_user` to `legacy` does **not** delete the per-user Grafana accounts the plugin created — it simply stops using them; the shared account (legacy mode) takes over authentication again.

### Reverse proxy mode (removing the token from the URL)

By default — in both `legacy` and `per_user` modes — the dashboard iframe's `src` includes the JWT as a URL query parameter (`?auth_token=…`). This is necessary for Grafana's `auth.jwt` method, but it means the token can end up in browser history, referrer headers, or (if you didn't follow the log-redaction recommendation above) access logs.

The **Route dashboards through a reverse proxy** checkbox removes the token from the URL entirely, by having your own nginx/Apache in front of Grafana assert the user's identity directly from the GLPI session cookie, instead of from a token in the URL. This requires extra infrastructure configuration (below) and is opt-in — existing installs keep working exactly as before until you enable it.

> **Note:** The proxy only changes how identity reaches Grafana (via a trusted header instead of a token in the URL) — it works independently of the auth mode. In `legacy` mode, every user is still the same shared Grafana account underneath; in `per_user` mode, each GLPI user is its own Grafana account. You can combine the proxy with either auth mode.

> **Tip:** the **Setup guide** tab of the plugin's config page (`https://your-glpi-url/plugins/grafana/front/config.php#setup`) generates every block below with your own values (proxy secret, embed path, GLPI origin…) — prefer it over adapting these examples by hand.

**How it works:** nginx uses a subrequest (`auth_request`) to GLPI's `front/auth_check.php` on every dashboard request. That endpoint reads the GLPI session cookie and returns `200` with an `X-Grafana-User` header (the Grafana username to authenticate as) if the GLPI user is logged in and covered by at least one dashboard grant, or `401`/`403` otherwise. Your proxy then forwards that header to Grafana, which is configured to trust it (`auth.proxy`) instead of expecting a JWT.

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
   ```

   ```nginx
   server {
       # ... your existing GLPI server block (the one serving your GLPI URL) ...

       # Internal-only: the auth_request subrequest target. Never exposed
       # directly — nginx calls this internally, the browser never does.
       location = /plugins/grafana/front/auth_check.php {
           internal;
           fastcgi_pass unix:/run/php/php8.2-fpm.sock; # same pool as the rest of GLPI
           include fastcgi_params;
           fastcgi_param SCRIPT_FILENAME $document_root/index.php;
           fastcgi_param SCRIPT_NAME /index.php;
           # Required: auth_request otherwise forwards the ORIGINAL
           # request's HTTP method into this subrequest. Any POST through
           # /api/ (every panel's actual data query, e.g. /api/ds/query)
           # would then reach this endpoint as a POST too, which GLPI's
           # own CSRF checks reject with a 403 — breaking every panel's
           # data load. This is a plain nginx auth_request + GLPI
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

5. Enable the **Route dashboards through a reverse proxy** checkbox on the config page and save.
6. Open the **Diagnostics and actions** tab and check that it reports no errors (see [Diagnostics](#diagnostics) below).

### Diagnostics

The **Diagnostics and actions** tab of the config page checks the **saved** configuration — on the GLPI side, through Grafana's API, and from your own browser — and changes nothing. The checks run when the tab is opened (and with its **Run the checks** button), not on every load of the config page, since they call Grafana.

Every row is green (OK), yellow (warning) or red (error), with what was found and, where useful, a 💡 hint on what to check. A check the configured mode doesn't use is marked *Not applicable*, and one that couldn't run because an earlier one failed is marked *Skipped* — both say why. With the reverse proxy disabled, its checks are hidden, unless they find a problem.

| Group | What it checks |
|---|---|
| GLPI side | Grafana URL, user and password are saved; in proxy mode, the shared secret, the proxy base URL and the embed path; in `per_user` mode, that the permission sync automatic action is registered, enabled and has run. |
| Grafana account | The dedicated user can log in to Grafana's API; in `per_user` mode, that it is a Grafana Admin. API errors come with a hint by cause (DNS, connection refused, timeout, untrusted certificate, wrong password, wrong URL, redirect, URL rejected by GLPI's `GLPI_SERVERSIDE_URL_ALLOWLIST` — whose default rejects URLs with an explicit port such as `:3000`). |
| Grafana settings (grafana.ini) | The settings Grafana is actually running with, compared with what the Setup guide asks for: `allow_embedding`, then `[auth.proxy]` and `[live] allowed_origins` in proxy mode, or `[auth.jwt]` (`jwk_set_url` pointing to this GLPI, `url_login`, `enable_login_token`, `username_claim`, `expect_claims`) otherwise. Requires the dedicated user to be a Grafana Admin; without it this group is skipped and `grafana.ini` has to be compared by hand. |
| Security | Sends Grafana's URL a request with only the `X-WEBAUTH-USER` header (the dedicated user's own login — no password, no shared secret): Grafana must **not** log it in. Also runs with the proxy disabled, in case `[auth.proxy]` was left enabled in Grafana. Only the configured Grafana URL is tested; other addresses Grafana may be reachable at are not. |
| From this browser (proxy mode) | A request to `<proxy base URL><embed path>/api/user` and a Grafana Live websocket to `<embed path>/api/live/ws`, with your GLPI session — the same path a dashboard's iframe takes. Tells apart a rejection by GLPI's web server (`auth_check.php`), by Grafana (usually a shared secret mismatch), a missing nginx location, and an unreachable upstream. Browsers don't expose why a websocket failed, so that row lists the usual causes in order. In `per_user` mode, run it as a user with at least one dashboard grant: GLPI rejects everyone else by design. |

Not covered: whether **Grafana's server** can reach the JWKS URL (see *JWKS troubleshooting* above), and anything only visible in Grafana's or the web server's own logs — rejected `auth_check.php` requests are logged in the plugin's `grafana-errors.log`, in GLPI's log directory.

---

## Español

Este plugin es una versión modificada del [plugin de Metabase para GLPI](https://github.com/pluginsGLPI/metabase) que permite incrustar paneles de Grafana directamente en GLPI.

## Requisitos

- GLPI 11.x (para soporte de GLPI 10.x, ver la rama `support/glpi10`)
- PHP 8.2+
- Una instancia de Grafana accesible desde el servidor de GLPI

## Instalación

1. Descargar el zip de la última versión desde la [página de Releases](../../releases).
2. Extraer la carpeta `grafana` dentro de `<raiz_glpi>/plugins/`.
3. En GLPI: **Configuración > Complementos**, buscar Grafana y hacer clic en **Instalar**, luego en **Activar**.

## Funcionalidades

- Incrustar paneles de Grafana directamente dentro de GLPI
- Permisos granulares: asignar acceso a paneles por usuario, grupo, perfil o entidad
- Enviar datos de sesión de GLPI a Grafana como variables de URL (usuario, entidad, perfil, grupos, idioma)
- Establecer un panel por defecto por perfil o usuario
- Vista de árbol de paneles con soporte de carpetas
- Guía de configuración que genera los bloques de `grafana.ini` y del servidor web con los valores de tu instancia
- Pestaña de diagnóstico que chequea el lado de GLPI, la configuración de Grafana y la cadena del reverse proxy, con pistas de qué corregir

## Configuración del plugin

### Configuración en GLPI

El plugin tiene su propia página de configuración (**Configuración > Grafana**, o el ícono de engranaje en Configuración > Plugins), organizada en pestañas. Su pestaña **Guía de configuración** recorre toda la puesta en marcha y genera cada bloque de configuración descrito en este README (`grafana.ini`, nginx, el servidor web del lado de Grafana) ya completado con los valores de tu instancia — los ejemplos de abajo son la referencia detrás de esa guía.

En la página de configuración del plugin dentro de GLPI, necesitarás proporcionar la siguiente información:

![Plugin config page](./docs/screenshots/configPage.png "Plugin config page")

<ol>
  <li><b>URL de Grafana:</b> La URL del servidor de Grafana al que deseas conectarte.</li>
  <li>& 3. <b>Credenciales de Grafana:</b> El <b>nombre de usuario</b> y la <b>contraseña</b> de un usuario de Grafana. El plugin utilizará esta cuenta para conectarse a la API, obtener la lista de paneles y autenticar a los usuarios para que puedan verlos dentro de GLPI. Se puede controlar qué paneles aparecen limitando los permisos de este usuario directamente en Grafana.</li>
  <li value="4"><b>URL del JWKS:</b> Esta URL será necesaria más adelante cuando configures la autenticación en Grafana.</li>
  <li><b>Usar Tema Claro:</b> Marcar esta casilla para que el plugin utilice el tema claro de Grafana en lugar del tema oscuro por defecto.</li>
  <li><b>Duración del token:</b> Duración en minutos del token JWT utilizado para autenticarse con Grafana. El valor por defecto y el mínimo son ambos 3 minutos — aumentalo si el refresh del iframe que esto provoca (ver más abajo) se vuelve molesto; el plugin renueva el token automáticamente 2 minutos antes de que expire. Tiempos más cortos reducen la ventana de exposición si un token es interceptado desde una URL o un log. Solo aplica sin el reverse proxy (ver más abajo); el modo proxy autentica por request y ignora esta config.</li>
</ol>

### Configuración del servidor Grafana

A continuación, se deben modificar los siguientes parámetros en tu archivo grafana.ini.

![allowEmbedding](./docs/screenshots/allowEmbedding.png "Permitir incrustación")
![grafana.ini](./docs/screenshots/grafanaConfig.png "grafana.ini")

La mayoría de los parámetros son autoexplicativos, algunas notas:
- Tener en cuenta que la opción **allow_embedding** no se encuentra en el mismo bloque de configuración que las demás.
5. **url_login:** Utiliza la URL proporcionada por el plugin en la sección anterior (punto 4).
6. **expect_claims:** **No** fijar `"sub"` al usuario del plugin como muestra la captura de arriba — eso solo funciona en modo `legacy`. En modo `per_user` (ver [Modo de autenticación](#modo-de-autenticación-legacy-vs-por-usuario)) cada usuario de GLPI tiene su propio `sub`, así que uno fijo rechaza a todos menos a la cuenta compartida. Usar el emisor y la audiencia en su lugar (ver abajo).

**Claims JWT:** El plugin emite los tokens con `iss` = `glpi_plugin`, un claim `aud` (audience) con la URL de Grafana, un `sub` con el usuario de Grafana, y un claim `jti` (JWT ID) con un valor aleatorio único por token. Grafana ignora `iss`/`aud` a menos que se configuren explícitamente; para forzarlos, poner esto en la sección `[auth.jwt]` del `grafana.ini`:

```ini
expect_claims = {"iss": "glpi_plugin", "aud": "https://tu-url-de-grafana"}
```

El claim `jti` no es utilizado actualmente por Grafana y se incluye por compatibilidad futura.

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

El plugin puede enviar datos de la sesión de GLPI a los paneles de Grafana como variables de URL (`var-*`). Esto permite que Grafana filtre o personalice los paneles según el contexto del usuario conectado.

En la página de configuración, activar las variables que se quieran enviar:

![Configuración de variables de sesión](./docs/screenshots/sessionVars.png "Configuración de variables de sesión")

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

Para usarlas en Grafana, crear variables de dashboard con los mismos nombres (sin el prefijo `var-`).

> **Nota:** Estas variables son simples parámetros de templating de Grafana, enviados como query params en la URL — no son un mecanismo de control de acceso. Grafana no verifica que el valor de la URL corresponda al usuario que realmente está viendo el panel; simplemente lo usa para filtrar o personalizar los paneles del dashboard, igual que cualquier otra variable de dashboard. Si un panel usa alguna de estas variables para restringir qué datos muestra (por ejemplo, filtrando por entidad), esa restricción tiene que estar garantizada del lado de Grafana/el data source (por ejemplo, con los permisos de datos propios de la cuenta), y no asumirse a partir del valor que GLPI haya enviado.

### Configuración de permisos

Una vez configurado todo, hacer clic en el botón **Permisos** de la página de configuración del plugin para abrir la página de gestión de permisos.

Desde ahí se puede asignar acceso a paneles individualmente a usuarios, grupos, perfiles o entidades. Cada entrada permite seleccionar qué paneles específicos son visibles.

![Página de permisos](./docs/screenshots/permissionsPage.png "Página de gestión de permisos")
![Entrada de permisos](./docs/screenshots/permissionsEntry.png "Agregar una entrada de permisos")

### Rotación de claves

La pestaña **Diagnóstico y acciones** de la página de configuración incluye un botón **Rotar las claves de firma ahora**. Al hacer clic se genera un nuevo par de claves RSA y se invalida inmediatamente todo token no utilizado — el `kid` que sirve el endpoint JWKS cambia automáticamente junto con él, así que no hay nada más que configurar del lado de Grafana.

La rotación **no** necesariamente termina las sesiones ya establecidas en Grafana: si `enable_login_token` está activo en tu `grafana.ini`, los usuarios que ya intercambiaron su JWT por una cookie de sesión de Grafana siguen funcionando normalmente hasta que esa sesión expire por su cuenta — la rotación solo afecta a los tokens que todavía no se usaron.

### Modelo de seguridad

> **Importante:** Los permisos por panel descritos arriba son únicamente un **filtro de visualización dentro de GLPI**. El límite de seguridad real en Grafana es el conjunto de permisos del usuario dedicado de Grafana configurado en el plugin. Ver [Modo de autenticación](#modo-de-autenticación-legacy-vs-por-usuario) más abajo para una alternativa donde es Grafana mismo el que hace cumplir los permisos por usuario.
>
> Cualquier usuario de GLPI que tenga al menos un permiso de panel se autenticará en Grafana como ese usuario dedicado compartido. Desde el punto de vista de Grafana, todos son el mismo usuario, y potencialmente pueden acceder a cualquier panel, carpeta o fuente de datos a los que ese usuario tenga acceso — no solo los habilitados en GLPI.
>
> Para reducir la exposición, configurar el usuario dedicado de Grafana con los permisos mínimos necesarios: otorgarle acceso solo a las carpetas y paneles que se quieran mostrar dentro de GLPI, y nada más.

### Modo de autenticación: legacy vs. por usuario

En la página de configuración, **Auth mode** controla cómo se autentican los usuarios de GLPI contra Grafana:

| Modo | Comportamiento |
|---|---|
| **Legacy (cuenta de Grafana compartida)** | El comportamiento original descrito arriba: todo usuario de GLPI con al menos un permiso de panel se autentica con la misma cuenta compartida de Grafana. Simple de configurar, pero el límite de seguridad real son los permisos propios de esa cuenta en Grafana, no los permisos de GLPI. |
| **Una cuenta de Grafana por usuario de GLPI** | El plugin provisiona una cuenta dedicada de Grafana para cada usuario de GLPI la primera vez que queda cubierto por un permiso de panel (de forma perezosa — la mayoría de las instancias nunca van a tener una cuenta por cada usuario de GLPI, solo por los que realmente ven algo), y refleja los permisos de Grupo/Perfil/Entidad/Usuario de este plugin en los permisos propios de esa cuenta dentro de Grafana. Cada usuario de GLPI pasa a ser un usuario distinto en Grafana, así que es Grafana mismo el que hace cumplir exactamente lo que GLPI otorgó — sin el riesgo de una cuenta compartida. |

**Valores por defecto:** una instalación nueva (sin ninguna configuración previa de este plugin) arranca directamente con `per_user` y el reverse proxy ya activado. Una instalación existente que se actualiza a una versión que incluye esta feature sigue comportándose exactamente igual que antes (`legacy`, proxy apagado) — no cambia nada solo, ya que el proxy necesita la infraestructura configurada primero (abajo), y esta distinción se hace una sola vez, al instalar/actualizar, no se vuelve a evaluar después.

**Requisitos del modo `per_user`:**
- La credencial de Grafana configurada en el plugin (punto 2 arriba) debe tener permisos de **Grafana Server Admin** (no alcanza con un rol Admin de organización) — el plugin usa la API `admin/users` para crear cuentas bajo demanda, y solo un Server Admin puede llamarla.
- Una tarea cron de GLPI, **Sync Grafana dashboard permissions**, corre periódicamente (Configuración > Acciones automáticas) para detectar cambios de membresía en Grupos/Perfiles/Entidades (un usuario agregado a un grupo, un perfil otorgado en una nueva entidad, etc.) y empujar los cambios de permisos resultantes a Grafana. Esto es asíncrono — un cambio de membresía en GLPI puede tardar hasta un ciclo de cron en reflejarse en los permisos propios de Grafana.
- Cambiar el toggle de `legacy` a `per_user` y guardar dispara una migración inmediata de una sola vez: todo panel con al menos un permiso se resincroniza en el momento (sin esperar al cron), en base a los permisos de GLPI en ese instante.

Cambiar de `per_user` a `legacy` **no** borra las cuentas de Grafana por usuario que el plugin creó — simplemente deja de usarlas; la cuenta compartida (modo legacy) vuelve a encargarse de la autenticación.

### Modo reverse proxy (sacar el token de la URL)

Por defecto — tanto en modo `legacy` como `per_user` — la URL del iframe del panel incluye el JWT como parámetro de query (`?auth_token=…`). Esto es necesario para el método `auth.jwt` de Grafana, pero significa que el token puede terminar en el historial del navegador, en headers de referrer, o (si no se siguió la recomendación de limpieza de logs de arriba) en logs de acceso.

El checkbox **Route dashboards through a reverse proxy** saca el token de la URL por completo, haciendo que el propio nginx/Apache delante de Grafana afirme la identidad del usuario directamente desde la cookie de sesión de GLPI, en vez de desde un token en la URL. Esto requiere configuración adicional de infraestructura (abajo) y es opt-in — las instalaciones existentes siguen funcionando exactamente igual que antes hasta que se active.

> **Nota:** El proxy solo cambia cómo llega la identidad a Grafana (vía un header de confianza en vez de un token en la URL) — funciona de forma independiente del modo de autenticación. En modo `legacy`, todos los usuarios siguen siendo la misma cuenta compartida de Grafana por debajo; en modo `per_user`, cada usuario de GLPI es su propia cuenta de Grafana. El proxy se puede combinar con cualquiera de los dos modos.

> **Consejo:** la pestaña **Guía de configuración** de la página de config del plugin (`https://tu-url-de-glpi/plugins/grafana/front/config.php#setup`) genera cada bloque de abajo con tus propios valores (secreto del proxy, embed path, origen de GLPI…) — conviene usarla en vez de adaptar estos ejemplos a mano.

**Cómo funciona:** nginx usa una subrequest (`auth_request`) contra `front/auth_check.php` de GLPI en cada request al panel. Ese endpoint lee la cookie de sesión de GLPI y devuelve `200` con un header `X-Grafana-User` (el nombre de usuario de Grafana con el que autenticar) si el usuario de GLPI tiene sesión iniciada y está cubierto por al menos un permiso de panel, o `401`/`403` en caso contrario. El proxy reenvía ese header a Grafana, que está configurado para confiar en él (`auth.proxy`) en vez de esperar un JWT.

**Pasos de configuración:**

1. **Proxy base URL y proxy embed path.** El iframe del panel tiene que cargarse desde el mismo origen que ya tiene la cookie de sesión de GLPI — en casi cualquier instalación real, eso es la **URL de GLPI**, no la URL de Grafana de arriba (ese campo sigue apuntando a la dirección real de Grafana, usada para las llamadas de API servidor-a-servidor del plugin). Configurar:
   - **Proxy base URL**: la URL de GLPI (por ejemplo `https://tu-url-de-glpi`). Dejar vacío solo si nginx/Apache reversea Grafana genuinamente bajo el mismo dominio que el campo URL de Grafana — que ambas URLs sean iguales es la excepción, no la regla.
   - **Proxy embed path**: la ruta de location que usa la configuración del servidor web de abajo para la ruta de embed autenticada (por ejemplo `/embed`). Ninguno de los dos campos es algo que el plugin calcule o valide más allá de su forma básica — son un simple reflejo de lo que se configure en el paso 2.
2. **Configurar el servidor web — en lo que sea que sirva la URL de GLPI**, no la de Grafana. La subrequest de `auth_check.php` necesita leer la cookie de sesión de GLPI, que el navegador solo manda al origen propio de GLPI; desde ahí, nginx/Apache puede igual reenviar el contenido real del panel a Grafana cruzando la red — Grafana no necesita estar en el mismo host. Ejemplo para **nginx**:

   Este ejemplo es más extenso que un solo bloque `location` — pasó por una sesión real de debugging en producción (dashboards con datos reales, no solo la carga inicial del iframe), y cada pieza de abajo existe porque sacarla rompió algo concreto. Agregar esto una sola vez, en el bloque `http {}` de `nginx.conf` (omitir si algún otro sitio ya lo define):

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
   # plugin ("Proxy shared secret") — nunca tipearlo a mano en ninguno de
   # los dos lados.
   proxy_set_header X-Glpi-Grafana-Secret "tu-proxy-secret-de-la-config-del-plugin";
   ```

   ```nginx
   # /etc/nginx/snippets/grafana-upstream.conf
   proxy_pass http://tu-host-de-grafana:3000; # dirección real de Grafana, cruzando la red
   ```

   ```nginx
   server {
       # ... tu bloque server existente de GLPI (el que sirve tu URL de GLPI) ...

       # Solo interno: destino de la subrequest de auth_request. Nunca
       # expuesto directamente — nginx lo llama internamente, el navegador
       # nunca lo hace.
       location = /plugins/grafana/front/auth_check.php {
           internal;
           fastcgi_pass unix:/run/php/php8.2-fpm.sock; # mismo pool que el resto de GLPI
           include fastcgi_params;
           fastcgi_param SCRIPT_FILENAME $document_root/index.php;
           fastcgi_param SCRIPT_NAME /index.php;
           # Obligatorio: auth_request, por defecto, reenvía el método
           # HTTP del request ORIGINAL a esta subrequest. Cualquier POST
           # que pase por /api/ (la consulta real de datos de cualquier
           # panel, ej. /api/ds/query) llegaría entonces como POST acá
           # también, y el chequeo CSRF propio de GLPI lo rechaza con un
           # 403 — rompiendo la carga de datos de todos los paneles. Esto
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

       # Ruta de embed autenticada — debe coincidir con "Proxy embed path"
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
           # esto, el HTML del dashboard carga pero la página muestra de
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
       # rota — los dashboards igual renderizan, solo fallan los feature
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
   - **`[live] allowed_origins` es obligatorio, no opcional, cada vez que "Proxy base URL" es distinto de "URL de Grafana"** (el caso normal — ver paso 1): la página del dashboard corre en el origen de GLPI, así que el header `Origin` del upgrade de websocket de Grafana Live es la URL de GLPI, no la propia de Grafana. Grafana Live por defecto solo valida el `Origin` contra su propio `root_url`; sin esto, cada conexión de websocket falla con un `400 Bad Request` genérico que no da ninguna pista de que esta sea la causa. Este ajuste no tiene relación con `auth.proxy`/la config de nginx de arriba — es un chequeo aparte del lado de Grafana, así que ningún cambio de nginx lo arregla.
   - Reiniciar Grafana después de cambiar `grafana.ini`.

4. **Proteger el acceso directo a Grafana contra suplantación de identidad — obligatorio, no opcional.** El `whitelist` de `auth.proxy` de arriba solo restringe por IP de origen, y en la mayoría de las instalaciones todo lo que llega a Grafana —el tráfico legítimo embebido que viene del servidor web de GLPI, **y** cualquiera que le pegue directo a la URL de Grafana— llega desde el mismo lugar (típicamente `localhost`, porque lo que sea que esté delante de Grafana suele reenviarle por loopback). El whitelist no puede distinguir entre ambos casos. Sin este paso, **cualquiera que pueda llegar directo a la URL de Grafana puede setear `X-WEBAUTH-USER` él mismo y autenticarse como cualquier usuario de Grafana —incluido un admin— sin ninguna sesión de GLPI.**

   Esto se cierra con el **Proxy shared secret** que se muestra (con botón de copiar) en la página de config del plugin — un valor aleatorio que el plugin genera solo, que ya se manda como header `X-Glpi-Grafana-Secret` desde el snippet `grafana-auth.conf` del paso 2. Configurar lo que sea que sirva directamente la URL de Grafana (su propio servidor web, probablemente en otro host que el de GLPI) para que solo confíe en `X-WEBAUTH-USER` cuando ese secreto esté presente y sea correcto. Ejemplo para **nginx**:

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

5. Activar el checkbox **Route dashboards through a reverse proxy** en la página de configuración y guardar.
6. Abrir la pestaña **Diagnóstico y acciones** y verificar que no informe errores (ver [Diagnóstico](#diagnóstico) más abajo).

### Diagnóstico

La pestaña **Diagnóstico y acciones** de la página de configuración chequea la configuración **guardada** — del lado de GLPI, a través de la API de Grafana y desde tu propio navegador — y no modifica nada. Los chequeos corren al abrir la pestaña (y con su botón **Run the checks**), no en cada carga de la página de configuración, porque le pegan a Grafana.

Cada fila queda en verde (OK), amarillo (warning) o rojo (error), con lo que se encontró y, cuando sirve, una pista 💡 de qué revisar. Un chequeo que el modo configurado no usa queda como *Not applicable*, y uno que no pudo correr porque falló otro anterior queda como *Skipped* — los dos dicen por qué. Con el reverse proxy desactivado, sus chequeos se ocultan, salvo que encuentren un problema.

| Grupo | Qué chequea |
|---|---|
| Lado GLPI | URL, usuario y contraseña de Grafana guardados; en modo proxy, el secreto compartido, la proxy base URL y el embed path; en modo `per_user`, que la acción automática de sincronización de permisos esté registrada, activa y haya corrido. |
| Cuenta de Grafana | Que el usuario dedicado pueda loguearse en la API de Grafana; en modo `per_user`, que sea Grafana Admin. Los errores de API vienen con una pista según la causa (DNS, conexión rechazada, timeout, certificado no confiable, contraseña incorrecta, URL incorrecta, redirect, URL rechazada por `GLPI_SERVERSIDE_URL_ALLOWLIST` de GLPI — cuyo valor por defecto rechaza URLs con puerto explícito, como `:3000`). |
| Settings de Grafana (grafana.ini) | La configuración con la que Grafana está corriendo realmente, comparada con lo que pide la guía: `allow_embedding`, y después `[auth.proxy]` y `[live] allowed_origins` en modo proxy, o `[auth.jwt]` (`jwk_set_url` apuntando a este GLPI, `url_login`, `enable_login_token`, `username_claim`, `expect_claims`) si no. Requiere que el usuario dedicado sea Grafana Admin; sin eso el grupo queda como *Skipped* y hay que comparar el `grafana.ini` a mano. |
| Seguridad | Le manda a la URL de Grafana un request con solo el header `X-WEBAUTH-USER` (el login del propio usuario dedicado — sin contraseña ni secreto compartido): Grafana **no** tiene que loguearlo. Corre también con el proxy desactivado, por si `[auth.proxy]` quedó activo en Grafana. Solo se prueba la URL de Grafana configurada; otras direcciones por las que se pueda llegar a Grafana no. |
| Desde este navegador (modo proxy) | Un request a `<proxy base URL><embed path>/api/user` y un websocket de Grafana Live a `<embed path>/api/live/ws`, con tu sesión de GLPI — el mismo camino que recorre el iframe de un dashboard. Distingue un rechazo del servidor web de GLPI (`auth_check.php`), uno de Grafana (normalmente el secreto compartido no coincide), un location de nginx faltante y un upstream inalcanzable. Los navegadores no exponen por qué falló un websocket, así que esa fila lista las causas habituales en orden. En modo `per_user`, correrlo con un usuario que tenga al menos un permiso sobre un dashboard: GLPI rechaza a cualquier otro a propósito. |

No cubre: si **el servidor de Grafana** llega a la URL del JWKS (ver *Troubleshooting de JWKS* más arriba), ni lo que solo se ve en los logs de Grafana o del servidor web — los requests rechazados por `auth_check.php` quedan registrados en el `grafana-errors.log` del plugin, en el directorio de logs de GLPI.
