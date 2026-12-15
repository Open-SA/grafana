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
   // the value of the input named by its data-copy-target into the
   // clipboard (used by both the JWKS URL and the proxy shared secret
   // fields — adding a third read-only+copy field needs no JS changes).
   $(document).on('click', '.grafana-copy-clipboard', function() {
      var button = this;
      var input  = document.getElementById(button.dataset.copyTarget);
      var text   = button.querySelector('.grafana-copy-text');
      var icon   = button.querySelector('.grafana-copy-icon');

      navigator.clipboard.writeText(input.value)
         .then(() => {
            input.select();

            var copied_text = document.getElementById("translated_copied").value;
            var copy_text   = document.getElementById("translated_copy").value;

            text.innerText = copied_text;
            icon.className = "ti ti-check";
            button.classList.add("btn-success");

            setTimeout(() => {
               text.innerText = copy_text;
               icon.className = "ti ti-clipboard";
               button.classList.remove("btn-success");
               input.blur();
            }, 4000);

         })
         .catch(err => {
            console.error('Error copying to clipboard: ', err);
            text.innerText = "Error";
            icon.className = "ti ti-face-sad";
         });
   });


});
