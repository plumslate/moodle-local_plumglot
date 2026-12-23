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
 * Review page: filter, search, autosave, create the course.
 *
 * @module     local_plumglot/review
 * @copyright  2026 Plum Slate Studio
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
define(['core/config', 'core/str', 'core/notification', 'local_plumglot/richedit'], function(Config, Str, Notification, RichEdit) {
    var root;
    var jobid;
    var filter = 'all';
    var strings = {};

    var post = function(params) {
        var body = new URLSearchParams(params);
        body.append('jobid', jobid);
        body.append('sesskey', Config.sesskey);
        return fetch(Config.wwwroot + '/local/plumglot/ajax.php', {
            method: 'POST', credentials: 'same-origin', body: body
        }).then(function(r) {
            if (!r.ok) {
                throw new Error(r.status);
            }
            return r.json();
        }).then(function(res) {
            if (res.error) {
                var e = new Error(res.error);
                e.shown = res.error;
                throw e;
            }
            return res;
        });
    };
    var showError = function(err) {
        Notification.addNotification({message: err.shown || strings.error, type: 'error'});
        window.scrollTo({top: 0});
    };

    var updateCounts = function(res) {
        var counts = res.counts;
        var check = (counts.check || 0) + (counts.failed || 0);
        root.querySelectorAll('[data-count]').forEach(function(el) {
            el.textContent = check;
        });
        root.querySelector('.ct-checkleft .is-left').hidden = check === 0;
        root.querySelector('.ct-checkleft .is-clear').hidden = check !== 0;
        root.querySelector('.ct-checkleft .is-untouched').hidden = true;
        // Said only after something was saved.
        el(root.querySelector('[data-region="focus"]').hidden ? 'barsaved' : 'focussaved').textContent = strings.saved;
        root.querySelectorAll('[data-action="build"][data-isupdate="1"]').forEach(function(button) {
            button.hidden = !counts.changed;
            button.textContent = res.updatelabel;
        });
    };

    var showNotes = function(item, notes) {
        var box = item.querySelector('[data-region="notes"]');
        box.innerHTML = '';
        notes.forEach(function(n) {
            var d = document.createElement('div');
            d.className = 'ct-note';
            d.textContent = '⚠ ' + n;
            box.appendChild(d);
        });
        // Someone who saved a text has checked it, whatever the automatic check still says.
        var open = notes.length > 0 && item.dataset.status !== 'edited';
        item.classList.toggle('needs-check', open);
        item.querySelector('[data-action="markok"]').hidden = !open || item.dataset.toolong === '1';
        var area = item.closest('[data-region="area"]');
        var n = area.querySelectorAll('[data-region="item"].needs-check').length;
        area.querySelector('[data-region="areacheckn"]').textContent = n;
        area.querySelector('[data-region="areacheck"]').hidden = n === 0;
    };

    var setSaved = function(item, state) {
        var el = item.querySelector('[data-region="saved"]');
        el.className = 'ct-saved small' + (state === 'saved' ? ' is-saved' : (state === 'error' ? ' is-error' : ''));
        el.textContent = state ? strings[state] : '';
    };

    var save = function(item, action) {
        var textarea = item.querySelector('[data-region="target"]');
        if (action === 'save' && textarea.value === textarea.dataset.saved) {
            return;
        }
        setSaved(item, 'saving');
        var params = {action: action, strid: item.dataset.id};
        if (action === 'save') {
            params.target = textarea.value;
        }
        post(params).then(function(res) {
            textarea.dataset.saved = textarea.value;
            item.dataset.status = res.status;
            item.dataset.toolong = res.toolong ? '1' : '';
            item.classList.add('is-edited');
            var preview = item.querySelector('[data-region="preview"]');
            if (preview && typeof res.preview === 'string') {
                preview.innerHTML = res.preview;
            }
            showNotes(item, res.notes);
            updateCounts(res);
            setSaved(item, 'saved');
            return res;
        }).catch(function() {
            setSaved(item, 'error');
        });
    };

    // Formatted text in the list: shown as learners see it, and edited the same way.
    var initEdit = function(item, textarea, edit) {
        var preview = item.querySelector('[data-region="preview"]');
        var box = item.querySelector('[data-region="richedit"]');
        var cancel = item.querySelector('[data-action="canceledit"]');
        var open = null;
        var close = function() {
            open = null;
            box.hidden = true;
            box.innerHTML = '';
            preview.hidden = false;
            cancel.hidden = true;
            edit.textContent = '✎ ' + strings.edit;
            edit.focus();
        };
        edit.addEventListener('click', function() {
            if (open) {
                textarea.value = open.value();
                close();
                save(item, 'save');
                return;
            }
            RichEdit.open(box, textarea.value, true, 0).then(function(editor) {
                open = editor;
                preview.hidden = true;
                cancel.hidden = false;
                edit.textContent = '✓ ' + strings.done;
                return editor;
            }).catch(Notification.exception);
        });
        cancel.addEventListener('click', close);
    };

    var grow = function(textarea) {
        if (textarea.offsetParent === null) {
            return; // Hidden: it has no height to go by yet.
        }
        textarea.style.height = 'auto';
        textarea.style.height = (textarea.scrollHeight + 2) + 'px';
    };

    var setCollapsed = function(area, collapsed) {
        area.classList.toggle('is-collapsed', collapsed);
        area.querySelector('[data-action="toggle"]').setAttribute('aria-expanded', collapsed ? 'false' : 'true');
        if (!collapsed) {
            area.querySelectorAll('textarea:not([hidden])').forEach(grow);
        }
    };

    var applyFilter = function() {
        var q = (root.querySelector('[data-region="search"]').value || '').toLowerCase();
        var any = false;
        root.querySelectorAll('[data-region="area"]').forEach(function(area) {
            var areaVisible = false;
            var areaTitle = area.querySelector('h5').textContent.toLowerCase();
            area.querySelectorAll('[data-region="item"]').forEach(function(item) {
                var ok = filter === 'all' ||
                    (filter === 'check' && item.classList.contains('needs-check')) ||
                    (filter === 'edited' && item.classList.contains('is-edited'));
                if (ok && q) {
                    ok = areaTitle.indexOf(q) >= 0 || item.textContent.toLowerCase().indexOf(q) >= 0 ||
                        item.querySelector('textarea').value.toLowerCase().indexOf(q) >= 0;
                }
                item.hidden = !ok;
                areaVisible = areaVisible || ok;
            });
            area.querySelectorAll('[data-region="uigroup"]').forEach(function(group) {
                var some = group.querySelector('[data-region="item"]:not([hidden])');
                group.hidden = !some;
                if (some && (q || filter !== 'all')) {
                    group.open = true;
                }
            });
            area.hidden = !areaVisible;
            if (areaVisible && (q || filter !== 'all')) {
                setCollapsed(area, false);
            }
            any = any || areaVisible;
        });
        root.querySelector('[data-region="empty"]').hidden = any;
        root.querySelectorAll('[data-region="areas"] textarea').forEach(grow);
    };


    var setFilter = function(name) {
        filter = name;
        root.querySelectorAll('[data-filter]').forEach(function(b) {
            b.classList.toggle('active', b.dataset.filter === name);
        });
    };

    // Guided check: the texts that need a look, one after another.
    var queue = [];
    var pos = 0;
    var last = null;
    var editing = false;
    var busy = false;
    // The text that was just translated again: it stays until someone says whether it is good.
    var fresh = null;
    var skipped = 0;
    var editor = null;

    var el = function(region) {
        return root.querySelector('[data-region="' + region + '"]');
    };
    var btn = function(action) {
        return root.querySelector('[data-action="' + action + '"]');
    };
    var itemById = function(id) {
        return root.querySelector('[data-region="item"][data-id="' + id + '"]');
    };
    var notesOf = function(item) {
        return Array.prototype.map.call(item.querySelectorAll('.ct-note'), function(n) {
            return n.textContent.replace(/^⚠\s*/, '');
        });
    };
    var escape = function(text) {
        var d = document.createElement('div');
        d.textContent = text;
        return d.innerHTML.replace(/\n/g, '<br>');
    };
    var targetHtml = function(item) {
        var preview = item.querySelector('[data-region="preview"]');
        return preview ? preview.innerHTML : escape(item.querySelector('[data-region="target"]').value);
    };

    var sameAs = function(item) {
        var key = notesOf(item).join('|');
        return queue.slice(pos + 1).filter(function(id) {
            var other = itemById(id);
            return other && other.classList.contains('needs-check') && notesOf(other).join('|') === key;
        });
    };

    var renderFocus = function() {
        var total = queue.length;
        var done = queue.filter(function(id) {
            return id !== fresh && !itemById(id).classList.contains('needs-check');
        }).length;
        el('focusbar').style.width = (total ? Math.round(100 * done / total) : 100) + '%';
        btn('focusundo').hidden = !last;
        // Skip texts that were already handled in the list below.
        while (pos < queue.length && queue[pos] !== fresh && !itemById(queue[pos]).classList.contains('needs-check')) {
            pos++;
        }
        if (pos >= queue.length) {
            var open = queue.filter(function(id) {
                return itemById(id).classList.contains('needs-check');
            });
            editing = false;
            skipped = open.length;
            el('focusitem').hidden = true;
            el('focusdone').hidden = false;
            el('focusprogress').textContent = strings.title;
            el('focusdonetext').textContent = skipped === 1 ? strings.skipped1
                : (skipped ? strings.skipped.replace('{n}', skipped) : '✓ ' + strings.alldone);
            btn('focusskipped').hidden = !skipped;
            el('focusdone').focus();
            return;
        }
        el('focusitem').hidden = false;
        el('focusdone').hidden = true;
        var item = itemById(queue[pos]);
        el('focusprogress').textContent = strings.progress.replace('{n}', pos + 1).replace('{total}', total);
        el('focusarea').textContent = item.closest('[data-region="area"]').querySelector('h5').textContent;
        el('focusfield').textContent = item.querySelector('.ct-field').textContent;
        var isfresh = queue[pos] === fresh;
        var notes = notesOf(item);
        el('focuswhy').innerHTML = '';
        el('focuswhy').className = 'ct-focus-why alert py-2 mb-3 ' + (isfresh && !notes.length ? 'alert-success' : 'alert-warning');
        if (isfresh) {
            var news = document.createElement('div');
            news.className = 'fw-bold font-weight-bold';
            news.textContent = notes.length ? strings.freshbad : '✓ ' + strings.fresh;
            el('focuswhy').appendChild(news);
        }
        el('focusoklabel').textContent = isfresh ? strings.usethis : strings.keep;
        el('focusundolabel').textContent = isfresh ? strings.useold : strings.undo;
        notes.forEach(function(n) {
            var d = document.createElement('div');
            d.textContent = '⚠ ' + n;
            el('focuswhy').appendChild(d);
        });
        el('focussource').innerHTML = item.querySelector('.ct-source').innerHTML;
        // Line breaks count in plain text.
        el('focussource').classList.toggle('is-html', item.querySelector('.ct-source').classList.contains('is-html'));
        el('focustarget').innerHTML = targetHtml(item);
        setEditing(false);
        var same = sameAs(item);
        el('focussame').hidden = same.length === 0 || isfresh || item.dataset.toolong === '1';
        btn('focusshowsame').hidden = false;
        el('focussamelist').hidden = true;
        if (same.length) {
            btn('focusshowsame').textContent = strings.showsame.replace('{n}', same.length);
            btn('focusoksame').textContent = strings.oksame.replace('{n}', same.length);
            var ul = el('focussameitems');
            ul.innerHTML = '';
            same.forEach(function(id) {
                var other = itemById(id);
                var li = document.createElement('li');
                li.textContent = other.closest('[data-region="area"]').querySelector('h5').textContent + ' · ' +
                    other.querySelector('.ct-field').textContent + ': ' +
                    other.querySelector('[data-region="target"]').value.replace(/<[^>]*>/g, ' ').slice(0, 140);
                ul.appendChild(li);
            });
        }
    };

    var setEditing = function(on) {
        editing = on;
        var item = itemById(queue[pos]);
        el('focustarget').hidden = on;
        el('focusedit').hidden = !on;
        ['focussave', 'focuscancel'].forEach(function(name) {
            btn(name).hidden = !on;
        });
        ['focusedit', 'focusagain', 'focusskip'].forEach(function(name) {
            btn(name).hidden = on;
        });
        // A name that is too long cannot stay as it is.
        btn('focusok').hidden = on || item.dataset.toolong === '1';
        btn('focusundo').hidden = on || !last;
        editor = null;
        if (on) {
            RichEdit.open(el('focusedit'), item.querySelector('[data-region="target"]').value,
                !!item.querySelector('[data-region="preview"]'), parseInt(item.dataset.max, 10) || 0)
                .then(function(e) {
                    editor = e;
                    return e;
                }).catch(Notification.exception);
        }
    };

    // Applies a server answer to the text in the list below.
    var apply = function(item, res) {
        var textarea = item.querySelector('[data-region="target"]');
        if (typeof res.target === 'string') {
            textarea.value = res.target;
            textarea.dataset.saved = res.target;
        }
        item.dataset.status = res.status;
        item.dataset.toolong = res.toolong ? '1' : '';
        item.classList.toggle('is-edited', res.status === 'edited');
        var preview = item.querySelector('[data-region="preview"]');
        if (preview && typeof res.preview === 'string') {
            preview.innerHTML = res.preview;
        }
        showNotes(item, res.notes);
        updateCounts(res);
    };

    var act = function(action, extra) {
        if (busy || pos >= queue.length) {
            return Promise.resolve();
        }
        var id = queue[pos];
        var item = itemById(id);
        var before = {id: id, target: item.querySelector('[data-region="target"]').value, status: item.dataset.status};
        var params = Object.assign({action: action, strid: id}, extra || {});
        busy = true;
        root.querySelector('[data-region="focus"]').classList.add('is-busy');
        return post(params).then(function(res) {
            apply(item, res);
            if (action !== 'again') {
                last = before;
                fresh = null;
                // A name that is still too long needs another go.
                pos += res.toolong ? 0 : 1;
            } else {
                // Stay, so that the new translation can be seen. The way back leads to the text from before.
                last = fresh === id && last ? last : before;
                fresh = id;
            }
            renderFocus();
            return res;
        }).catch(showError).finally(function() {
            busy = false;
            root.querySelector('[data-region="focus"]').classList.remove('is-busy');
            el('focusagainlabel').textContent = strings.again;
        });
    };

    var undo = function() {
        if (!last || busy) {
            return;
        }
        var prev = last;
        last = null;
        fresh = null;
        post({action: 'undo', strid: prev.id, target: prev.target, status: prev.status}).then(function(res) {
            apply(itemById(prev.id), res);
            var i = queue.indexOf(prev.id);
            pos = i >= 0 ? i : pos;
            renderFocus();
            return res;
        }).catch(showError);
    };

    var okSame = function() {
        var ids = sameAs(itemById(queue[pos]));
        ids.unshift(queue[pos]);
        post({action: 'markok', strid: ids.join(',')}).then(function(res) {
            ids.forEach(function(id) {
                var item = itemById(id);
                item.dataset.status = 'edited';
                item.classList.add('is-edited');
                showNotes(item, []);
            });
            updateCounts(res);
            last = null;
            renderFocus();
            return res;
        }).catch(showError);
    };

    var showFocus = function(on) {
        var focus = root.querySelector('[data-region="focus"]');
        focus.hidden = !on;
        // One text at a time: the list and its tools are out of the way.
        root.classList.toggle('is-focusing', on);
        if (!on) {
            applyFilter();
        }
        btn('focusopen').hidden = on || root.querySelectorAll('[data-region="item"].needs-check').length === 0;
        if (on) {
            queue = Array.prototype.map.call(root.querySelectorAll('[data-region="item"].needs-check'), function(i) {
                return i.dataset.id;
            });
            pos = 0;
            last = null;
            fresh = null;
            renderFocus();
            focus.focus();
        }
    };

    var initFocus = function() {
        btn('focusok').addEventListener('click', function() {
            act('markok');
        });
        btn('focusedit').addEventListener('click', function() {
            setEditing(true);
        });
        btn('focussave').addEventListener('click', function() {
            if (editor) {
                act('save', {target: editor.value()});
            }
        });
        btn('focuscancel').addEventListener('click', function() {
            setEditing(false);
            btn('focusedit').focus();
        });
        btn('focusagain').addEventListener('click', function() {
            el('focusagainlabel').textContent = strings.againbusy;
            act('again');
        });
        btn('focusskip').addEventListener('click', function() {
            fresh = null;
            last = null;
            pos++;
            renderFocus();
        });
        btn('focusundo').addEventListener('click', undo);
        btn('focusclose').addEventListener('click', function() {
            // All texts, also those without a problem.
            setFilter('all');
            showFocus(false);
        });
        btn('focusopen').addEventListener('click', function() {
            showFocus(true);
        });
        btn('focusshowsame').addEventListener('click', function() {
            el('focussamelist').hidden = false;
            btn('focusshowsame').hidden = true;
            btn('focusoksame').focus();
        });
        btn('focusoksame').addEventListener('click', okSame);
        btn('focusskipped').addEventListener('click', function() {
            showFocus(true);
        });
        el('focusedit').addEventListener('keydown', function(e) {
            if (e.key === 'Enter' && (e.ctrlKey || e.metaKey)) {
                e.preventDefault();
                btn('focussave').click();
            } else if (e.key === 'Escape') {
                e.preventDefault();
                btn('focuscancel').click();
            }
        });
        document.addEventListener('keydown', function(e) {
            var focus = root.querySelector('[data-region="focus"]');
            if (focus.hidden || editing || e.ctrlKey || e.metaKey || e.altKey ||
                    /^(INPUT|TEXTAREA|SELECT)$/.test(document.activeElement.tagName) || document.querySelector('.modal.show')) {
                return;
            }
            var map = {g: 'focusok', e: 'focusedit', t: 'focusagain', z: 'focusundo', ArrowRight: 'focusskip'};
            var action = map[e.key.length === 1 ? e.key.toLowerCase() : e.key];
            if (action && !btn(action).hidden && !el('focusitem').hidden) {
                e.preventDefault();
                btn(action).click();
            }
        });
        showFocus(root.querySelectorAll('[data-region="item"].needs-check').length > 0);
    };

    return {
        init: function(id) {
            jobid = id;
            root = document.querySelector('[data-region="ct-review"]');
            var needed = {
                saving: {key: 'saving'},
                saved: {key: 'saved'},
                error: {key: 'savefailed'},
                edit: {key: 'edittranslation'},
                done: {key: 'donediting'},
                progress: {key: 'focus_progress', param: {n: '{n}', total: '{total}'}},
                title: {key: 'focus_title'},
                showsame: {key: 'focus_showsame', param: '{n}'},
                oksame: {key: 'focus_oksame', param: '{n}'},
                again: {key: 'focus_again'},
                againbusy: {key: 'focus_again_busy'},
                fresh: {key: 'focus_fresh'},
                freshbad: {key: 'focus_freshbad'},
                usethis: {key: 'focus_usethis'},
                keep: {key: 'focus_ok'},
                useold: {key: 'focus_useold'},
                undo: {key: 'focus_undo'},
                alldone: {key: 'focus_done'},
                skipped: {key: 'focus_skipped', param: '{n}'},
                skipped1: {key: 'focus_skipped1'}
            };
            var names = Object.keys(needed);
            Str.get_strings(names.map(function(name) {
                return Object.assign({component: 'local_plumglot'}, needed[name]);
            })).then(function(s) {
                names.forEach(function(name, i) {
                    strings[name] = s[i];
                });
                initFocus();
                return s;
            }).catch(Notification.exception);

            var active = root.querySelector('[data-filter].active');
            filter = active ? active.dataset.filter : 'all';

            root.querySelectorAll('[data-region="item"]').forEach(function(item) {
                var textarea = item.querySelector('[data-region="target"]');
                textarea.dataset.saved = textarea.value;
                var timer = null;
                textarea.addEventListener('input', function() {
                    clearTimeout(timer);
                    timer = setTimeout(function() {
                        save(item, 'save');
                    }, 1200);
                });
                textarea.addEventListener('blur', function() {
                    clearTimeout(timer);
                    save(item, 'save');
                });
                textarea.addEventListener('input', function() {
                    grow(textarea);
                });
                var edit = item.querySelector('[data-action="edit"]');
                if (edit) {
                    initEdit(item, textarea, edit);
                }
                item.querySelector('[data-action="markok"]').addEventListener('click', function() {
                    save(item, 'markok');
                });
            });

            root.querySelectorAll('[data-filter]').forEach(function(btn) {
                btn.addEventListener('click', function() {
                    setFilter(btn.dataset.filter);
                    applyFilter();
                });
            });
            root.querySelectorAll('[data-action="toggle"]').forEach(function(btn) {
                btn.addEventListener('click', function() {
                    var area = btn.closest('[data-region="area"]');
                    setCollapsed(area, !area.classList.contains('is-collapsed'));
                });
            });
            root.querySelectorAll('[data-region="area"]:not(.is-collapsed) textarea:not([hidden])').forEach(grow);
            root.querySelectorAll('[data-region="uigroup"]').forEach(function(group) {
                group.addEventListener('toggle', function() {
                    group.querySelectorAll('textarea:not([hidden])').forEach(grow);
                });
            });
            root.querySelector('[data-region="search"]').addEventListener('input', applyFilter);
            applyFilter();
            window.addEventListener('beforeunload', function(e) {
                if (editing || root.querySelector('[data-action="canceledit"]:not([hidden])')) {
                    e.preventDefault();
                }
            });
        }
    };
});
