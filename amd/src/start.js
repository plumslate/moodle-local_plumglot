// This file is part of Moodle - https://moodle.org/
//
// Moodle is free software: you can redistribute it and/or modify
// it under the terms of the GNU General Public License as published by
// the Free Software Foundation, either version 3 of the License, or
// (at your option) any later version.
//
// Moodle is distributed in the hope that it will be useful,
// but WITHOUT ANY WARRANTY; without even the implied warranty of
// MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE.  See the
// GNU General Public License for more details.
//
// You should have received a copy of the GNU General Public License
// along with Moodle.  If not, see <https://www.gnu.org/licenses/>.

/**
 * Start form: suggest the new course's names when a language is chosen.
 *
 * @module     local_plumglot/start
 * @copyright  2026 Plum Slate Studio
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
define(['core_form/events'], function(FormEvents) {
    return {
        init: function() {
            var root = document.querySelector('[data-region="plumglot-start"]');
            var taken = (root ? JSON.parse(root.dataset.taken || '[]') : []).map(function(n) {
                return n.toLowerCase();
            });
            var lang = document.getElementById('id_targetlang');
            var short = document.getElementById('id_shortname');
            if (!lang || !short) {
                return;
            }
            var suggested = null;
            lang.addEventListener('change', function() {
                var code = lang.value;
                if (!code || (short.value !== '' && short.value !== suggested)) {
                    return;
                }
                var base = short.dataset.original + '_' + code.replace(/_wp$/, '');
                suggested = base;
                for (var i = 2; taken.indexOf(suggested.toLowerCase()) !== -1; i++) {
                    suggested = base + '_' + i;
                }
                short.value = suggested;
                // An empty message takes away "Required", which may have been shown before.
                FormEvents.notifyFieldValidationFailure(short, '');
            });
        }
    };
});
