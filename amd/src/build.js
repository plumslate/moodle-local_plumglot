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
 * The button that creates the translated course, or updates it.
 *
 * @module     local_plumglot/build
 * @copyright  2026 Plum Slate Studio
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
define(['core/config', 'core/str', 'core/notification'], function(Config, Str, Notification) {
    var build = function(button, deletedata) {
        var body = new URLSearchParams({action: 'build', jobid: button.dataset.jobid, sesskey: Config.sesskey});
        if (deletedata) {
            body.append('deletedata', 1);
        }
        button.disabled = true;
        return fetch(Config.wwwroot + '/local/plumglot/ajax.php', {method: 'POST', credentials: 'same-origin', body: body})
            .then(function(r) {
                if (!r.ok) {
                    throw new Error(r.statusText);
                }
                return r.json();
            })
            .then(function(res) {
                // With a problem, the address leads to the page where it can be solved.
                window.location.href = res.url;
                return res;
            })
            .catch(function(err) {
                button.disabled = false;
                Notification.exception(err);
            });
    };
    return {
        init: function() {
            document.addEventListener('click', function(e) {
                var button = e.target.closest('[data-action="build"]');
                if (!button) {
                    return;
                }
                if (!button.dataset.isupdate) {
                    // The new course is hidden and can be deleted: nothing to ask.
                    build(button);
                    return;
                }
                // What an update does depends on what was changed and marked as done, also since this page was opened.
                var params = new URLSearchParams({action: 'confirm', jobid: button.dataset.jobid, sesskey: Config.sesskey});
                Promise.all([
                    Str.get_string('updatecourse_title', 'local_plumglot'),
                    fetch(Config.wwwroot + '/local/plumglot/ajax.php', {method: 'POST', credentials: 'same-origin', body: params})
                        .then(function(r) {
                            if (!r.ok) {
                                throw new Error(r.statusText);
                            }
                            return r.json();
                        })
                ]).then(function(res) {
                    Notification.saveCancelPromise(res[0], res[1].html, res[0]).then(function() {
                        return build(button, res[1].deletedata);
                    }).catch(function() {
                        // Cancelled.
                    });
                    return res;
                }).catch(Notification.exception);
            });
            document.addEventListener('click', function(e) {
                var button = e.target.closest('[data-action="showcourse"]');
                if (!button) {
                    return;
                }
                var title = button.textContent.trim();
                Notification.saveCancelPromise(title, button.dataset.confirm, title).then(function() {
                    window.location.href = button.dataset.url;
                    return true;
                }).catch(function() {
                    // Cancelled.
                });
            });
        }
    };
});
