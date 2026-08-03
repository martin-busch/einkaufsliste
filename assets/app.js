/* Familien-Einkaufsliste – Frontend-Logik */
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
    var addDetails = document.getElementById('addDetails');
    var detailsToggle = document.getElementById('detailsToggle');
    var suggestionsEl = document.getElementById('suggestions');
    var purchaseBar = document.getElementById('purchaseBar');
    var openList = document.getElementById('openList');
    var doneList = document.getElementById('doneList');
    var doneWrap = document.getElementById('doneWrap');
    var doneCount = document.getElementById('doneCount');
    var emptyHint = document.getElementById('emptyHint');

    var currentVersion = null;
    var pendingOps = 0;

    function api(action, data) {
        var opts = { headers: { 'X-CSRF-Token': csrf } };
        if (data !== undefined) {
            opts.method = 'POST';
            opts.headers['Content-Type'] = 'application/json';
            opts.body = JSON.stringify(data);
        }
        return fetch('api.php?action=' + encodeURIComponent(action), opts).then(function (r) {
            if (r.status === 401) { location.href = 'login.php'; throw new Error('auth'); }
            if (r.status === 403) { location.reload(); throw new Error('csrf'); } // veraltetes Token: Seite holt sich ein frisches
            return r.json();
        });
    }

    function esc(s) {
        return String(s == null ? '' : s).replace(/[&<>"']/g, function (c) {
            return { '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c];
        });
    }

    /* ---------- Rendering ---------- */

    function itemRow(item, checked) {
        var meta = checked
            ? '<div class="item-meta">von ' + esc(item.checked_by_name) + '</div>'
            : (item.details ? '<div class="item-details">' + esc(item.details) + '</div>' : '');
        return '<div class="list-group-item item-row' + (checked ? ' item-done' : '') + '" data-id="' + item.id + '">'
            + '<button type="button" class="check-btn" aria-label="' + (checked ? 'Zurücklegen' : 'Abhaken') + '">'
            + (checked ? '✓' : '') + '</button>'
            + '<div class="item-text"><div class="item-name">' + esc(item.name) + '</div>' + meta + '</div>'
            + (checked ? '' : '<button type="button" class="del-btn" aria-label="Von der Liste entfernen">×</button>')
            + '</div>';
    }

    function render(state) {
        if (!state || !state.ok) { return; }
        currentVersion = state.version;

        // Einkaufs-Steuerung
        if (state.purchase) {
            var t = state.purchase.started_at ? state.purchase.started_at.substring(11, 16) : '';
            purchaseBar.innerHTML =
                '<div class="alert alert-success d-flex align-items-center justify-content-between shopping-active mb-0">'
                + '<div>🛒 <strong>Einkauf läuft</strong><div class="small">gestartet von '
                + esc(state.purchase.started_by_name) + ' um ' + esc(t) + ' Uhr</div></div>'
                + '<button type="button" class="btn btn-success" id="finishBtn">Einkauf beenden</button></div>';
            document.getElementById('finishBtn').addEventListener('click', function () {
                if (confirm('Einkauf beenden? Die abgehakten Artikel werden als gekauft gespeichert.')) {
                    mutate('finish_purchase', {});
                }
            });
        } else {
            purchaseBar.innerHTML =
                '<button type="button" class="btn btn-outline-success w-100" id="startBtn">🛒 Einkauf starten</button>';
            document.getElementById('startBtn').addEventListener('click', function () {
                mutate('start_purchase', {});
            });
        }

        // Offene Artikel
        openList.innerHTML = state.open.map(function (i) { return itemRow(i, false); }).join('');
        emptyHint.classList.toggle('d-none', state.open.length > 0);

        // Erledigte Artikel
        doneList.innerHTML = state.done.map(function (i) { return itemRow(i, true); }).join('');
        doneWrap.classList.toggle('d-none', state.done.length === 0);
        doneCount.textContent = state.done.length;
    }

    /* ---------- Aktionen ---------- */

    function mutate(action, data) {
        pendingOps++;
        api(action, data).then(function (state) {
            render(state);
        }).catch(function () {}).finally(function () { pendingOps--; });
    }

    openList.addEventListener('click', function (e) {
        var row = e.target.closest('.item-row');
        if (!row) { return; }
        if (e.target.closest('.del-btn')) {
            mutate('delete', { id: parseInt(row.dataset.id, 10) });
            return;
        }
        row.classList.add('item-checking');
        mutate('check', { id: parseInt(row.dataset.id, 10) });
    });

    doneList.addEventListener('click', function (e) {
        var row = e.target.closest('.item-row');
        if (row) { mutate('uncheck', { id: parseInt(row.dataset.id, 10) }); }
    });

    addForm.addEventListener('submit', function (e) {
        e.preventDefault();
        var name = addName.value.trim();
        if (name === '') { return; }
        mutate('add', { name: name, details: addDetails.value.trim() });
        addName.value = '';
        addDetails.value = '';
        addDetails.classList.add('d-none');
        addName.focus();
        loadSuggestions('');
    });

    detailsToggle.addEventListener('click', function () {
        addDetails.classList.toggle('d-none');
        if (!addDetails.classList.contains('d-none')) { addDetails.focus(); }
    });

    /* ---------- Vorschläge (Autocomplete / Schnell-Hinzufügen) ---------- */

    var suggestTimer = null;

    function loadSuggestions(q) {
        fetch('api.php?action=suggest&q=' + encodeURIComponent(q), { headers: { 'X-CSRF-Token': csrf } })
            .then(function (r) { return r.json(); })
            .then(function (res) {
                if (!res.ok) { return; }
                suggestionsEl.innerHTML = res.suggestions.map(function (s) {
                    return '<button type="button" class="chip" data-name="' + esc(s.name) + '">+ ' + esc(s.name) + '</button>';
                }).join('');
            }).catch(function () {});
    }

    addName.addEventListener('input', function () {
        clearTimeout(suggestTimer);
        suggestTimer = setTimeout(function () { loadSuggestions(addName.value.trim()); }, 250);
    });

    suggestionsEl.addEventListener('click', function (e) {
        var chip = e.target.closest('.chip');
        if (!chip) { return; }
        mutate('add', { name: chip.dataset.name, details: '' });
        chip.remove();
        addName.value = '';
    });

    /* ---------- Live-Aktualisierung ---------- */

    function refresh() {
        if (document.hidden || pendingOps > 0) { return; }
        api('state').then(function (state) {
            if (state.version !== currentVersion) { render(state); }
        }).catch(function () {});
    }

    setInterval(refresh, 5000);
    document.addEventListener('visibilitychange', function () {
        if (!document.hidden) { refresh(); }
    });

    // Initial laden
    api('state').then(render).catch(function () {});
    loadSuggestions('');
})();
