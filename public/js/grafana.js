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
 * @link      https://github.com/Open-Sa/grafana 
 * -------------------------------------------------------------------------
 */

function grafanaHighlightJson(pre) {
   var raw = pre.textContent;
   pre.innerHTML = raw
      .replace(/&/g, '&amp;').replace(/</g, '&lt;').replace(/>/g, '&gt;')
      .replace(
         /("(?:\\u[0-9a-fA-F]{4}|\\[^u]|[^\\"])*"(\s*:)?|true|false|null|-?\d+(?:\.\d*)?(?:[eE][+-]?\d+)?)/g,
         function(m) {
            if (/^"/.test(m)) {
               return /:$/.test(m)
                  ? '<span class="gj-key">' + m + '</span>'
                  : '<span class="gj-str">' + m + '</span>';
            }
            if (m === 'true' || m === 'false') return '<span class="gj-bool">' + m + '</span>';
            if (m === 'null')                  return '<span class="gj-null">' + m + '</span>';
            return '<span class="gj-num">' + m + '</span>';
         }
      );
}

/**
 * printf-style %s, %d and %1$s placeholders, as in the plugin's translated
 * strings (Diagnostics::getBrowserMessages()).
 */
function grafanaFormat(text, args) {
   var next = 0;
   return String(text).replace(/%(?:(\d+)\$)?[sd]/g, function(match, position) {
      var value = position ? args[position - 1] : args[next++];
      return value === undefined ? match : String(value);
   });
}

/**
 * What the browser-side request to <embed path>/api/user says about the
 * proxy chain (Diagnostics::checkBrowserSide()). An auth_request rejection
 * comes from nginx itself (HTML); Grafana's own answers are JSON — that's
 * what tells "GLPI's side rejected it" from "Grafana did".
 *
 * @param {{type: string, status: number, isJson: boolean, login: ?string}} answer
 *        type is "opaqueredirect" for a redirect (fetch with redirect: "manual")
 * @param {?string} expectedLogin null in per-user mode before the admin's
 *        first dashboard: auth_check links their account on this request
 * @returns {{status: string, key: string, args: Array}} key: a message of
 *          Diagnostics::getBrowserMessages()
 */
function grafanaClassifyProxyAnswer(answer, expectedLogin) {
   var code = answer.status;

   if (answer.type === 'opaqueredirect') {
      return {status: 'error', key: 'redirect', args: []};
   }
   if (code >= 200 && code < 300) {
      if (!answer.isJson || typeof answer.login !== 'string') {
         return {status: 'error', key: 'not_grafana', args: [code]};
      }
      if (expectedLogin === null) {
         return {status: 'ok', key: 'user_ok_new', args: [answer.login]};
      }
      return answer.login === expectedLogin
         ? {status: 'ok', key: 'user_ok', args: [answer.login]}
         : {status: 'warning', key: 'user_mismatch', args: [answer.login, expectedLogin]};
   }
   if (code === 401 || code === 403) {
      if (answer.isJson) {
         return {status: 'error', key: 'grafana_rejected', args: [code]};
      }
      return {status: 'error', key: code === 401 ? 'auth_401' : 'auth_403', args: []};
   }
   if (code === 404) {
      return answer.isJson
         ? {status: 'error', key: 'grafana_404', args: []}
         : {status: 'error', key: 'not_grafana', args: [code]};
   }
   if (code === 500) {
      return {status: 'error', key: 'server_error', args: []};
   }
   if (code === 502 || code === 503 || code === 504) {
      return {status: 'error', key: 'gateway', args: [code]};
   }
   return {status: 'warning', key: 'unexpected', args: [code]};
}

$(function() {

   // do like a jquery toggle but based on a parameter
   $.fn.toggleFromValue = function(val) {
      if (val === 1
          || val === "1"
          || val === true) {
         this.show();
      } else {
         this.hide();
      }
   };

   $(document).on("click", ".grafana-folder-toggle", function() {
      $(this).closest('.grafana-tree-folder').toggleClass('expanded');
   });

   $(document).on("click", "a.extract", function() {
      var uid = $(this).data('uid');
      var type = $(this).data('type');
      glpi_ajax_dialog({
         dialogclass: 'modal-lg',
         url: CFG_GLPI.root_doc + GLPI_PLUGINS_PATH.grafana + '/ajax/extract_json.php',
         params: {
            uid: uid,
            type: type
         },
         done: function() {
            var pre = document.getElementById('grafana-json-output');
            if (pre) {
               grafanaHighlightJson(pre);
            }
         }
      });
   });

   $(document).on('change', '.grafana-actor-type', function() {
      var type    = $(this).val();
      var targetId = '#' + $(this).data('target');
      var ajaxUrl  = $(this).data('ajax-url');

      $(targetId).html('');
      if (!type) {
         return;
      }
      $(targetId).load(ajaxUrl, { type: type });
   });

   $(document).on('click', '#toggle_password', function() {
      var input = document.getElementById('grafanaconfig_password');
      var icon  = document.getElementById('password_eye_icon');
      if (input.type === 'password') {
         input.type      = 'text';
         icon.className  = 'ti ti-eye-off';
      } else {
         input.type      = 'password';
         icon.className  = 'ti ti-eye';
      }
   });

   // Generic copy-to-clipboard button: any element with this class copies
   // the element named by its data-copy-target into the clipboard — an
   // input's value (JWKS URL, proxy shared secret) or any other element's
   // visible text (the setup guide's generated config blocks).
   $(document).on('click', '.grafana-copy-clipboard', function() {
      var button  = this;
      var input   = document.getElementById(button.dataset.copyTarget);
      var isInput = input.tagName === 'INPUT' || input.tagName === 'TEXTAREA';
      var text    = button.querySelector('.grafana-copy-text');
      var icon    = button.querySelector('.grafana-copy-icon');

      navigator.clipboard.writeText(isInput ? input.value : input.innerText)
         .then(() => {
            if (isInput) {
               input.select();
            }

            var copied_text = document.getElementById("translated_copied").value;
            var copy_text   = document.getElementById("translated_copy").value;

            text.innerText = copied_text;
            icon.className = "ti ti-check";
            button.classList.add("btn-success");

            setTimeout(() => {
               text.innerText = copy_text;
               icon.className = "ti ti-clipboard";
               button.classList.remove("btn-success");
               if (isInput) {
                  input.blur();
               }
            }, 4000);

         })
         .catch(err => {
            console.error('Error copying to clipboard: ', err);
            text.innerText = "Error";
            icon.className = "ti ti-face-sad";
         });
   });

   // Setup guide tab (templates/setup/guide.html.twig): every variant is
   // rendered server-side, this only shows the one matching the selectors
   // and fills the <grafana-upstream>/<php-fpm> placeholders from inputs
   // that are never submitted. Values only reach the page as textContent.
   var SETUP_INPUT_PATTERNS = {
      'grafana-upstream': /^https?:\/\/(?:[A-Za-z0-9.-]+|\[[0-9A-Fa-f:]+\])(?::(\d{1,5}))?$/i,
      'php-fpm': /^(?:unix:\/[A-Za-z0-9._\/@-]+|(?:[A-Za-z0-9.-]+|\[[0-9A-Fa-f:]+\]):(\d{1,5}))$/
   };

   function grafanaSetupIsValid(key, value) {
      var match = SETUP_INPUT_PATTERNS[key].exec(value);
      if (!match || value.indexOf('..') !== -1) {
         return false;
      }
      var port = match[1];
      return port === undefined || (Number(port) >= 1 && Number(port) <= 65535);
   }

   function grafanaSetupRefresh() {
      var guide = document.querySelector('.grafana-setup-guide');
      if (!guide) {
         return;
      }
      var state = {};
      guide.querySelectorAll('[data-setup-toggle]').forEach(function(select) {
         state[select.dataset.setupToggle] = select.value;
      });
      guide.querySelectorAll('[data-setup-show]').forEach(function(element) {
         var visible = element.dataset.setupShow.split(/\s+/).every(function(condition) {
            var parts = condition.split(':');
            return state[parts[0]] === parts[1];
         });
         element.classList.toggle('d-none', !visible);
      });
   }

   function grafanaSetupFill(input) {
      var key   = input.dataset.setupInputSource;
      var value = input.value.trim().replace(/\/+$/, '');
      var valid = value !== '' && grafanaSetupIsValid(key, value);

      input.classList.toggle('is-invalid', value !== '' && !valid);
      document.querySelectorAll('[data-setup-input="' + key + '"]').forEach(function(placeholder) {
         placeholder.textContent = valid ? value : '<' + key + '>';
         placeholder.classList.toggle('grafana-setup-ph-filled', valid);
      });
   }

   // Config page tabs: reopen the active tab after the reload that follows
   // every save (Html::back() redirects to the referer, which never carries
   // the #fragment), and let a "#<tab>" link (e.g. config.php#setup) open
   // a given tab. Tab names are the pane ids without "grafana-tab-".
   var TAB_STORAGE_KEY = 'grafana_config_active_tab';
   var configTabs      = document.getElementById('grafana-config-tabs');
   var configPage      = configTabs ? configTabs.closest('.grafana_config') : null;

   function grafanaSessionGet(key) {
      try { return sessionStorage.getItem(key); } catch (e) { return null; }
   }

   function grafanaSessionSet(key, value) {
      try {
         if (value === null) {
            sessionStorage.removeItem(key);
         } else {
            sessionStorage.setItem(key, value);
         }
      } catch (e) {}
   }

   // Diagnostics tab: the checks call Grafana's API (a few seconds at worst
   // when it doesn't answer), so they run when the tab is first opened and
   // from its button — never on every load of the config page.
   var diagnostics       = document.getElementById('grafana_diagnostics');
   var diagnosticsTabBtn = document.getElementById('grafana-tab-diagnostics-btn');
   var diagnosticsRan    = false;

   function grafanaDiagnosticsMessage(className, text, withSpinner) {
      var box = document.createElement('div');
      box.className = className;
      if (withSpinner) {
         var spinner = document.createElement('span');
         spinner.className = 'spinner-border spinner-border-sm me-2';
         spinner.setAttribute('aria-hidden', 'true');
         box.appendChild(spinner);
      }
      box.appendChild(document.createTextNode(text));
      return box;
   }

   // Browser-side checks (Diagnostics::checkBrowserSide()): rendered as
   // "pending" by the server, run here with the admin's own GLPI session,
   // through the same web server path a dashboard's iframe takes.
   var GRAFANA_WS_TIMEOUT = 8; // seconds

   function grafanaSetDiagnostic(root, ctx, id, status, detail, hint) {
      var row = root.querySelector('[data-diagnostic="' + id + '"]');
      if (!row) {
         return;
      }
      row.dataset.status = status;
      row.querySelector('i.ti').className = 'ti ' + (ctx.status_icons[status] || '') + ' fs-2';

      var body = row.querySelector('[data-grafana-diagnostic-body]');
      body.querySelector('.visually-hidden').textContent = (ctx.status_labels[status] || status) + ':';
      body.querySelector('strong').className = (status === 'skipped' || status === 'na') ? 'text-muted' : '';
      body.querySelectorAll(':scope > div').forEach(function(div) { div.remove(); });

      if (detail) {
         var detailDiv = document.createElement('div');
         detailDiv.className = 'text-muted';
         detailDiv.textContent = detail;
         body.appendChild(detailDiv);
      }
      if (hint) {
         var hintDiv  = document.createElement('div');
         var hintIcon = document.createElement('i');
         hintDiv.className  = 'mt-1';
         hintIcon.className = 'ti ti-bulb text-warning';
         hintIcon.setAttribute('aria-hidden', 'true');
         hintDiv.appendChild(hintIcon);
         hintDiv.appendChild(document.createTextNode(' ' + hint));
         body.appendChild(hintDiv);
      }
   }

   function grafanaUpdateDiagnosticsSummary(root, ctx) {
      var errors   = root.querySelectorAll('[data-diagnostic][data-status="error"]').length;
      var warnings = root.querySelectorAll('[data-diagnostic][data-status="warning"]').length;
      var summary  = root.querySelector('[data-grafana-summary]');

      summary.classList.remove('alert-danger', 'alert-warning', 'alert-success');
      summary.classList.add(errors ? 'alert-danger' : (warnings ? 'alert-warning' : 'alert-success'));
      root.querySelector('[data-grafana-summary-text]').textContent = (errors || warnings)
         ? grafanaFormat(ctx.messages.summary_problems, [errors, warnings])
         : ctx.messages.summary_ok;
   }

   // fetch() can only read the answer of a same-origin URL; GLPI's session
   // cookie only goes along with it there anyway.
   function grafanaProbeProxyUser(ctx) {
      if (new URL(ctx.user_url, window.location.href).origin !== window.location.origin) {
         return Promise.resolve({status: 'skipped', key: 'cross_origin', args: [ctx.user_url]});
      }

      return fetch(ctx.user_url, {
         credentials: 'same-origin',
         redirect: 'manual',
         cache: 'no-store',
         headers: {'Accept': 'application/json'},
      }).then(function(response) {
         var isJson = (response.headers.get('content-type') || '').indexOf('json') !== -1;
         var body   = isJson ? response.json().catch(function() { return null; }) : Promise.resolve(null);

         return body.then(function(data) {
            return grafanaClassifyProxyAnswer({
               type:   response.type,
               status: response.status,
               isJson: isJson && data !== null,
               login:  data && typeof data.login === 'string' ? data.login : null,
            }, ctx.expected_login);
         });
      }, function(error) {
         return {status: 'error', key: 'network', args: [error.message]};
      });
   }

   // Browsers don't expose why a websocket failed (status, Origin check…):
   // only whether it opened.
   function grafanaProbeLiveWebsocket(ctx) {
      return new Promise(function(resolve) {
         var socket = null;
         var done   = false;
         var timer  = null;

         function finish(outcome) {
            if (done) {
               return;
            }
            done = true;
            clearTimeout(timer);
            if (socket) {
               socket.onopen = socket.onerror = socket.onclose = null;
               try { socket.close(); } catch (e) {}
            }
            resolve(outcome);
         }

         timer = setTimeout(function() {
            finish({status: 'warning', key: 'ws_timeout', args: [GRAFANA_WS_TIMEOUT]});
         }, GRAFANA_WS_TIMEOUT * 1000);

         try {
            socket = new WebSocket(ctx.ws_url);
         } catch (e) {
            // eg. a ws:// URL from an https:// page
            finish({status: 'error', key: 'ws_failed', args: []});
            return;
         }
         socket.onopen = function() {
            finish({status: 'ok', key: 'ws_ok', args: []});
         };
         socket.onerror = socket.onclose = function() {
            finish({status: 'error', key: 'ws_failed', args: []});
         };
      });
   }

   function grafanaRunBrowserChecks(root) {
      var ctx = null;
      try { ctx = JSON.parse(root.dataset.browser || 'null'); } catch (e) {}
      var userRow = root.querySelector('[data-diagnostic="browser_proxy_user"]');
      if (!ctx || !userRow || userRow.dataset.status !== 'pending') {
         return;
      }

      function report(id, outcome) {
         grafanaSetDiagnostic(
            root,
            ctx,
            id,
            outcome.status,
            grafanaFormat(ctx.messages[outcome.key] || outcome.key, outcome.args),
            ctx.messages[outcome.key + '_hint'] || null
         );
      }

      grafanaProbeProxyUser(ctx)
         .then(function(outcome) {
            report('browser_proxy_user', outcome);
            // Same auth_request path: it would fail for the same reason.
            // Cross-origin is only unreadable for fetch(), not for websockets.
            if (outcome.status !== 'ok' && outcome.key !== 'cross_origin') {
               report('browser_live_ws', {status: 'skipped', key: 'ws_skipped', args: []});
               return null;
            }
            return grafanaProbeLiveWebsocket(ctx).then(function(wsOutcome) {
               report('browser_live_ws', wsOutcome);
            });
         })
         .finally(function() {
            grafanaUpdateDiagnosticsSummary(root, ctx);
         });
   }

   function grafanaRunDiagnostics() {
      var button  = document.getElementById('grafana_diagnostics_run');
      var results = document.getElementById('grafana_diagnostics_results');

      diagnosticsRan  = true;
      button.disabled = true;
      results.setAttribute('aria-busy', 'true');
      results.replaceChildren(grafanaDiagnosticsMessage('text-muted', diagnostics.dataset.runningLabel, true));

      fetch(diagnostics.dataset.url, {
         credentials: 'same-origin',
         headers: {'X-Requested-With': 'XMLHttpRequest'},
      })
         .then(function(response) {
            if (!response.ok) {
               throw new Error(diagnostics.dataset.failedLabel + ' (HTTP ' + response.status + ').');
            }
            return response.text();
         })
         .then(function(html) {
            // An expired session answers with GLPI's login page, not an error
            // code. DOMParser keeps any <script> in an unexpected answer
            // inert, and only our own marked node is inserted.
            var parsed = new DOMParser().parseFromString(html, 'text/html');
            var node   = parsed.querySelector('[data-grafana-diagnostics]');
            if (!node) {
               throw new Error(diagnostics.dataset.unexpectedLabel);
            }
            results.replaceChildren(document.importNode(node, true));
            grafanaRunBrowserChecks(results.querySelector('[data-grafana-diagnostics]'));
         })
         .catch(function(error) {
            results.replaceChildren(grafanaDiagnosticsMessage('alert alert-danger', error.message, false));
         })
         .finally(function() {
            button.disabled = false;
            results.removeAttribute('aria-busy');
         });
   }

   // Links from one config tab to another (eg. a diagnostics hint pointing
   // to the Setup guide): a plain #hash link would not switch tabs.
   $(document).on('click', '[data-grafana-open-tab]', function(event) {
      var target = document.querySelector('#grafana-config-tabs [data-bs-target="#grafana-tab-' + this.dataset.grafanaOpenTab + '"]');
      if (target) {
         event.preventDefault();
         bootstrap.Tab.getOrCreateInstance(target).show();
         target.scrollIntoView({block: 'nearest'});
      }
   });

   if (diagnostics && diagnosticsTabBtn) {
      diagnosticsTabBtn.addEventListener('shown.bs.tab', function() {
         if (!diagnosticsRan) {
            grafanaRunDiagnostics();
         }
      });
      document.getElementById('grafana_diagnostics_run').addEventListener('click', grafanaRunDiagnostics);
   }

   if (configPage) {
      var tabToOpen = window.location.hash.replace(/^#/, '') || grafanaSessionGet(TAB_STORAGE_KEY);
      grafanaSessionSet(TAB_STORAGE_KEY, null);
      if (tabToOpen && /^[a-z]+$/.test(tabToOpen)) {
         var tabButton = configTabs.querySelector('[data-bs-target="#grafana-tab-' + tabToOpen + '"]');
         if (tabButton) {
            bootstrap.Tab.getOrCreateInstance(tabButton).show();
         }
      }

      // A non-id hash: "#grafana-tab-setup" would make the browser scroll to it.
      configTabs.addEventListener('shown.bs.tab', function(event) {
         history.replaceState(null, '', '#' + event.target.dataset.bsTarget.replace('#grafana-tab-', ''));
      });

      // Bubbles up after the form's own inline onsubmit, so a cancelled
      // confirm() (rotate keys/secret) is already defaultPrevented here.
      configPage.addEventListener('submit', function(event) {
         var active = configTabs.querySelector('.nav-link.active');
         if (!event.defaultPrevented && active) {
            grafanaSessionSet(TAB_STORAGE_KEY, active.dataset.bsTarget.replace('#grafana-tab-', ''));
         }
      });
   }

   // The guide's web server selectors and address inputs are remembered in
   // this browser (localStorage), never sent to GLPI. The "with/without
   // proxy" selector is deliberately left out: it defaults to what the
   // plugin config currently uses, and a remembered value could show the
   // guide for the mode the instance is no longer in.
   var SETUP_STORAGE_KEY = 'grafana_setup_guide';

   function grafanaSetupFields() {
      return document.querySelectorAll(
         '.grafana-setup-guide [data-setup-toggle]:not([data-setup-toggle="mode"]), .grafana-setup-guide [data-setup-input-source]'
      );
   }

   function grafanaSetupFieldKey(field) {
      return field.dataset.setupToggle || field.dataset.setupInputSource;
   }

   function grafanaSetupSave() {
      var values = {};
      grafanaSetupFields().forEach(function(field) {
         values[grafanaSetupFieldKey(field)] = field.value;
      });
      try { localStorage.setItem(SETUP_STORAGE_KEY, JSON.stringify(values)); } catch (e) {}
   }

   function grafanaSetupRestore() {
      var values = {};
      try { values = JSON.parse(localStorage.getItem(SETUP_STORAGE_KEY)) || {}; } catch (e) {}

      grafanaSetupFields().forEach(function(field) {
         var value = values[grafanaSetupFieldKey(field)];
         if (typeof value !== 'string') {
            return;
         }
         // A select only takes a value it actually offers.
         if (field.tagName === 'SELECT' && !field.querySelector('option[value="' + CSS.escape(value) + '"]')) {
            return;
         }
         field.value = value;
      });
   }

   $(document).on('change', '[data-setup-toggle]', function() {
      grafanaSetupRefresh();
      grafanaSetupSave();
   });
   $(document).on('input', '[data-setup-input-source]', function() {
      grafanaSetupFill(this);
      grafanaSetupSave();
   });
   $(document).on('click', '#grafana_setup_forget', function() {
      try { localStorage.removeItem(SETUP_STORAGE_KEY); } catch (e) {}
      grafanaSetupFields().forEach(function(field) {
         field.value = field.tagName === 'SELECT' ? field.options[0].value : '';
      });
      document.querySelectorAll('[data-setup-input-source]').forEach(grafanaSetupFill);
      grafanaSetupRefresh();
   });

   if (document.querySelector('.grafana-setup-guide')) {
      grafanaSetupRestore();
      document.querySelectorAll('[data-setup-input-source]').forEach(grafanaSetupFill);
      grafanaSetupRefresh();
   }
});
