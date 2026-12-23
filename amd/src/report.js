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
 * To-do list: mark items as done, or ignore them.
 *
 * @module     local_plumglot/report
 * @copyright  2026 Plum Slate Studio
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
define(['core/config', 'core/str', 'core/notification'], function(Config, Str, Notification) {
    // Before the new course exists, items can only be ignored; afterwards also ticked when done.
    var before = function(el) {
        return el.closest('[data-region="report"]').dataset.before === '1';
    };
    var progress = function(el, boxes) {
        var n = Array.prototype.filter.call(boxes, function(b) {
            return b.checked;
        }).length;
        var total = boxes.length;
        if (n < total) {
            return Str.get_string('report_todo', 'local_plumglot', total - n);
        }
        return Str.get_string(before(el) ? 'report_nothing' : 'report_alldone', 'local_plumglot');
    };
    var count = function(area, region) {
        var el = area ? area.querySelector('[data-region="' + region + '"]') : null;
        var boxes = area ? area.querySelectorAll('[data-tick]') : [];
        if (!el || !boxes.length) {
            return;
        }
        if (area.classList.contains('ct-report-part')) {
            area.classList.toggle('is-finished', !area.querySelector('[data-tick]:not(:checked)'));
        }
        progress(area, boxes).then(function(s) {
            el.textContent = s;
            return s;
        }).catch(Notification.exception);
    };
    // The sentence at the top of the page that says how much is left.
    var countAll = function(root) {
        var el = document.querySelector('[data-region="keptleft"]');
        if (el) {
            var kept = root.querySelectorAll('[data-region="keptpart"] [data-tick]:not(:checked)').length;
            if (!kept) {
                window.location.reload();
                return;
            }
            (kept === 1 ? Str.get_string('review_kept1', 'local_plumglot') : Str.get_string('review_kept', 'local_plumglot', kept))
                .then(function(s) {
                    el.textContent = s;
                    return s;
                }).catch(Notification.exception);
        }
        el = document.querySelector('[data-region="nowleft"]');
        if (!el || before(root)) {
            return;
        }
        // Texts that still want a look count too.
        var left = root.querySelectorAll('[data-tick]:not(:checked)').length + (parseInt(el.dataset.check, 10) || 0);
        if (!left) {
            // The last item is done: show the next step.
            window.location.reload();
            return;
        }
        (left === 1 ? Str.get_string('now_finish_1', 'local_plumglot') : Str.get_string('now_finish_n', 'local_plumglot', left))
            .then(function(s) {
                el.textContent = s;
                return s;
            }).catch(Notification.exception);
    };
    // "Ignore all 5" next to a place, or "Put back all 5" when everything there is ignored.
    var ignorePlace = function(place) {
        var button = place ? place.querySelector('[data-action="ignoreplace"]') : null;
        if (!button) {
            return;
        }
        var open = place.querySelectorAll('.ct-tick:not(.is-done)').length;
        var ignored = place.querySelectorAll('.ct-tick.is-ignored').length;
        button.dataset.putback = open ? '' : '1';
        button.hidden = open ? open < 2 : ignored < 2;
        if (!button.hidden) {
            Str.get_string(open ? 'report_ignorealln' : 'report_putbackalln', 'local_plumglot', open || ignored).then(function(s) {
                button.textContent = s;
                return s;
            }).catch(Notification.exception);
        }
    };
    var save = function(jobid, boxes, done, ignored) {
        ignored = !!ignored;
        var body = new URLSearchParams({action: 'tick', jobid: jobid,
            key: boxes.map(function(b) {
                return b.dataset.tick;
            }).join(','),
            done: done ? 1 : 0, ignored: ignored ? 1 : 0, sesskey: Config.sesskey});
        var show = function(state) {
            var name = !state ? 'open' : (ignored ? 'ignored' : 'done');
            boxes.forEach(function(box) {
                box.checked = state;
                var item = box.closest('.ct-tick');
                item.classList.toggle('is-done', state);
                item.classList.toggle('is-ignored', state && ignored);
                item.querySelectorAll('[data-when]').forEach(function(b) {
                    b.hidden = b.dataset.when !== name;
                });
                // What is ignored leaves the list at once; what is done stays in sight until the page is opened again.
                item.hidden = hiding && state && ignored;
            });
            ignorePlace(boxes[0].closest('[data-region="place"]'));
            count(boxes[0].closest('.ct-report-part'), 'progress');
            count(boxes[0].closest('[data-region="imagegroup"]'), 'groupprogress');
            regroup(boxes[0].closest('[data-region="report"]'));
        };
        show(done);
        fetch(Config.wwwroot + '/local/plumglot/ajax.php', {method: 'POST', credentials: 'same-origin', body: body})
            .then(function(r) {
                if (!r.ok) {
                    throw new Error(r.statusText);
                }
                return r.json();
            })
            .then(function(res) {
                if (res.error) {
                    throw new Error(res.error);
                }
                countAll(boxes[0].closest('[data-region="report"]'));
                return res;
            })
            .catch(function(err) {
                show(!done);
                Notification.exception(err);
            });
    };
    // Done and ignored items are hidden at first, so that the report reads as a to-do list.
    var hiding = false;
    var showToggle = function() {
        var button = document.querySelector('[data-action="toggledone"]');
        if (button) {
            // With nothing left, there is no shorter list to show.
            button.hidden = !document.querySelector('[data-region="report"] .ct-tick.is-done') ||
                (!hiding && !document.querySelector('[data-region="report"] .ct-tick:not(.is-done)'));
            button.textContent = hiding ? button.dataset.showall : button.dataset.showleft;
        }
    };
    var regroup = function(root) {
        // From the inside out, so that a place is hidden when all its groups are.
        ['decogroup', 'imagegroup', 'linkgroup', 'place'].forEach(function(region) {
            root.querySelectorAll('[data-region="' + region + '"]').forEach(function(group) {
                group.hidden = hiding && !group.querySelector('.ct-tick:not([hidden])');
            });
        });
        showToggle();
    };
    var hideDone = function(root, hide) {
        hiding = hide;
        root.querySelectorAll('.ct-tick').forEach(function(item) {
            item.hidden = hide && item.classList.contains('is-done');
        });
        regroup(root);
    };
    return {
        init: function() {
            var root = document.querySelector('[data-region="report"]');
            if (!root) {
                return;
            }
            var jobid = root.dataset.jobid;
            root.addEventListener('click', function(e) {
                var button = e.target.closest('.ct-do');
                if (!button) {
                    return;
                }
                // The button disappears: the next one gets the focus.
                var buttons = Array.prototype.filter.call(root.querySelectorAll('.ct-do'), function(b) {
                    // Of the next item, not the other button of this one.
                    return b === button || (b.offsetParent !== null && !button.parentNode.contains(b));
                });
                var i = buttons.indexOf(button);
                var next = buttons[i + 1] || buttons[i - 1];
                var item = button.closest('.ct-tick');
                var putback = button.dataset.action === 'putback';
                save(jobid, [item.querySelector('[data-tick]')], !putback,
                    putback ? item.classList.contains('is-ignored') : button.dataset.action === 'ignore');
                if (next) {
                    next.focus({preventScroll: true});
                }
            });
            root.querySelectorAll('[data-region="place"]').forEach(ignorePlace);
            // Everything in a place at once.
            root.addEventListener('click', function(e) {
                var button = e.target.closest('[data-action="ignoreplace"]');
                if (!button) {
                    return;
                }
                var back = button.dataset.putback === '1';
                var items = button.closest('[data-region="place"]').querySelectorAll(
                    back ? '.ct-tick.is-ignored [data-tick]' : '.ct-tick:not(.is-done) [data-tick]');
                if (items.length) {
                    save(jobid, Array.prototype.slice.call(items), !back, true);
                }
            });
            // All pictures of a group at once.
            root.addEventListener('click', function(e) {
                var button = e.target.closest('[data-action="ignoreall"]');
                if (!button) {
                    return;
                }
                var open = Array.prototype.filter.call(
                    button.closest('[data-region="decogroup"], [data-region="imagegroup"]').querySelectorAll('[data-tick]'),
                    function(b) {
                        return !b.checked;
                    }
                );
                if (open.length) {
                    save(jobid, open, true, true);
                }
            });
            var toggle = root.querySelector('[data-action="toggledone"]');
            if (toggle) {
                toggle.addEventListener('click', function() {
                    hideDone(root, !hiding);
                });
                hideDone(root, before(root) || !!root.querySelector('.ct-tick:not(.is-done)'));
            }
        }
    };
});
