/* Einkaufsliste – Frontend-Logik */
(function () {
    'use strict';

    // Service Worker für PWA auf allen Seiten registrieren
    if ('serviceWorker' in navigator) {
        navigator.serviceWorker.register('sw.js').catch(function () {});
    }

    // Bestätigungs-Dialoge für Formulare mit data-confirm (z. B. Löschen/Zurücksetzen im Backend).
    // Muss vor dem Listen-Check stehen, damit es auf allen Seiten greift.
    document.addEventListener('submit', function (e) {
        var f = e.target.closest('form[data-confirm]');
        if (f && !window.confirm(f.dataset.confirm)) {
            e.preventDefault();
        }
    });

    // Auf-/Zugeklappt-Zustand von Collapse-Bereichen (z. B. Artikeldatenbank im
    // Backend) merken, damit sie nach einem Seiten-Neuladen wieder offen sind.
    document.querySelectorAll('.collapse[id]').forEach(function (el) {
        var key = 'collapse:' + el.id;
        try {
            if (sessionStorage.getItem(key) === '1') {
                el.classList.add('show');
                var toggle = document.querySelector('[data-bs-target="#' + el.id + '"]');
                if (toggle) { toggle.setAttribute('aria-expanded', 'true'); }
            }
            el.addEventListener('shown.bs.collapse', function () { sessionStorage.setItem(key, '1'); });
            el.addEventListener('hidden.bs.collapse', function () { sessionStorage.removeItem(key); });
        } catch (err) {} // sessionStorage kann im Privatmodus fehlen
    });

    // Formulare mit data-ajax (z. B. Artikel umbenennen im Backend) ohne
    // Seiten-Neuladen absenden; Erfolg/Fehler wird direkt am Button angezeigt.
    document.addEventListener('submit', function (e) {
        var f = e.target.closest('form[data-ajax]');
        if (!f) { return; }
        e.preventDefault();
        var btn = f.querySelector('button[type="submit"]');
        var input = f.querySelector('input[name="name"]');
        var oldName = input ? input.defaultValue : null;
        var fd = new FormData(f);
        fd.append('ajax', '1');
        if (btn) { btn.disabled = true; }
        fetch(f.action, { method: 'POST', body: fd })
            .then(function (r) {
                if (r.status === 401 || r.status === 403) { location.reload(); throw new Error('auth'); }
                return r.json();
            })
            .then(function (res) {
                if (!res.ok) {
                    window.alert(res.error || 'Speichern fehlgeschlagen. Bitte die Seite neu laden.');
                    return;
                }
                if (input) {
                    var newName = input.value.trim();
                    input.value = newName;
                    input.defaultValue = newName;
                    // Löschen-Bestätigung in derselben Zeile an den neuen Namen anpassen
                    var row = f.closest('tr');
                    var delForm = row && row.querySelector('form[data-confirm]');
                    if (delForm && oldName !== null) {
                        delForm.dataset.confirm = delForm.dataset.confirm.split('„' + oldName + '“').join('„' + newName + '“');
                    }
                }
                if (btn) {
                    var label = btn.textContent;
                    btn.textContent = 'Gespeichert ✓';
                    btn.classList.replace('btn-outline-secondary', 'btn-outline-success');
                    setTimeout(function () {
                        btn.textContent = label;
                        btn.classList.replace('btn-outline-success', 'btn-outline-secondary');
                    }, 1500);
                }
            })
            .catch(function () {})
            .finally(function () { if (btn) { btn.disabled = false; } });
    });

    var app = document.getElementById('app');
    if (!app) { return; } // Seiten ohne Liste (Login, Admin, Statistik)

    var csrf = document.querySelector('meta[name="csrf"]').content;
    var addForm = document.getElementById('addForm');
    var addName = document.getElementById('addName');
    var addAmount = document.getElementById('addAmount');
    var addDetails = document.getElementById('addDetails');
    var suggestionsEl = document.getElementById('suggestions');
    var openList = document.getElementById('openList');
    var doneList = document.getElementById('doneList');
    var doneWrap = document.getElementById('doneWrap');
    var doneCount = document.getElementById('doneCount');
    var clearDoneBtn = document.getElementById('clearDoneBtn');
    var emptyHint = document.getElementById('emptyHint');
    var netHint = document.getElementById('netHint');
    var listTabs = document.getElementById('listTabs');
    var listManage = document.getElementById('listManage');
    var listManageRows = document.getElementById('listManageRows');
    var listCreateForm = document.getElementById('listCreateForm');
    var newListName = document.getElementById('newListName');
    var moveAllBtn = document.getElementById('moveAllBtn');

    // Zuletzt gerenderter Zustand – der Bearbeiten-Dialog liest daraus Menge,
    // Details und die verfügbaren Listen.
    var lastState = null;

    // Zuletzt gewählte Liste, je Gerät gemerkt. Der Server prüft die Angabe und
    // schaltet still auf die erste Liste um, wenn es sie nicht mehr gibt.
    var LIST_KEY = 'einkauf:list';
    var currentList = 0;
    try {
        currentList = parseInt(localStorage.getItem(LIST_KEY), 10) || 0;
    } catch (err) {} // localStorage kann im Privatmodus fehlen

    function rememberList(id) {
        currentList = id;
        try { localStorage.setItem(LIST_KEY, String(id)); } catch (err) {}
    }

    var currentVersion = null;
    var pendingOps = 0;
    // Laufende Nummer je Anfrage: Antworten, die verspätet eintreffen, dürfen
    // einen neueren Zustand nicht wieder überschreiben.
    var requestSeq = 0;
    var renderedSeq = 0;

    function api(action, data) {
        var opts = { headers: { 'X-CSRF-Token': csrf } };
        var timer = null;
        // Ohne Abbruch nach einer Weile bliebe pendingOps bei einer hängenden
        // Mobilfunkverbindung für immer stehen – die Liste würde sich dann nie
        // wieder von selbst aktualisieren.
        if (typeof AbortController === 'function') {
            var ctrl = new AbortController();
            opts.signal = ctrl.signal;
            timer = setTimeout(function () { ctrl.abort(); }, 12000);
        }
        if (data !== undefined) {
            opts.method = 'POST';
            opts.headers['Content-Type'] = 'application/json';
            // Jede Anfrage trägt die gewünschte Liste mit – der Server antwortet
            // immer mit dem Zustand genau dieser Liste.
            if (data.list === undefined) { data.list = currentList; }
            opts.body = JSON.stringify(data);
        }
        var url = 'api.php?action=' + encodeURIComponent(action) + '&list=' + encodeURIComponent(currentList);
        return fetch(url, opts).then(function (r) {
            if (r.status === 401) { location.href = 'login.php'; throw new Error('auth'); }
            if (r.status === 403) { location.reload(); throw new Error('csrf'); } // veraltetes Token: Seite holt sich ein frisches
            if (r.status >= 400 && r.status < 500) {
                // Fachliche Ablehnung (z. B. zu langer Artikelname): Der Server
                // schickt einen Text mit, den der Nutzer sehen soll – das ist
                // kein Verbindungsproblem.
                return r.json().catch(function () { return {}; }).then(function (j) {
                    var err = new Error('api');
                    err.userMessage = (j && j.error) || 'Die Eingabe wurde abgelehnt.';
                    throw err;
                });
            }
            if (!r.ok) { throw new Error('http ' + r.status); }
            return r.json();
        }).finally(function () {
            if (timer) { clearTimeout(timer); }
        });
    }

    /** Hinweisstreifen, wenn der Server gerade nicht erreichbar ist. */
    function showNetHint(show) {
        if (netHint) { netHint.classList.toggle('d-none', !show); }
    }

    function esc(s) {
        return String(s == null ? '' : s).replace(/[&<>"']/g, function (c) {
            return { '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c];
        });
    }

    /* ---------- Rendering ---------- */

    function itemRow(item, checked) {
        // Die Menge steht gut sichtbar neben dem Namen – im Laden ist sie die
        // wichtigste Angabe. Details folgen klein darunter.
        var amount = item.amount ? ' <span class="item-amount">' + esc(item.amount) + '</span>' : '';
        var details = item.details ? '<div class="item-details">' + esc(item.details) + '</div>' : '';
        var meta = checked ? '<div class="item-meta">von ' + esc(item.checked_by_name) + '</div>' : '';
        return '<div class="list-group-item item-row' + (checked ? ' item-done' : '') + '" data-id="' + Number(item.id) + '">'
            + '<button type="button" class="check-btn" aria-label="' + (checked ? 'Zurücklegen' : 'Abhaken') + '">'
            + (checked ? '✓' : '') + '</button>'
            + '<div class="item-text"><div class="item-name">' + esc(item.name) + amount + '</div>' + details + meta + '</div>'
            + (checked ? '' : '<button type="button" class="edit-btn" aria-label="Bearbeiten" title="Menge, Details oder Liste ändern">✎</button>'
                + '<button type="button" class="del-btn" aria-label="Von der Liste entfernen">×</button>')
            + '</div>';
    }

    /** Umschaltleiste: je Liste eine Schaltfläche mit Anzahl offener Artikel. */
    function renderTabs(state) {
        if (!listTabs || !state.lists) { return; }
        var html = state.lists.map(function (l) {
            var aktiv = Number(l.id) === Number(state.list);
            return '<button type="button" class="list-tab' + (aktiv ? ' active' : '') + '"'
                + ' data-list="' + Number(l.id) + '"' + (aktiv ? ' aria-current="true"' : '') + '>'
                + esc(l.name)
                + (Number(l.open_count) > 0 ? '<span class="list-tab-count">' + Number(l.open_count) + '</span>' : '')
                + '</button>';
        }).join('');
        if (html === listTabs.dataset.html) { return; }   // unverändert: nichts anfassen
        listTabs.dataset.html = html;
        listTabs.innerHTML = html;
        // Mehr als eine Liste? Dann lohnt die Leiste – sonst nimmt sie nur Platz.
        listTabs.parentNode.classList.toggle('single', state.lists.length < 2);
        showActiveTab();
    }

    /**
     * Schiebt die Leiste seitlich, bis der aktive Reiter sichtbar ist.
     * Bewusst nicht scrollIntoView(): Das scrollt auch die ganze Seite und zog
     * sie nach jedem Abhaken wieder nach oben zur Leiste.
     */
    function showActiveTab() {
        var aktive = listTabs && listTabs.querySelector('.list-tab.active');
        if (!aktive) { return; }
        var links = aktive.getBoundingClientRect().left - listTabs.getBoundingClientRect().left + listTabs.scrollLeft;
        var rechts = links + aktive.offsetWidth;
        if (links < listTabs.scrollLeft) {
            listTabs.scrollLeft = links;
        } else if (rechts > listTabs.scrollLeft + listTabs.clientWidth) {
            listTabs.scrollLeft = rechts - listTabs.clientWidth;
        }
    }

    /**
     * Gleicht eine Liste mit dem neuen Stand ab, statt sie komplett neu zu bauen:
     * Unveränderte Zeilen bleiben dieselben DOM-Knoten. So behält der Browser
     * seinen Bezugspunkt beim Scrollen, und nichts flackert.
     */
    function patchList(container, html) {
        var tpl = document.createElement('template');
        tpl.innerHTML = html;
        var alt = {};
        Array.prototype.forEach.call(container.children, function (el) {
            if (el.dataset.id) { alt[el.dataset.id] = el; }
        });
        var cursor = container.firstChild;
        Array.prototype.slice.call(tpl.content.children).forEach(function (neu) {
            var vorher = alt[neu.dataset.id];
            var knoten = (vorher && vorher.outerHTML === neu.outerHTML) ? vorher : neu;
            if (knoten === cursor) {
                cursor = cursor.nextSibling;
            } else {
                container.insertBefore(knoten, cursor);
            }
        });
        while (cursor) {
            var weg = cursor;
            cursor = cursor.nextSibling;
            container.removeChild(weg);
        }
    }

    function render(state) {
        if (!state || !state.ok) { return; }
        currentVersion = state.version;

        // Der Server hat womöglich auf eine andere Liste ausgewichen, etwa weil
        // die gemerkte inzwischen archiviert wurde.
        if (state.list && Number(state.list) !== Number(currentList)) {
            rememberList(Number(state.list));
        }
        renderTabs(state);

        // Offene Artikel
        patchList(openList, state.open.map(function (i) { return itemRow(i, false); }).join(''));
        emptyHint.classList.toggle('d-none', state.open.length > 0);

        // Abgehakte Artikel (durchgestrichen, bis jemand aufräumt)
        patchList(doneList, state.done.map(function (i) { return itemRow(i, true); }).join(''));
        doneWrap.classList.toggle('d-none', state.done.length === 0);
        doneCount.textContent = state.done.length;

        // „Rest verschieben“ lohnt nur, wenn es etwas zu verschieben und ein Ziel gibt.
        if (moveAllBtn) {
            moveAllBtn.classList.toggle('d-none', !(state.open.length > 0 && state.lists && state.lists.length > 1));
        }
        lastState = state;
    }

    /* ---------- Aktionen ---------- */

    function mutate(action, data) {
        var seq = ++requestSeq;
        pendingOps++;
        return api(action, data).then(function (state) {
            if (seq < renderedSeq) { return; } // überholte Antwort verwerfen
            renderedSeq = seq;
            render(state);
            showNetHint(false);
        }).catch(function (err) {
            if (err && err.userMessage) {
                window.alert(err.userMessage);
                // Etwa wenn die Liste inzwischen archiviert wurde: gleich den
                // aktuellen Stand holen, statt auf den nächsten Abgleich zu warten.
                setTimeout(refresh, 0);
            } else if (!err || (err.message !== 'auth' && err.message !== 'csrf')) {
                showNetHint(true);
            }
        }).finally(function () { pendingOps--; });
    }

    openList.addEventListener('click', function (e) {
        var row = e.target.closest('.item-row');
        if (!row) { return; }
        if (e.target.closest('.del-btn')) {
            mutate('delete', { id: parseInt(row.dataset.id, 10) });
            return;
        }
        if (e.target.closest('.edit-btn')) {
            openEditor(parseInt(row.dataset.id, 10));
            return;
        }
        row.classList.add('item-checking');
        mutate('check', { id: parseInt(row.dataset.id, 10) });
    });

    doneList.addEventListener('click', function (e) {
        var row = e.target.closest('.item-row');
        if (row) { mutate('uncheck', { id: parseInt(row.dataset.id, 10) }); }
    });

    // Artikel, Menge und Details wandern gemeinsam raus; in die Artikeldatenbank
    // übernimmt der Server nur den Namen.
    function addItem(name, amount, details) {
        if (name === '') { return; }
        mutate('add', { name: name, amount: amount, details: details });
        addName.value = '';
        if (addAmount) { addAmount.value = ''; }
        addDetails.value = '';
        // preventScroll: Das Feld steht ohnehin sichtbar oben (es klebt beim
        // Scrollen fest). Ohne die Option scrollt vor allem iOS trotzdem.
        addName.focus({ preventScroll: true });
        Array.prototype.forEach.call(suggestionsEl.querySelectorAll('.chip-selected'), function (c) {
            c.classList.remove('chip-selected');
        });
        loadSuggestions('');
    }

    addForm.addEventListener('submit', function (e) {
        e.preventDefault();
        addItem(addName.value.trim(), addAmount ? addAmount.value.trim() : '', addDetails.value.trim());
    });

    // Absichtlich abgesichert: Während eines Updates kann diese Datei für einen
    // Moment auf noch nicht ausgetauschtes HTML treffen.
    if (clearDoneBtn) { clearDoneBtn.addEventListener('click', function () {
        // Anzahl mit nennen: Hakt jemand anders ab, während der Dialog offen
        // steht, fällt so wenigstens auf, dass die Zahl nicht mehr zum
        // Bildschirm passt.
        var n = doneList.querySelectorAll('.item-row').length;
        if (window.confirm(n + (n === 1 ? ' abgehakten Artikel' : ' abgehakte Artikel') + ' von der Liste räumen?\n\n'
            + 'Sie bleiben in der Statistik erhalten, lassen sich danach aber nicht mehr zurückholen.')) {
            mutate('clear_done', {});
        }
    }); }

    /* ---------- Listen ---------- */

    function switchList(id) {
        if (!id || Number(id) === Number(currentList)) { return; }
        rememberList(Number(id));
        // Sofort umschalten, damit die Leiste nicht erst auf den Server wartet.
        var tabs = listTabs ? listTabs.querySelectorAll('.list-tab') : [];
        Array.prototype.forEach.call(tabs, function (t) {
            t.classList.toggle('active', Number(t.dataset.list) === Number(currentList));
        });
        openList.innerHTML = '';
        doneWrap.classList.add('d-none');
        addName.value = '';
        addDetails.value = '';
        mutate('state', undefined);
        loadSuggestions('');
    }

    if (listTabs) {
        listTabs.addEventListener('click', function (e) {
            var tab = e.target.closest('.list-tab');
            if (tab) { switchList(parseInt(tab.dataset.list, 10)); }
        });
    }

    /* Symbole der Verwaltung als SVG: Schriftzeichen wie ↑ werden je nach
       Gerät unterschiedlich groß und bekommen farbige Kanten. */
    var ICONS = {
        up: '<path d="M8 13V3M3.5 7.5 8 3l4.5 4.5"/>',
        down: '<path d="M8 3v10M3.5 8.5 8 13l4.5-4.5"/>',
        archive: '<path d="M2 3.5h12v3H2zM3 6.5V13h10V6.5M6.5 9.5h3"/>',
        restore: '<path d="M2.5 2.5v4h4"/><path d="M2.9 6.5a5.5 5.5 0 1 1 .4 4"/>',
        delete: '<path d="M2.5 4.5h11M6 4.5V2.8h4v1.7M4 4.5l.7 8.7h6.6l.7-8.7M6.8 7v4M9.2 7v4"/>'
    };

    function iconBtn(tun, farbe, label, gesperrt, extra) {
        return '<button type="button" class="btn btn-sm btn-outline-' + farbe + ' btn-icon' + (extra || '') + '"'
            + ' data-do="' + tun + '"' + (gesperrt ? ' disabled' : '')
            + ' aria-label="' + esc(label) + '" title="' + esc(label) + '">'
            + '<svg viewBox="0 0 16 16" width="16" height="16" aria-hidden="true" focusable="false" fill="none"'
            + ' stroke="currentColor" stroke-width="1.6" stroke-linecap="round" stroke-linejoin="round">'
            + ICONS[tun] + '</svg></button>';
    }

    /** Verwaltungsbereich: alle Listen, auch die archivierten. */
    function renderManage(rows) {
        if (!listManageRows) { return; }
        if (!rows.length) {
            listManageRows.innerHTML = '<p class="small text-muted mb-0">Noch keine Liste vorhanden.</p>';
            return;
        }
        // Die Reihenfolge hier ist die der Leiste: oben = links, unten = rechts.
        // Jede Zeile hat dieselben vier Knöpfe in festen Spalten, damit alles
        // fluchtet; was gerade nicht geht, ist ausgegraut statt weggelassen.
        var aktive = rows.filter(function (l) { return Number(l.archived) !== 1; });
        listManageRows.innerHTML = rows.map(function (l) {
            var archiviert = Number(l.archived) === 1;
            var loeschbar = Number(l.used) === 0;
            var idx = aktive.indexOf(l);
            return '<div class="list-manage-row' + (archiviert ? ' archived' : '') + '" data-list="' + Number(l.id) + '">'
                + '<input type="text" class="form-control form-control-sm list-name" maxlength="50"'
                + ' value="' + esc(l.name) + '" aria-label="Name der Liste">'
                + iconBtn('up', 'secondary', 'Nach oben (in der Leiste nach links)', archiviert || idx === 0)
                + iconBtn('down', 'secondary', 'Nach unten (in der Leiste nach rechts)', archiviert || idx === aktive.length - 1)
                + (archiviert
                    ? iconBtn('restore', 'success', 'Zurückholen', false)
                    : iconBtn('archive', 'secondary', 'Archivieren', false))
                // Benutzte Listen bleiben klickbar und erklären dann, warum es nicht geht –
                // ein bloß ausgegrauter Knopf sagt auf dem Handy nichts.
                + iconBtn('delete', loeschbar ? 'danger' : 'secondary',
                    loeschbar ? 'Löschen' : 'Löschen nicht möglich – Liste ist schon in Gebrauch', false,
                    loeschbar ? '' : ' is-blocked')
                + '</div>';
        }).join('');
    }

    function loadManage() {
        api('list_manage').then(function (res) {
            if (res && res.ok) { renderManage(res.lists || []); }
        }).catch(function () {});
    }

    if (listManage) {
        listManage.addEventListener('shown.bs.collapse', loadManage);
        // Beim Seitenaufbau kann der Bereich schon offen sein (gemerkter Zustand).
        if (listManage.classList.contains('show')) { loadManage(); }

        listManage.addEventListener('click', function (e) {
            var btn = e.target.closest('button[data-do]');
            if (!btn) { return; }
            var row = btn.closest('.list-manage-row');
            var id = parseInt(row.dataset.list, 10);
            var name = row.querySelector('.list-name').value.trim();
            var tun = btn.dataset.do;

            if (tun === 'up' || tun === 'down') {
                mutate('list_move', { id: id, dir: tun }).then(loadManage);
                return;
            }
            if (tun === 'delete' && btn.classList.contains('is-blocked')) {
                window.alert('„' + name + '“ lässt sich nicht löschen: In der Liste stecken Artikel, '
                    + 'Einkäufe oder Verschiebungen, die sonst der Statistik verloren gingen.\n\n'
                    + 'Stattdessen archivieren – dann verschwindet sie aus der Leiste.');
                return;
            }
            if (tun === 'delete' && !window.confirm('Liste „' + name + '“ löschen?')) { return; }
            if (tun === 'archive' && !window.confirm('Liste „' + name + '“ archivieren?\n\n'
                + 'Sie verschwindet aus der Leiste. Ihre Einkäufe bleiben in der Statistik, '
                + 'und zurückholen lässt sie sich hier jederzeit.')) { return; }

            // Der Verwaltungsbereich hat seine eigene Sicht und muss danach
            // ebenfalls neu geladen werden.
            mutate('list_' + tun, { id: id }).then(loadManage);
        });

        // Umbenennen: Enter im Namensfeld, oder sobald es den Fokus verliert.
        listManage.addEventListener('keydown', function (e) {
            if (e.key === 'Enter' && e.target.classList.contains('list-name')) {
                e.preventDefault();
                e.target.blur();
            }
        });
        listManage.addEventListener('focusout', function (e) {
            if (!e.target.classList.contains('list-name')) { return; }
            var row = e.target.closest('.list-manage-row');
            var name = e.target.value.trim();
            if (name === '' || name === e.target.defaultValue) {
                e.target.value = e.target.defaultValue;
                return;
            }
            e.target.defaultValue = name;
            mutate('list_rename', { id: parseInt(row.dataset.list, 10), name: name }).then(loadManage);
        });
    }

    if (listCreateForm) {
        listCreateForm.addEventListener('submit', function (e) {
            e.preventDefault();
            var name = newListName.value.trim();
            if (name === '') { return; }
            newListName.value = '';
            // Der Server antwortet mit dem Zustand der neuen Liste; damit das
            // Umschalten auch hier ankommt, wird sie direkt gemerkt.
            var seq = ++requestSeq;
            pendingOps++;
            api('list_create', { name: name }).then(function (state) {
                if (seq < renderedSeq) { return; }
                renderedSeq = seq;
                if (state && state.list) { rememberList(Number(state.list)); }
                render(state);
                showNetHint(false);
                loadManage();
                loadSuggestions('');
            }).catch(function (err) {
                if (err && err.userMessage) { window.alert(err.userMessage); }
            }).finally(function () { pendingOps--; });
        });
    }

    /* ---------- Eintrag bearbeiten / verschieben ---------- */

    var editModalEl = document.getElementById('editModal');
    var editForm = document.getElementById('editForm');
    var editName = document.getElementById('editName');
    var editAmount = document.getElementById('editAmount');
    var editDetails = document.getElementById('editDetails');
    var editList = document.getElementById('editList');
    var editListWrap = document.getElementById('editListWrap');
    var editingId = 0;

    function modal(el) {
        return (window.bootstrap && el) ? window.bootstrap.Modal.getOrCreateInstance(el) : null;
    }

    /** Auswahlliste der aktiven Listen; die gerade angezeigte ist vorausgewählt. */
    function listOptions(select, selected, ohne) {
        var lists = (lastState && lastState.lists) || [];
        select.innerHTML = lists.filter(function (l) {
            return Number(l.id) !== Number(ohne);
        }).map(function (l) {
            return '<option value="' + Number(l.id) + '"' + (Number(l.id) === Number(selected) ? ' selected' : '') + '>'
                + esc(l.name) + '</option>';
        }).join('');
        return lists.length;
    }

    function openEditor(id) {
        var item = lastState && lastState.open.filter(function (i) { return Number(i.id) === id; })[0];
        if (!item || !editModalEl) { return; }
        editingId = id;
        editName.textContent = item.name;
        editAmount.value = item.amount || '';
        editDetails.value = item.details || '';
        var anzahl = listOptions(editList, currentList, 0);
        // Mit nur einer Liste gibt es nichts zu verschieben.
        editListWrap.classList.toggle('d-none', anzahl < 2);
        modal(editModalEl).show();
    }

    if (editModalEl) {
        // Auf dem Handy erst fokussieren, wenn der Dialog steht – sonst springt
        // die Tastatur auf, bevor die Einblendung fertig ist.
        editModalEl.addEventListener('shown.bs.modal', function () { editAmount.focus(); });

        editForm.addEventListener('submit', function (e) {
            e.preventDefault();
            var ziel = parseInt(editList.value, 10) || 0;
            mutate('update', {
                id: editingId,
                amount: editAmount.value.trim(),
                details: editDetails.value.trim(),
                move_to: ziel !== Number(currentList) ? ziel : 0
            });
            modal(editModalEl).hide();
        });
    }

    var moveAllModalEl = document.getElementById('moveAllModal');
    var moveAllForm = document.getElementById('moveAllForm');
    var moveAllText = document.getElementById('moveAllText');
    var moveAllTarget = document.getElementById('moveAllTarget');

    if (moveAllBtn && moveAllModalEl) {
        moveAllBtn.addEventListener('click', function () {
            if (!lastState) { return; }
            var hier = lastState.lists.filter(function (l) { return Number(l.id) === Number(currentList); })[0];
            var n = lastState.open.length;
            moveAllText.textContent = (n === 1 ? 'Den offenen Artikel' : 'Alle ' + n + ' offenen Artikel')
                + ' aus „' + (hier ? hier.name : '') + '“ verschieben:';
            listOptions(moveAllTarget, 0, currentList);
            modal(moveAllModalEl).show();
        });

        moveAllForm.addEventListener('submit', function (e) {
            e.preventDefault();
            var ziel = parseInt(moveAllTarget.value, 10) || 0;
            if (ziel) { mutate('move_all', { to: ziel }); }
            modal(moveAllModalEl).hide();
        });
    }

    /* ---------- Vorschläge (Autocomplete / Schnell-Hinzufügen) ---------- */

    var suggestTimer = null;

    function loadSuggestions(q) {
        // Die Vorschläge hängen an der Liste: Im Baumarkt soll nicht stehen,
        // was im Supermarkt häufig ist.
        fetch('api.php?action=suggest&list=' + encodeURIComponent(currentList)
                + '&q=' + encodeURIComponent(q), { headers: { 'X-CSRF-Token': csrf } })
            .then(function (r) { return r.json(); })
            .then(function (res) {
                if (!res.ok) { return; }
                var html = res.suggestions.map(function (s) {
                    return '<button type="button" class="chip" data-name="' + esc(s.name) + '">' + esc(s.name) + '</button>';
                }).join('');
                if (html === suggestionsEl.dataset.html) { return; }
                suggestionsEl.dataset.html = html;
                suggestionsEl.innerHTML = html;
                // Die Zeile scrollt seitlich – neue Vorschläge beginnen wieder links.
                suggestionsEl.scrollLeft = 0;
            }).catch(function () {});
    }

    addName.addEventListener('input', function () {
        clearTimeout(suggestTimer);
        suggestTimer = setTimeout(function () { loadSuggestions(addName.value.trim()); }, 250);
    });

    suggestionsEl.addEventListener('click', function (e) {
        var chip = e.target.closest('.chip');
        if (!chip) { return; }
        // Ein Vorschlag landet nicht mehr sofort auf der Liste, sondern im
        // Artikelfeld – so lassen sich Menge und Details noch ergänzen. Erst
        // „+“ oder Enter fügt hinzu. Der Cursor springt gleich ins Mengenfeld.
        addName.value = chip.dataset.name;
        Array.prototype.forEach.call(suggestionsEl.querySelectorAll('.chip'), function (c) {
            c.classList.toggle('chip-selected', c === chip);
        });
        (addAmount || addDetails).focus({ preventScroll: true });
    });

    // Wer den übernommenen Namen von Hand ändert, hebt die Auswahl wieder auf.
    addName.addEventListener('input', function () {
        Array.prototype.forEach.call(suggestionsEl.querySelectorAll('.chip-selected'), function (c) {
            c.classList.remove('chip-selected');
        });
    });

    /* ---------- Live-Aktualisierung ---------- */

    function refresh() {
        if (document.hidden || pendingOps > 0) { return; }
        var seq = ++requestSeq;
        api('state').then(function (state) {
            if (seq < renderedSeq) { return; }
            renderedSeq = seq;
            if (state.version !== currentVersion) { render(state); }
            showNetHint(false);
        }).catch(function () { showNetHint(true); });
    }

    setInterval(refresh, 5000);
    document.addEventListener('visibilitychange', function () {
        if (!document.hidden) { refresh(); }
    });

    // Initial laden – mit demselben Wächter wie refresh(), damit eine langsame
    // erste Antwort einen inzwischen hinzugefügten Artikel nicht wegräumt.
    (function () {
        var seq = ++requestSeq;
        api('state').then(function (state) {
            if (seq < renderedSeq) { return; }
            renderedSeq = seq;
            render(state);
            showNetHint(false);
        }).catch(function () { showNetHint(true); });
    })();
    loadSuggestions('');
})();
