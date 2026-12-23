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
 * Edits formatted text the way it looks: bold stays bold and links stay links, without HTML code in sight.
 *
 * What cannot be edited this way (pictures, videos, embedded content) is shown as a label and comes back unchanged.
 *
 * @module     local_plumglot/richedit
 * @copyright  2026 Plum Slate Studio
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
define(['core/str'], function(Str) {
    var KEEP = 'img, video, audio, iframe, object, embed, script, style, svg, math, form, input, textarea, select, button, canvas';
    var strings = null;

    var load = function() {
        strings = strings || Str.get_strings([
            {key: 'image', component: 'local_plumglot'},
            {key: 'media', component: 'local_plumglot'},
            {key: 'edit_bold', component: 'local_plumglot'},
            {key: 'edit_italic', component: 'local_plumglot'},
            {key: 'edit_code', component: 'local_plumglot'},
            {key: 'edit_length', component: 'local_plumglot', param: {n: '{n}', max: '{max}'}},
            {key: 'translation', component: 'local_plumglot'}
        ]);
        return strings;
    };

    // Reads HTML into a document of its own, where nothing is loaded and no script runs.
    var parse = function(html) {
        return new DOMParser().parseFromString('<body>' + html + '</body>', 'text/html').body;
    };

    var tags = function(html) {
        var list = html.toLowerCase().match(/<[a-z][a-z0-9]*/g) || [];
        return list.filter(function(t) {
            return t !== '<tbody';
        }).sort().join();
    };

    /**
     * Prepares HTML for editing.
     *
     * @param {String} raw
     * @param {Array} names labels for pictures and other media
     * @returns {Object} html to edit, and restore(element), which gives the HTML to store
     */
    var prepare = function(raw, names) {
        var body = parse(raw);
        var kept = [];
        var attributes = [];
        body.querySelectorAll(KEEP).forEach(function(node) {
            if (!body.contains(node)) {
                return; // Inside something that was already replaced.
            }
            var label = document.createElement('span');
            label.className = 'ct-img';
            label.setAttribute('contenteditable', 'false');
            label.dataset.ctKeep = kept.length;
            var name = node.getAttribute('alt') || node.getAttribute('title') || '';
            label.textContent = (node.tagName === 'IMG' ? names[0] : names[1]) + (name ? ': ' + name : '');
            kept.push(node.outerHTML);
            node.replaceWith(label);
        });
        body.querySelectorAll('*').forEach(function(node) {
            if (node.dataset.ctKeep !== undefined || !node.attributes.length) {
                return;
            }
            // All attributes are set aside, so that none of them can do anything on this page.
            var list = Array.prototype.map.call(node.attributes, function(a) {
                return [a.name, a.value];
            });
            list.forEach(function(a) {
                node.removeAttribute(a[0]);
            });
            node.dataset.ctAttr = attributes.length;
            attributes.push(list);
            if (node.tagName === 'A') {
                node.setAttribute('href', '#');
            }
        });
        return {
            html: body.innerHTML,
            restore: function(element) {
                var copy = parse(element.innerHTML);
                var seen = {};
                // Moodle's scripts give elements that were clicked an id.
                copy.querySelectorAll('[id^="yui_"]').forEach(function(node) {
                    node.removeAttribute('id');
                });
                copy.querySelectorAll('[data-ct-attr]').forEach(function(node) {
                    var i = node.dataset.ctAttr;
                    Array.prototype.slice.call(node.attributes).forEach(function(a) {
                        node.removeAttribute(a.name);
                    });
                    (attributes[i] || []).forEach(function(a) {
                        // A paragraph split in two must not have the same id twice.
                        if (a[0] !== 'id' || !seen[i]) {
                            node.setAttribute(a[0], a[1]);
                        }
                    });
                    seen[i] = true;
                });
                // Labels last and as text, so that what they stand for comes back exactly as it was.
                var labels = {};
                copy.querySelectorAll('[data-ct-keep]').forEach(function(node, n) {
                    var mark = 'ctkeep' + n + 'ctkeep';
                    labels[mark] = kept[node.dataset.ctKeep] || '';
                    node.replaceWith(mark);
                });
                var html = copy.innerHTML;
                Object.keys(labels).forEach(function(mark) {
                    html = html.split(mark).join(labels[mark]);
                });
                return html;
            }
        };
    };

    var tool = function(label, title, command, area) {
        var button = document.createElement('button');
        button.type = 'button';
        button.className = 'btn btn-sm btn-outline-secondary ct-tool';
        button.innerHTML = label;
        button.title = title;
        button.setAttribute('aria-label', title);
        // Without this, the button takes the selection away from the text.
        button.addEventListener('mousedown', function(e) {
            e.preventDefault();
        });
        button.addEventListener('click', function() {
            area.focus();
            document.execCommand('styleWithCSS', false, false);
            document.execCommand(command);
        });
        return button;
    };

    return {
        /**
         * Shows an editor.
         *
         * @param {HTMLElement} box empty element for the editor
         * @param {String} raw text or HTML to edit
         * @param {Boolean} ishtml
         * @param {Number} max most characters that fit; 0 for no limit
         * @returns {Promise} an object with value()
         */
        open: function(box, raw, ishtml, max) {
            return load().then(function(s) {
                box.innerHTML = '';
                box.hidden = false;
                var plain = function() {
                    var area = document.createElement('textarea');
                    area.className = 'form-control ct-target';
                    area.spellcheck = true;
                    area.setAttribute('aria-label', s[6]);
                    area.value = raw;
                    box.appendChild(area);
                    var grow = function() {
                        area.style.height = 'auto';
                        area.style.height = (area.scrollHeight + 2) + 'px';
                    };
                    area.addEventListener('input', grow);
                    if (max) {
                        var note = document.createElement('div');
                        note.className = 'small text-muted mt-1';
                        var count = function() {
                            var n = Array.from(area.value).length;
                            note.hidden = n < max * 0.8;
                            note.classList.toggle('ct-over', n > max);
                            note.textContent = s[5].replace('{n}', n).replace('{max}', max);
                        };
                        area.addEventListener('input', count);
                        box.appendChild(note);
                        count();
                    }
                    grow();
                    area.focus();
                    return {value: function() {
                        return area.value;
                    }};
                };
                var prepared = ishtml ? prepare(raw, [s[0], s[1]]) : null;
                if (prepared) {
                    // HTML that a browser reads differently from how it is written is safer to edit as code.
                    var test = document.createElement('div');
                    test.innerHTML = prepared.html;
                    if (tags(prepared.restore(test)) !== tags(raw)) {
                        prepared = null;
                    }
                }
                if (!prepared) {
                    return plain();
                }
                var area = document.createElement('div');
                area.className = 'form-control ct-rich';
                area.contentEditable = 'true';
                area.spellcheck = true;
                area.setAttribute('role', 'textbox');
                area.setAttribute('aria-multiline', 'true');
                area.setAttribute('aria-label', s[6]);
                area.innerHTML = prepared.html;
                var before = area.innerHTML;
                var bar = document.createElement('div');
                bar.className = 'ct-tools';
                bar.appendChild(tool('<b>B</b>', s[2], 'bold', area));
                bar.appendChild(tool('<i>I</i>', s[3], 'italic', area));
                var code = document.createElement('button');
                code.type = 'button';
                code.className = 'btn btn-sm btn-link text-muted';
                code.textContent = s[4];
                bar.appendChild(code);
                box.appendChild(bar);
                box.appendChild(area);
                document.execCommand('defaultParagraphSeparator', false, 'p');
                area.addEventListener('paste', function(e) {
                    // Pasted text comes without the formatting of where it was copied.
                    e.preventDefault();
                    document.execCommand('insertText', false, e.clipboardData.getData('text/plain'));
                });
                area.addEventListener('click', function(e) {
                    if (e.target.closest('a')) {
                        e.preventDefault();
                    }
                });
                var editor = {value: function() {
                    return area.innerHTML === before ? raw : prepared.restore(area);
                }};
                code.addEventListener('click', function() {
                    raw = editor.value();
                    box.innerHTML = '';
                    editor.value = plain().value;
                });
                area.focus();
                return editor;
            });
        }
    };
});
