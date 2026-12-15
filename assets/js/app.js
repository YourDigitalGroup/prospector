/* Prospector — progressive enhancement only. Every screen works without JS. */
(function () {
    'use strict';

    // ---- theme -----------------------------------------------------------
    var root = document.documentElement;
    var STORAGE_KEY = 'prospector-theme';

    function applyTheme(theme) {
        if (theme === 'light' || theme === 'dark') {
            root.setAttribute('data-theme', theme);
        } else {
            root.removeAttribute('data-theme');
        }
    }

    try {
        applyTheme(localStorage.getItem(STORAGE_KEY));
    } catch (e) { /* private mode */ }

    document.addEventListener('click', function (event) {
        var toggle = event.target.closest('[data-theme-toggle]');
        if (!toggle) return;

        var current = root.getAttribute('data-theme');
        if (!current) {
            current = window.matchMedia('(prefers-color-scheme: light)').matches ? 'light' : 'dark';
        }
        var next = current === 'dark' ? 'light' : 'dark';

        applyTheme(next);
        try { localStorage.setItem(STORAGE_KEY, next); } catch (e) { /* ignore */ }
    });

    // ---- sidebar on small screens ---------------------------------------
    document.addEventListener('click', function (event) {
        var button = event.target.closest('[data-sidebar-toggle]');
        if (!button) return;

        var sidebar = document.querySelector('.sidebar');
        if (!sidebar) return;

        var collapsed = sidebar.getAttribute('data-collapsed') === 'true';
        sidebar.setAttribute('data-collapsed', collapsed ? 'false' : 'true');
        button.setAttribute('aria-expanded', collapsed ? 'true' : 'false');
    });

    // ---- bulk selection --------------------------------------------------
    var bulkForm = document.querySelector('[data-bulk-form]');
    if (bulkForm) {
        // Two of these now: the one in the table header, and the one that
        // replaces it on a phone where the header row is hidden. They have to
        // move together or ticking one leaves the other saying otherwise.
        var masters = Array.prototype.slice.call(bulkForm.querySelectorAll('[data-check-all]'));
        var master = masters[0] || null;
        var boxes = Array.prototype.slice.call(bulkForm.querySelectorAll('[data-check-row]'));
        var bar = bulkForm.querySelector('[data-bulk-bar]');
        var countEl = bulkForm.querySelector('[data-bulk-count]');

        function refresh() {
            var selected = boxes.filter(function (b) { return b.checked; });

            if (bar) bar.classList.toggle('hidden', selected.length === 0);
            if (countEl) {
                countEl.textContent = selected.length + (selected.length === 1 ? ' lead' : ' leads') + ' selected';
            }
            masters.forEach(function (box) {
                box.checked = selected.length > 0 && selected.length === boxes.length;
                box.indeterminate = selected.length > 0 && selected.length < boxes.length;
            });
        }

        masters.forEach(function (control) {
            control.addEventListener('change', function () {
                boxes.forEach(function (box) { box.checked = control.checked; });
                refresh();
            });
        });

        boxes.forEach(function (box) { box.addEventListener('change', refresh); });
        refresh();

        // Deleting confirms; the rest do not. Marking six leads "contacted"
        // being a two-step job is how people learn to click through warnings
        // without reading them. The dialog itself is set up further down —
        // window.confirm used to do this, and could not be styled, read as a
        // browser malfunction on a phone, and was easy to dismiss by reflex.
    }

    // ---- auto-submit filters --------------------------------------------
    document.querySelectorAll('[data-autosubmit]').forEach(function (field) {
        field.addEventListener('change', function () {
            var form = field.form;
            if (form) form.submit();
        });
    });

    // ---- confirmations ---------------------------------------------------
    document.addEventListener('submit', function (event) {
        var form = event.target;
        if (!(form instanceof HTMLFormElement)) return;

        var message = form.getAttribute('data-confirm');
        if (message && !window.confirm(message)) {
            event.preventDefault();
            return;
        }

        // Long-running submits: show progress so nobody double-clicks a batch.
        // data-busy is read off the button first so one form can have a slow
        // action and a fast one side by side.
        var pressed = event.submitter;
        var busyLabel = (pressed && pressed.getAttribute('data-busy')) || form.getAttribute('data-busy');
        if (busyLabel) {
            // A disabled control is not submitted, so disabling the button that
            // was just pressed drops its name and value from the payload. Forms
            // that decide what to do by which button was clicked would then
            // silently take the default branch — which is how "draft one email"
            // became "draft all six". Carry the value in a hidden field first.
            var submitter = pressed;
            if (submitter && submitter.name && !form.querySelector('[data-carried]')) {
                var carry = document.createElement('input');
                carry.type = 'hidden';
                carry.name = submitter.name;
                carry.value = submitter.value;
                carry.setAttribute('data-carried', '');
                form.appendChild(carry);
            }

            // Disable the button that was actually pressed, not the first one in
            // the form — otherwise a second button stays live and clickable.
            var button = submitter || form.querySelector('[type="submit"]');
            if (button) {
                button.disabled = true;
                button.dataset.originalText = button.textContent;
                button.textContent = busyLabel;
            }
        }
    });

    // ---- copy to clipboard ----------------------------------------------
    document.addEventListener('click', function (event) {
        var trigger = event.target.closest('[data-copy]');
        if (!trigger) return;

        event.preventDefault();
        var value = trigger.getAttribute('data-copy');
        if (!value || !navigator.clipboard) return;

        navigator.clipboard.writeText(value).then(function () {
            var original = trigger.getAttribute('title') || '';
            trigger.setAttribute('title', 'Copied');
            trigger.classList.add('is-copied');
            setTimeout(function () {
                trigger.setAttribute('title', original);
                trigger.classList.remove('is-copied');
            }, 1400);
        }).catch(function () { /* clipboard blocked */ });
    });

    // ---- reload a page that is waiting on a running batch ---------------
    var waiting = document.querySelector('[data-poll-seconds]');
    if (waiting) {
        var seconds = parseInt(waiting.getAttribute('data-poll-seconds'), 10);
        if (seconds > 0) {
            setTimeout(function () { window.location.reload(); }, seconds * 1000);
        }
    }

    // ---- pipeline board: drag a card to another stage -------------------
    // The card moves in the DOM first and is put back if GoHighLevel refuses,
    // so a normal move feels instant and a failed one is obvious.
    var board = document.querySelector('[data-board]');
    if (board) {
        var dragging = null;
        var origin = null;

        var recount = function () {
            board.querySelectorAll('.board-col').forEach(function (col) {
                var badge = col.querySelector('[data-count]');
                if (badge) badge.textContent = col.querySelectorAll('.board-card').length;
            });
        };

        board.addEventListener('dragstart', function (event) {
            var card = event.target.closest('.board-card');
            if (!card) return;
            dragging = card;
            origin = card.parentElement;
            card.classList.add('is-dragging');
            // Firefox will not start a drag without data on the transfer.
            if (event.dataTransfer) {
                event.dataTransfer.effectAllowed = 'move';
                event.dataTransfer.setData('text/plain', card.getAttribute('data-card') || '');
            }
        });

        board.addEventListener('dragend', function () {
            if (dragging) dragging.classList.remove('is-dragging');
            board.querySelectorAll('[data-drop]').forEach(function (d) { d.classList.remove('is-over'); });
            dragging = null;
        });

        board.addEventListener('dragover', function (event) {
            var drop = event.target.closest('[data-drop]');
            if (!drop || !dragging) return;
            event.preventDefault();
            drop.classList.add('is-over');
        });

        board.addEventListener('dragleave', function (event) {
            var drop = event.target.closest('[data-drop]');
            if (drop && !drop.contains(event.relatedTarget)) drop.classList.remove('is-over');
        });

        board.addEventListener('drop', function (event) {
            var drop = event.target.closest('[data-drop]');
            if (!drop || !dragging) return;
            event.preventDefault();
            drop.classList.remove('is-over');

            var card = dragging;
            var from = origin;
            var column = drop.closest('.board-col');
            if (!column || from === drop) return;

            drop.appendChild(card);
            card.classList.add('is-saving');
            recount();

            var body = new URLSearchParams();
            body.set('csrf', board.getAttribute('data-csrf') || '');
            body.set('opportunity_id', card.getAttribute('data-card') || '');
            body.set('pipeline_id', board.getAttribute('data-pipeline') || '');
            body.set('stage_id', column.getAttribute('data-stage') || '');

            fetch(board.getAttribute('data-endpoint'), {
                method: 'POST',
                headers: {
                    'Content-Type': 'application/x-www-form-urlencoded',
                    'X-Requested-With': 'XMLHttpRequest',
                    'Accept': 'application/json'
                },
                body: body.toString(),
                credentials: 'same-origin'
            }).then(function (response) {
                return response.json().catch(function () { return { ok: false, message: 'Unexpected reply.' }; });
            }).then(function (result) {
                card.classList.remove('is-saving');
                if (result && result.ok) return;
                if (from) from.appendChild(card);
                recount();
                window.alert((result && result.message) || 'GoHighLevel would not move that deal.');
            }).catch(function () {
                card.classList.remove('is-saving');
                if (from) from.appendChild(card);
                recount();
                window.alert('Could not reach the server. The card was put back.');
            });
        });
    }

    // ---- sending to a real prospect needs an explicit confirmation ------
    var sendForm = document.querySelector('[data-send-form]');
    if (sendForm) {
        var typeSelect = sendForm.querySelector('[data-send-type]');
        var subjectField = sendForm.querySelector('[data-subject-field]');

        var syncType = function () {
            if (!typeSelect || !subjectField) return;
            subjectField.style.display = typeSelect.value === 'Email' ? '' : 'none';
        };

        if (typeSelect) typeSelect.addEventListener('change', syncType);
        syncType();

        sendForm.addEventListener('submit', function (event) {
            var confirmField = sendForm.querySelector('[data-confirm]');
            var bodyField = sendForm.querySelector('[name="body"]');
            var kind = typeSelect && typeSelect.value === 'Email' ? 'email' : 'text message';

            if (!bodyField || bodyField.value.trim() === '') {
                event.preventDefault();
                window.alert('Write the message first.');
                return;
            }

            if (!window.confirm('Send this ' + kind + ' to the contact now? It goes out immediately.')) {
                event.preventDefault();
                return;
            }

            if (confirmField) confirmField.value = '1';
        });
    }

    // ---- tables become cards on a phone ---------------------------------
    // Below 720px a nine-column table is unreadable: it either scrolls
    // sideways or wraps company names one word per line. The stylesheet
    // restacks each row as a card, and a card needs its own labels because the
    // header row is gone.
    //
    // Copied from the <th> at load rather than written into each <td> by hand,
    // for two reasons. Every table in the app gets it without touching sixteen
    // templates, and a column that only some people see — the admin-only Owner
    // column on the leads list — cannot fall out of step with its label, which
    // is exactly what a hand-written data-label would eventually do.
    document.querySelectorAll('table.data').forEach(function (table) {
        var headers = Array.prototype.slice.call(table.querySelectorAll('thead th'))
            .map(function (th) { return th.textContent.trim(); });

        if (!headers.length) return;

        table.querySelectorAll('tbody tr').forEach(function (row) {
            Array.prototype.slice.call(row.children).forEach(function (cell, index) {
                var label = headers[index];
                // A blank header means the column is a control rather than a
                // fact — the select-all checkbox — and labelling it would read
                // as a field name that is not one.
                if (label) cell.setAttribute('data-label', label);
            });

            // A table cell that has nothing to say still has to hold the column
            // open, which is why so many of them print an em dash. A card has
            // no column to hold open, so the dash becomes a caption with a
            // shrug under it. Mark those so the stylesheet can drop them on a
            // phone; the desktop table keeps its dashes.
            row.querySelectorAll('td, .cell-sub').forEach(function (el) {
                // Text only. A cell holding a checkbox has no text either, and
                // marking that one blank hides it — which quietly removes bulk
                // selection on every phone.
                if (el.querySelector('input, button, a, select, textarea, svg, img')) return;

                var text = (el.textContent || '').replace(/[\s—–-]/g, '');
                if (text === '') el.setAttribute('data-blank', '');
            });
        });
    });

    // ---- the filter panel folds away on a phone -------------------------
    // Eight filters stacked two-up fill a phone screen before a single lead is
    // visible. Shut by default at that size, and the button says how many are
    // actually narrowing the list so a forgotten filter is not invisible.
    document.addEventListener('click', function (event) {
        var button = event.target.closest('[data-filters-toggle]');
        if (!button) return;

        var panel = document.querySelector('.filters.collapsible');
        if (!panel) return;

        var open = panel.classList.toggle('is-open');
        button.setAttribute('aria-expanded', open ? 'true' : 'false');
    });

    // ---- dialogs ---------------------------------------------------------
    // The compose sheets. Real <dialog> markup that is already on the page, so
    // with no JavaScript the button is a link to #compose and the form still
    // works — it just sits inline instead of over the page.
    document.addEventListener('click', function (event) {
        var opener = event.target.closest('[data-open-dialog]');

        if (opener) {
            var dialog = document.getElementById(opener.getAttribute('data-open-dialog'));
            if (!dialog || typeof dialog.showModal !== 'function') return;

            event.preventDefault();
            dialog.showModal();

            // Straight into the message: the addresses and the subject are
            // usually already right, and a cursor in the first field would mean
            // tabbing past three of them every time. The composer is a
            // contenteditable, not a textarea — looking only for the latter is
            // how this quietly stopped focusing anything.
            var body = dialog.querySelector('[data-composer], textarea');
            if (body) body.focus();
            return;
        }

        var closer = event.target.closest('[data-close-dialog]');
        if (closer) {
            var open = closer.closest('dialog');
            if (open) open.close();
            return;
        }

        // Clicking the backdrop closes it. The dialog element itself fills the
        // whole viewport, so a click that landed on it rather than on anything
        // inside it was a click outside the sheet.
        if (event.target.tagName === 'DIALOG') event.target.close();
    });

    // ---- the message composer -------------------------------------------
    // A contenteditable box with a formatting toolbar. The box is not the field
    // that posts: its HTML is copied into a hidden input on submit, so the form
    // has one obvious value and still works if any of this fails to run.
    //
    // Everything that comes back is rebuilt against an allow-list in
    // Support\RichText before it is stored or sent. None of this is a security
    // boundary; it is a typing aid.
    document.querySelectorAll('[data-composer]').forEach(function (editor) {
        var id = editor.getAttribute('data-composer');
        var field = document.querySelector('[data-composer-value="' + id + '"]');
        var form = editor.closest('form');
        if (!field || !form) return;

        function sync() {
            // A box the browser considers empty still holds a stray <br>, which
            // would post as a message with something in it.
            var html = editor.innerHTML.trim();
            field.value = /^(<br\s*\/?>)*$/i.test(html) ? '' : html;
            editor.classList.toggle('has-content', field.value !== '');
        }

        editor.addEventListener('input', sync);
        editor.addEventListener('blur', sync);
        form.addEventListener('submit', sync);

        // The placeholder is CSS on :empty, which a stray <br> defeats.
        editor.addEventListener('keyup', function () {
            if (/^(<br\s*\/?>)*$/i.test(editor.innerHTML.trim())) editor.innerHTML = '';
        });

        sync();
    });

    function activeComposer(el) {
        var scope = el.closest('.sheet-body') || el.closest('form') || document;
        return scope.querySelector('[data-composer]');
    }

    document.addEventListener('click', function (event) {
        var tool = event.target.closest('.tool[data-format]');
        if (!tool) return;

        event.preventDefault();
        var editor = activeComposer(tool);
        if (!editor) return;

        editor.focus();
        var command = tool.getAttribute('data-format');

        if (command === 'createLink') {
            var url = window.prompt('Link to where?', 'https://');
            if (!url || !/^https?:\/\/|^mailto:/i.test(url)) return;
            document.execCommand('createLink', false, url);
            return;
        }

        document.execCommand(command, false, null);
    });

    document.addEventListener('change', function (event) {
        var size = event.target.closest('.tool-size');
        if (!size || !size.value) return;

        var editor = activeComposer(size);
        if (!editor) return;

        editor.focus();
        document.execCommand('fontSize', false, size.value);
    });

    // ---- merge variables -------------------------------------------------
    // Dropped in at the cursor, or on the end if the box was never focused.
    document.addEventListener('change', function (event) {
        var picker = event.target.closest('[data-merge-for]');
        if (!picker || !picker.value) return;

        var editor = document.querySelector('[data-composer="' + picker.getAttribute('data-merge-for') + '"]');
        if (editor) {
            editor.focus();
            if (!document.execCommand('insertText', false, picker.value)) {
                editor.appendChild(document.createTextNode(picker.value));
            }
            editor.dispatchEvent(new Event('input'));
        }

        picker.value = '';
    });

    // ---- attachments -----------------------------------------------------
    // Uploaded as they are picked rather than with the message, so a 10MB file
    // does not ride along with every failed send, and so the draft survives.
    document.addEventListener('change', function (event) {
        var input = event.target.closest('[data-attach-input]');
        if (!input || !input.files || !input.files.length) return;

        var id = input.getAttribute('data-attach-input');
        var list = document.querySelector('[data-attach-list="' + id + '"]');
        var form = input.closest('form');
        if (!list || !form) return;

        var csrf = form.querySelector('[name="csrf"]');
        var files = Array.prototype.slice.call(input.files);
        input.value = '';

        files.forEach(function (file) {
            var row = document.createElement('li');
            row.className = 'attach-row is-uploading';
            row.textContent = file.name + ' — uploading…';
            list.appendChild(row);

            var payload = new FormData();
            payload.append('file', file);
            payload.append('csrf', csrf ? csrf.value : '');

            fetch(document.body.getAttribute('data-attach-endpoint') || 'attachments', {
                method: 'POST',
                body: payload,
                credentials: 'same-origin',
                headers: { 'X-Requested-With': 'XMLHttpRequest' }
            }).then(function (response) {
                return response.json().catch(function () {
                    return { ok: false, message: 'The server did not answer with JSON.' };
                });
            }).then(function (result) {
                row.classList.remove('is-uploading');

                if (!result || !result.ok) {
                    row.classList.add('is-failed');
                    row.textContent = file.name + ' — ' + ((result && result.message) || 'upload failed');
                    return;
                }

                row.textContent = '';

                var name = document.createElement('span');
                name.textContent = result.name;
                row.appendChild(name);

                var value = document.createElement('input');
                value.type = 'hidden';
                value.name = 'attachments[]';
                value.value = result.path;
                row.appendChild(value);

                var remove = document.createElement('button');
                remove.type = 'button';
                remove.className = 'linkish';
                remove.textContent = 'Remove';
                remove.addEventListener('click', function () { row.remove(); });
                row.appendChild(remove);
            }).catch(function () {
                row.classList.remove('is-uploading');
                row.classList.add('is-failed');
                row.textContent = file.name + ' — upload failed';
            });
        });
    });

    document.addEventListener('click', function (event) {
        var remove = event.target.closest('[data-attach-remove]');
        if (remove) remove.closest('.attach-row').remove();
    });

    // ---- pictures in the body ---------------------------------------------
    // From the toolbar's picture button, dropped onto the message, or pasted.
    // Each one is uploaded straight away and comes back as an address on this
    // site; the server re-encodes it and RichText keeps only pictures hosted
    // here, so a pasted data: image never reaches an inbox (no mail client
    // would draw it anyway). While it uploads, a faded copy holds its place.
    function csrfFor(el) {
        var form = el.closest('form');
        var field = (form && form.querySelector('[name="csrf"]')) || document.querySelector('[name="csrf"]');
        return field ? field.value : '';
    }

    function uploadPicture(editor, payload, placeholder) {
        payload.append('csrf', csrfFor(editor));
        placeholder.classList.add('is-uploading');

        return fetch(document.body.getAttribute('data-image-endpoint') || 'attachments/image', {
            method: 'POST',
            body: payload,
            credentials: 'same-origin',
            headers: { 'X-Requested-With': 'XMLHttpRequest', 'Accept': 'application/json' }
        }).then(function (response) {
            return response.json().catch(function () { return { ok: false, message: 'The server did not answer.' }; });
        }).then(function (result) {
            if (!result || !result.ok) {
                placeholder.remove();
                window.alert((result && result.message) || 'That picture could not be added.');
            } else {
                placeholder.src = result.url;
                placeholder.classList.remove('is-uploading');
                placeholder.removeAttribute('data-pending');
                var shown = Math.min(result.width || 600, 600);
                placeholder.setAttribute('width', String(shown));
                placeholder.style.maxWidth = '100%';
                // On its own line: a picture tucked onto the end of a sentence
                // reads as a mistake in most mail clients.
                placeholder.style.display = 'block';
                placeholder.alt = placeholder.alt || '';
            }
            editor.dispatchEvent(new Event('input'));
        }).catch(function () {
            placeholder.remove();
            editor.dispatchEvent(new Event('input'));
            window.alert('Could not reach Prospector to add that picture.');
        });
    }

    function placeAt(editor, img, range) {
        editor.focus();
        var selection = window.getSelection();
        if (range) {
            selection.removeAllRanges();
            selection.addRange(range);
        }
        var current = selection.rangeCount ? selection.getRangeAt(0) : null;
        if (current && editor.contains(current.commonAncestorContainer)) {
            current.deleteContents();
            current.insertNode(img);
            current.setStartAfter(img);
            current.collapse(true);
            selection.removeAllRanges();
            selection.addRange(current);
        } else {
            editor.appendChild(img);
        }
    }

    function addPictureFile(editor, file, range) {
        if (!/^image\/(png|jpe?g|gif|webp)$/i.test(file.type)) return false;
        var img = document.createElement('img');
        img.setAttribute('data-pending', '');
        img.alt = '';
        img.src = URL.createObjectURL(file);
        placeAt(editor, img, range);
        var payload = new FormData();
        payload.append('file', file);
        uploadPicture(editor, payload, img);
        return true;
    }

    var pickingFor = null;
    var pickingRange = null;

    document.addEventListener('mousedown', function (event) {
        // Remember where the cursor was before the button takes focus.
        if (!event.target.closest('[data-insert-image]')) return;
        var editor = activeComposer(event.target);
        var selection = window.getSelection();
        pickingRange = (editor && selection.rangeCount && editor.contains(selection.getRangeAt(0).commonAncestorContainer))
            ? selection.getRangeAt(0).cloneRange() : null;
    });

    document.addEventListener('click', function (event) {
        var button = event.target.closest('[data-insert-image]');
        if (!button) return;
        event.preventDefault();
        pickingFor = activeComposer(button);
        var input = button.parentNode.querySelector('[data-image-input]');
        if (pickingFor && input) input.click();
    });

    document.addEventListener('change', function (event) {
        var input = event.target.closest('[data-image-input]');
        if (!input || !input.files || !input.files.length || !pickingFor) return;
        Array.prototype.slice.call(input.files).forEach(function (file) {
            addPictureFile(pickingFor, file, pickingRange);
        });
        input.value = '';
    });

    document.addEventListener('paste', function (event) {
        var editor = event.target.closest && event.target.closest('[data-composer]');
        if (!editor || !event.clipboardData) return;

        var files = Array.prototype.slice.call(event.clipboardData.items || [])
            .filter(function (item) { return item.kind === 'file' && /^image\//.test(item.type); })
            .map(function (item) { return item.getAsFile(); })
            .filter(Boolean);

        if (files.length) {
            event.preventDefault();
            files.forEach(function (file) { addPictureFile(editor, file, null); });
            return;
        }

        // Pasted HTML can carry pictures from somewhere else, which would be
        // dropped on save. Inline data: pictures (what some apps put on the
        // clipboard) are uploaded instead; anything else is left for the
        // server to remove, and the sync below warns about it.
        window.setTimeout(function () {
            editor.querySelectorAll('img:not([data-pending])').forEach(function (img) {
                var src = img.getAttribute('src') || '';
                if (/^data:image\//i.test(src)) {
                    var payload = new FormData();
                    payload.append('data', src);
                    img.setAttribute('data-pending', '');
                    uploadPicture(editor, payload, img);
                }
            });
            editor.dispatchEvent(new Event('input'));
        }, 0);
    });

    document.addEventListener('dragover', function (event) {
        if (event.target.closest && event.target.closest('[data-composer]')) event.preventDefault();
    });

    document.addEventListener('drop', function (event) {
        var editor = event.target.closest && event.target.closest('[data-composer]');
        if (!editor || !event.dataTransfer || !event.dataTransfer.files.length) return;
        event.preventDefault();
        var range = document.caretRangeFromPoint ? document.caretRangeFromPoint(event.clientX, event.clientY) : null;
        Array.prototype.slice.call(event.dataTransfer.files).forEach(function (file) {
            addPictureFile(editor, file, range);
        });
    });

    // A message cannot go while a picture is still on its way up: it would be
    // saved without it.
    document.addEventListener('submit', function (event) {
        var form = event.target;
        if (!(form instanceof HTMLFormElement)) return;
        if (form.querySelector('[data-composer] img[data-pending]')) {
            event.preventDefault();
            event.stopImmediatePropagation();
            window.alert('A picture is still uploading. Give it a second and try again.');
        }
    }, true);

    // ---- finding the business on Google (new lead) -------------------------
    // Search, show the listings, and fill the blanks on the form from the one
    // picked. Only empty fields are filled: anything already typed was typed
    // on purpose. The listing rides along in hidden gbp[...] inputs.
    document.querySelectorAll('[data-gbp]').forEach(function (card) {
        var q = card.querySelector('[data-gbp-q]');
        var near = card.querySelector('[data-gbp-near]');
        var find = card.querySelector('[data-gbp-find]');
        var status = card.querySelector('[data-gbp-status]');
        var results = card.querySelector('[data-gbp-results]');
        var picked = card.querySelector('[data-gbp-picked]');
        var form = card.closest('form');
        if (!q || !find || !form) return;

        var company = form.querySelector('#f-company');
        var state = form.querySelector('#f-state');
        var market = form.querySelector('#f-market');

        // Start the search box from what was already typed, either way round.
        q.addEventListener('focus', function () {
            if (!q.value && company && company.value) q.value = company.value;
        });
        if (company) {
            company.addEventListener('blur', function () {
                if (!q.value && company.value) q.value = company.value;
            });
        }

        [q, near].forEach(function (input) {
            if (!input) return;
            input.addEventListener('keydown', function (event) {
                if (event.key === 'Enter') { event.preventDefault(); search(); }
            });
        });
        find.addEventListener('click', search);

        function setField(selector, value, overwrite) {
            var el = form.querySelector(selector);
            if (!el || !value) return false;
            if (el.value && !overwrite) return false;
            el.value = value;
            el.classList.add('is-filled');
            window.setTimeout(function () { el.classList.remove('is-filled'); }, 1600);
            return true;
        }

        function hidden(key, value) {
            var el = card.querySelector('[data-gbp-field="' + key + '"]');
            if (el) el.value = value == null ? '' : String(value);
        }

        function choose(c) {
            setField('#f-company', c.name, false);
            setField('#f-website', c.website, false);
            setField('#f-phone', c.phone, false);
            setField('#f-market', c.city, false);
            setField('#f-state', c.state, false);
            setField('#f-vertical', c.category, false);
            ['name', 'place_id', 'maps_url', 'category', 'rating', 'reviews', 'address'].forEach(function (k) {
                hidden(k, c[k]);
            });
            picked.hidden = false;
            picked.querySelector('[data-gbp-picked-name]').textContent = c.name;
            results.innerHTML = '';
            status.textContent = 'Filled in what was blank. Check it over, then save.';
        }

        var unlink = card.querySelector('[data-gbp-unlink]');
        if (unlink) {
            unlink.addEventListener('click', function () {
                ['name', 'place_id', 'maps_url', 'category', 'rating', 'reviews', 'address'].forEach(function (k) { hidden(k, ''); });
                picked.hidden = true;
                status.textContent = 'Unlinked. The details already filled in stay; edit them as you like.';
            });
        }

        function el(tag, cls, text) {
            var node = document.createElement(tag);
            if (cls) node.className = cls;
            if (text != null) node.textContent = text;
            return node;
        }

        function search() {
            var term = (q.value || (company && company.value) || '').trim();
            if (term.length < 2) { status.textContent = 'Type the business name first.'; q.focus(); return; }
            q.value = term;

            var place = near && near.value.trim()
                ? near.value.trim()
                : [market && market.value, state && state.value].filter(Boolean).join(' ');

            find.disabled = true;
            results.innerHTML = '';
            status.textContent = 'Looking…';
            card.classList.add('is-searching');

            var url = card.getAttribute('data-endpoint') + '?' + new URLSearchParams({ q: term, near: place }).toString();
            fetch(url, { credentials: 'same-origin', headers: { 'Accept': 'application/json', 'X-Requested-With': 'XMLHttpRequest' } })
                .then(function (r) { return r.json().catch(function () { return { ok: false, message: 'The server did not answer.' }; }); })
                .then(function (reply) {
                    find.disabled = false;
                    card.classList.remove('is-searching');
                    if (!reply.ok) { status.textContent = reply.message || 'That search did not work.'; return; }
                    var list = reply.candidates || [];
                    status.textContent = list.length
                        ? (list.length === 1 ? 'One listing. Is this it?' : list.length + ' listings. Pick the right one.')
                        : (reply.message || 'Nothing found.');

                    list.forEach(function (c) {
                        var li = el('li', 'gbp-result');
                        var main = el('div', 'gbp-result-main');
                        var title = el('div', 'gbp-result-name', c.name);
                        if (c.closed) title.appendChild(el('span', 'badge badge-not_interested', 'Closed'));
                        main.appendChild(title);
                        if (c.address) main.appendChild(el('div', 'gbp-result-line', c.address));
                        var meta = [];
                        if (c.category) meta.push(c.category);
                        if (c.rating) meta.push('★ ' + c.rating + (c.reviews ? ' (' + c.reviews + ')' : ''));
                        if (c.phone) meta.push(c.phone);
                        if (meta.length) main.appendChild(el('div', 'gbp-result-meta', meta.join(' · ')));
                        if (c.website) main.appendChild(el('div', 'gbp-result-meta', c.website.replace(/^https?:\/\/(www\.)?/, '').replace(/\/$/, '')));
                        li.appendChild(main);

                        var actions = el('div', 'gbp-result-actions');
                        var use = el('button', 'btn btn-sm btn-primary', 'This one');
                        use.type = 'button';
                        use.addEventListener('click', function () { choose(c); });
                        actions.appendChild(use);
                        if (c.maps_url) {
                            var view = el('a', 'small', 'View on Maps');
                            view.href = c.maps_url;
                            view.target = '_blank';
                            view.rel = 'noopener noreferrer';
                            actions.appendChild(view);
                        }
                        li.appendChild(actions);
                        results.appendChild(li);
                    });
                })
                .catch(function () {
                    find.disabled = false;
                    card.classList.remove('is-searching');
                    status.textContent = 'Could not reach Prospector. Check your connection and try again.';
                });
        }
    });

    // ---- a template in the one-off Send email dialog -------------------------
    // Fills the subject, the message and the attachments from the template
    // picked. Asks first if something has already been typed.
    document.addEventListener('change', function (event) {
        var select = event.target.closest('[data-fill-template]');
        if (!select || !select.value) return;
        var id = select.getAttribute('data-fill-template');
        var data = document.querySelector('[data-templates-for="' + id + '"]');
        var editor = document.querySelector('[data-composer="' + id + '"]');
        var form = select.closest('form');
        if (!data || !editor || !form) return;

        var list = [];
        try { list = JSON.parse(data.textContent || '[]'); } catch (e) { return; }
        var picked = list.filter(function (t) { return String(t.id) === select.value; })[0];
        if (!picked) return;

        var subject = form.querySelector('[name="subject"]');
        var typed = editor.textContent.trim() !== '' || (subject && subject.value.trim() !== '');
        if (typed && !window.confirm('Replace what you have written with "' + picked.name + '"?')) {
            select.value = '';
            return;
        }

        if (subject) subject.value = picked.subject || '';
        editor.innerHTML = picked.body || '';
        editor.dispatchEvent(new Event('input'));

        var attachList = form.querySelector('[data-attach-list="' + id + '"]');
        if (attachList) {
            attachList.innerHTML = '';
            (picked.attachments || []).forEach(function (file) {
                var row = document.createElement('li');
                row.className = 'attach-row';
                var name = document.createElement('span');
                name.textContent = file.name;
                var value = document.createElement('input');
                value.type = 'hidden';
                value.name = 'attachments[]';
                value.value = file.path;
                var remove = document.createElement('button');
                remove.type = 'button';
                remove.className = 'linkish';
                remove.setAttribute('data-attach-remove', '');
                remove.textContent = 'Remove';
                row.appendChild(name);
                row.appendChild(value);
                row.appendChild(remove);
                attachList.appendChild(row);
            });
        }
    });

    // ---- paging through the email preview -----------------------------------
    // Left and right arrows step through the recipients, unless someone is
    // typing (the test-address box sits on the same page).
    document.addEventListener('keydown', function (event) {
        if (event.altKey || event.ctrlKey || event.metaKey || event.shiftKey) return;
        if (event.key !== 'ArrowLeft' && event.key !== 'ArrowRight') return;
        var t = event.target;
        if (t && (t.isContentEditable || /^(INPUT|TEXTAREA|SELECT)$/.test(t.tagName))) return;
        var link = document.querySelector(event.key === 'ArrowLeft' ? '[data-key-prev]' : '[data-key-next]');
        if (link) {
            event.preventDefault();
            window.location.href = link.href;
        }
    });

    // ---- the bulk composer picks up whatever is ticked -------------------
    // The dialog's form is a sibling of the list's form, not a child of it —
    // nesting forms is invalid and the browser drops the inner one. So the
    // ticked ids are copied across when the dialog opens, and the count in the
    // heading is filled in at the same time.
    document.addEventListener('click', function (event) {
        var opener = event.target.closest('[data-open-dialog="bulk-compose"]');
        if (!opener) return;

        var list = document.querySelector('[data-bulk-form]');
        var form = document.querySelector('[data-bulk-recipients]');
        if (!list || !form) return;

        form.querySelectorAll('[data-recipient]').forEach(function (el) { el.remove(); });

        var picked = Array.prototype.slice.call(list.querySelectorAll('[data-check-row]:checked'));

        picked.forEach(function (box) {
            var carry = document.createElement('input');
            carry.type = 'hidden';
            carry.name = 'ids[]';
            carry.value = box.value;
            carry.setAttribute('data-recipient', '');
            form.appendChild(carry);
        });

        var label = picked.length + (picked.length === 1 ? ' lead' : ' leads');
        form.querySelectorAll('[data-bulk-recipient-count]').forEach(function (el) {
            el.textContent = label;
        });
        document.querySelectorAll('#bulk-compose [data-bulk-recipient-count]').forEach(function (el) {
            el.textContent = label;
        });
    });

    // ---- destructive confirmations --------------------------------------
    // A styled dialog rather than window.confirm, which cannot be themed, reads
    // as a browser malfunction on a phone, and is easy to dismiss by reflex.
    // The form is only submitted when the dialog says so.
    //
    // The attribute goes on the BUTTON that needs confirming, not on the form.
    // The bulk bar is one form with a dozen buttons, and when this keyed off the
    // form every one of them — Log, Apply, Archive — asked "Delete for good?".
    var pendingForm = null;
    var pendingButton = null;

    document.addEventListener('submit', function (event) {
        var form = event.target;
        if (!(form instanceof HTMLFormElement)) return;
        if (form.dataset.confirmed === 'yes') return;

        var pressed = event.submitter || null;
        var dialogId = pressed ? pressed.getAttribute('data-confirm-dialog') : null;
        if (!dialogId) return;

        var dialog = document.getElementById(dialogId);
        if (!dialog || typeof dialog.showModal !== 'function') return;

        event.preventDefault();
        event.stopImmediatePropagation();

        pendingForm = form;
        pendingButton = pressed;

        // The count is only known at the moment of asking.
        var counter = dialog.querySelector('[data-confirm-count]');
        if (counter) {
            var picked = form.querySelectorAll('[data-check-row]:checked').length;
            counter.textContent = picked + (picked === 1 ? ' lead' : ' leads');
        }

        dialog.showModal();
    }, true);

    document.addEventListener('click', function (event) {
        if (event.target.closest('[data-confirm-go]')) {
            var dialog = event.target.closest('dialog');
            if (dialog) dialog.close();

            if (pendingForm) {
                var form = pendingForm;
                var button = pendingButton;
                pendingForm = null;
                pendingButton = null;
                form.dataset.confirmed = 'yes';

                // Resubmitted WITH the button that was pressed. Without it the
                // button's name and value are not sent, the server never hears
                // "delete", and the action falls back to whatever the status
                // dropdown says — which is how bulk delete silently did nothing.
                // requestSubmit rather than submit(), so the listeners that show
                // the busy state still run.
                if (form.requestSubmit) {
                    form.requestSubmit(button || undefined);
                } else {
                    if (button && button.name) {
                        var carry = document.createElement('input');
                        carry.type = 'hidden';
                        carry.name = button.name;
                        carry.value = button.value;
                        form.appendChild(carry);
                    }
                    form.submit();
                }

                // A form that stays on the page — a failed request, a back
                // button — must ask again next time rather than remembering yes.
                setTimeout(function () { delete form.dataset.confirmed; }, 0);
            }
            return;
        }

        if (event.target.closest('[data-confirm-no]')) {
            pendingForm = null;
            pendingButton = null;
            var open = event.target.closest('dialog');
            if (open) open.close();
        }
    });

    // ---- settings: show only the fields for the chosen way of sending ----
    // Server mail needs nothing, SMTP needs a host and login, Mailgun a domain
    // and key. Showing all three at once made it unclear which ones mattered.
    var transport = document.getElementById('mail_transport');
    if (transport) {
        var showTransport = function () {
            document.querySelectorAll('fieldset[data-transport]').forEach(function (set) {
                set.hidden = set.getAttribute('data-transport') !== transport.value;
            });
        };
        transport.addEventListener('change', showTransport);
        showTransport();
    }

    // ---- Home: the sales dashboard --------------------------------------
    // Counts the week's numbers up, and works the queue without leaving the
    // page: log a call, take the suggested follow-up, and the row slides away
    // while the scoreboard moves. Every button is a real form underneath, so
    // without this the page still works by posting and coming back.
    var dash = document.querySelector('[data-dash]');
    if (dash) {
        var still = window.matchMedia && window.matchMedia('(prefers-reduced-motion: reduce)').matches;

        var countUp = function (el, to) {
            var from = parseInt(el.textContent, 10) || 0;
            if (still || from === to) { el.textContent = to; return; }
            var start = null;
            var span = Math.min(1100, 500 + Math.abs(to - from) * 40);
            var step = function (t) {
                if (start === null) start = t;
                var k = Math.min(1, (t - start) / span);
                var eased = 1 - Math.pow(1 - k, 3);
                el.textContent = Math.round(from + (to - from) * eased);
                if (k < 1) requestAnimationFrame(step);
            };
            requestAnimationFrame(step);
        };

        // On arrival everything counts up from nothing, a beat after the cards
        // have slid in.
        dash.querySelectorAll('[data-count]').forEach(function (el) {
            var to = parseInt(el.getAttribute('data-count'), 10) || 0;
            if (still) return;
            el.textContent = '0';
            setTimeout(function () { countUp(el, to); }, 350);
        });

        var toastEl = dash.querySelector('[data-toast]');
        var toastTimer = null;
        var toast = function (message, isError) {
            if (!toastEl) return;
            toastEl.textContent = message;
            toastEl.classList.toggle('is-error', !!isError);
            toastEl.hidden = false;
            // Restart the entrance even when one toast follows another.
            toastEl.style.animation = 'none';
            void toastEl.offsetWidth;
            toastEl.style.animation = '';
            clearTimeout(toastTimer);
            toastTimer = setTimeout(function () { toastEl.hidden = true; }, 3200);
        };

        var bump = function (el) {
            el.classList.remove('is-bumped');
            void el.offsetWidth;
            el.classList.add('is-bumped');
        };

        // The week's numbers, as the server now has them.
        var applyScore = function (score) {
            if (!score || !score.this) return;
            Object.keys(score.this).forEach(function (key) {
                dash.querySelectorAll('[data-score="' + key + '"]').forEach(function (el) {
                    var to = score.this[key];
                    if ((parseInt(el.textContent, 10) || 0) !== to) { countUp(el, to); bump(el); }
                });
                var delta = dash.querySelector('[data-delta="' + key + '"]');
                if (delta) {
                    var diff = score.this[key] - (score.last ? score.last[key] : 0);
                    delta.className = 'dash-delta ' + (diff > 0 ? 'is-up' : (diff < 0 ? 'is-down' : 'is-flat'));
                    delta.textContent = diff > 0 ? '▲ ' + diff + ' vs last week'
                        : (diff < 0 ? '▼ ' + Math.abs(diff) + ' vs last week' : 'Same as last week');
                }
            });

            var ring = dash.querySelector('[data-ring]');
            if (ring) ring.style.setProperty('--p', Math.min(100, Math.round(score.this.touches / Math.max(1, score.goal) * 100)));
            var left = dash.querySelector('[data-score-left]');
            if (left) left.textContent = Math.max(0, score.goal - score.this.touches);

            var bar = dash.querySelector('[data-today-bar]');
            if (bar && score.days) {
                score.days.forEach(function (day) {
                    if (day.today) {
                        var peak = Math.max(parseInt(bar.getAttribute('data-peak'), 10) || 1, day.count);
                        bar.style.setProperty('--h', Math.round(day.count / peak * 100) + '%');
                    }
                });
            }
        };

        // Take a handled row out, and keep the counts and empty states honest.
        var removeRow = function (row) {
            var section = row.closest('[data-section]');
            row.style.height = row.offsetHeight + 'px';
            void row.offsetWidth;
            row.classList.add('is-leaving');

            setTimeout(function () {
                row.remove();
                if (section) {
                    var left = section.querySelectorAll('.q-row').length;
                    var count = section.querySelector('[data-section-count]');
                    if (count) count.textContent = left;
                    // The next hidden row steps up to keep five showing.
                    var extra = section.querySelector('.q-row.is-extra');
                    if (extra && section.querySelectorAll('.q-row:not(.is-extra)').length < 5) extra.classList.remove('is-extra');
                    if (left === 0) section.remove();
                }

                var total = dash.querySelectorAll('.q-row').length;
                var pill = dash.querySelector('[data-queue-total]');
                if (pill) pill.textContent = total;
                var todo = dash.querySelector('[data-todo-count]');
                if (todo) todo.textContent = dash.querySelectorAll('[data-section="due"] .q-row, [data-section="stalled"] .q-row, [data-section="cold"] .q-row').length;
                var empty = dash.querySelector('[data-queue-empty]');
                if (empty && total === 0) empty.hidden = false;
            }, 380);
        };

        var send = function (form, extra) {
            var data = new FormData(form);
            Object.keys(extra || {}).forEach(function (key) { data.set(key, extra[key]); });
            return fetch(form.action, {
                method: 'POST',
                body: data,
                headers: { 'Accept': 'application/json' },
                credentials: 'same-origin'
            }).then(function (response) {
                return response.json().catch(function () { return { ok: false, message: 'Something went wrong — try again.' }; });
            });
        };

        dash.addEventListener('submit', function (event) {
            var form = event.target;
            if (!form.classList || !form.classList.contains('q-form')) return;
            event.preventDefault();

            var row = form.closest('.q-row');
            var pressed = event.submitter;
            var extra = {};
            if (pressed && pressed.name) extra[pressed.name] = pressed.value;

            row.querySelectorAll('.q-btn').forEach(function (b) { b.disabled = true; });

            send(form, extra).then(function (reply) {
                if (!reply.ok) {
                    toast(reply.message, true);
                    row.querySelectorAll('.q-btn').forEach(function (b) { b.disabled = false; });
                    return;
                }

                applyScore(reply.score);
                row.classList.add('is-done');

                // Logged an action that calls for a follow-up: offer it, in
                // place of the buttons, before the row goes.
                if (reply.suggest) {
                    var actions = row.querySelector('.q-actions');
                    var prompt = document.createElement('div');
                    prompt.className = 'q-prompt';
                    prompt.innerHTML = '<span>Follow up <strong></strong>?</span>'
                        + '<button type="button" class="q-btn" data-yes>Yes, remind me</button>'
                        + '<button type="button" class="q-btn q-quiet" data-no>Not now</button>';
                    prompt.querySelector('strong').textContent = reply.suggest.label;
                    actions.innerHTML = '';
                    actions.appendChild(prompt);
                    toast(reply.message);

                    prompt.querySelector('[data-no]').addEventListener('click', function () { removeRow(row); });
                    prompt.querySelector('[data-yes]').addEventListener('click', function () {
                        prompt.querySelectorAll('button').forEach(function (b) { b.disabled = true; });
                        send(form, { op: 'remind', preset: reply.suggest.preset }).then(function (set) {
                            toast(set.message, !set.ok);
                            removeRow(row);
                        });
                    });
                    return;
                }

                toast(reply.message);
                removeRow(row);
            }).catch(function () {
                toast('Could not reach Prospector — check your connection.', true);
                row.querySelectorAll('.q-btn').forEach(function (b) { b.disabled = false; });
            });
        });

        dash.querySelectorAll('[data-more]').forEach(function (button) {
            button.addEventListener('click', function () {
                button.closest('[data-section]').classList.add('is-open');
                button.remove();
            });
        });
    }

    // ---- digging takes 20-40s, so say so rather than looking dead --------
    var digForm = document.querySelector('[data-dig-form]');
    if (digForm) {
        digForm.addEventListener('submit', function () {
            var button = digForm.querySelector('[data-dig-button]');
            if (!button) return;
            button.classList.add('is-digging');
            button.textContent = 'Digging — this takes up to a minute…';
        });
    }
})();
