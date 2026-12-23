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
 * Progress page: follow the background job without reloading.
 *
 * @module     local_plumglot/progress
 * @copyright  2026 Plum Slate Studio
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
define(['core/config'], function(Config) {
    return {
        init: function(jobid, running) {
            if (!running) {
                return;
            }
            var root = document.querySelector('[data-region="ct-progress"]');
            var bar = root.querySelector('[data-region="bar"]');
            var message = root.querySelector('[data-region="message"]');
            var percent = root.querySelector('[data-region="percent"]');
            var hint = root.querySelector('[data-region="hint"]');
            var laststatus = null;
            // Do the work from this page, so it does not wait for the site's cron. A few tries per page load only:
            // if a run keeps getting cut off (for example by a web server time limit), cron takes over.
            var inflight = false;
            var kicks = 0;
            var kick = function() {
                if (inflight || kicks >= 3) {
                    return;
                }
                inflight = true;
                kicks++;
                var body = new URLSearchParams({action: 'run', jobid: jobid, sesskey: Config.sesskey});
                fetch(Config.wwwroot + '/local/plumglot/ajax.php', {method: 'POST', credentials: 'same-origin', body: body})
                    .catch(function() {
                        return null;
                    })
                    .then(function() {
                        inflight = false;
                    });
            };
            kick();
            var poll = function() {
                fetch(Config.wwwroot + '/local/plumglot/ajax.php?action=status&jobid=' + jobid, {credentials: 'same-origin'})
                    .then(function(r) {
                        return r.json();
                    })
                    .then(function(state) {
                        if ((laststatus !== null && state.status !== laststatus) || state.stuck) {
                            // A new step started or the job finished: show the full new state.
                            window.location.reload();
                            return;
                        }
                        laststatus = state.status;
                        if (state.idle) {
                            kick();
                        }
                        if (hint) {
                            hint.textContent = state.hint || '';
                            hint.hidden = !state.hint;
                        }
                        bar.style.width = state.percent + '%';
                        message.classList.toggle('is-waiting', !!state.waiting);
                        percent.textContent = state.percent + '%';
                        var spinner = message.querySelector('.spinner-border');
                        message.textContent = ' ' + state.message;
                        if (spinner) {
                            message.prepend(spinner);
                        }
                        if (state.running) {
                            setTimeout(poll, 2000);
                        } else {
                            window.location.reload();
                        }
                    })
                    .catch(function() {
                        setTimeout(poll, 5000);
                    });
            };
            setTimeout(poll, 2000);
        }
    };
});
