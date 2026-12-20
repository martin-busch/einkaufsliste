<?php
declare(strict_types=1);
require_once __DIR__ . '/inc/bootstrap.php';
require_once __DIR__ . '/inc/layout.php';

$user = require_login();
page_header('Liste', 'liste');
?>
<div id="app" data-user-id="<?= (int)$user['id'] ?>">

    <!-- Wird eingeblendet, sobald der Server nicht erreichbar ist -->
    <div id="netHint" class="net-hint d-none" role="status">
        ⚠️ Keine Verbindung – die Liste ist gerade nicht aktuell.
    </div>

    <!-- Umschaltleiste: eine Schaltfläche je Liste, rechts die Verwaltung -->
    <div class="list-switch mb-3">
        <div class="list-tabs" id="listTabs"></div>
        <button class="btn btn-sm btn-outline-secondary list-manage-btn" type="button"
                data-bs-toggle="collapse" data-bs-target="#listManage"
                aria-expanded="false" aria-controls="listManage"
                title="Listen verwalten" aria-label="Listen verwalten">⚙</button>
    </div>

    <div class="collapse mb-3" id="listManage">
        <div class="card card-body shadow-sm">
            <h2 class="h6 text-muted mb-2">Listen verwalten</h2>
            <div id="listManageRows" class="list-manage-rows"></div>
            <form id="listCreateForm" class="list-create mt-3" autocomplete="off">
                <input type="text" class="form-control form-control-sm" id="newListName" maxlength="50"
                       placeholder="Neue Liste, z. B. Baumarkt" aria-label="Name der neuen Liste">
                <button class="btn btn-sm btn-outline-success text-nowrap" type="submit">Anlegen</button>
            </form>
            <p class="small text-muted mt-2 mb-0">
                Pfeile ändern die Reihenfolge in der Leiste. Archivierte Listen verschwinden
                aus der Leiste, ihre Einkäufe bleiben in der Statistik erhalten. Löschen geht
                nur bei Listen, die noch nie benutzt wurden. Jede Liste lernt ihren eigenen
                Laufweg und schlägt vor, was dort häufig gekauft wird.
            </p>
        </div>
    </div>

    <!-- Artikel hinzufügen: Artikel, Menge und Details in einem Rutsch -->
    <div class="card shadow-sm mb-3 add-card">
        <div class="card-body p-2 p-sm-3">
            <form id="addForm" autocomplete="off">
                <div class="input-group input-group-lg">
                    <input type="text" class="form-control" id="addName" maxlength="100"
                           placeholder="Artikel hinzufügen …" aria-label="Artikelname" enterkeyhint="done">
                    <button class="btn btn-success px-3" type="submit" aria-label="Hinzufügen">+</button>
                </div>
                <input type="text" class="form-control form-control-sm add-details mt-2" id="addAmount"
                       maxlength="40" placeholder="Menge, z. B. 2 oder 500 g (optional)"
                       aria-label="Menge – optional" enterkeyhint="done">
                <input type="text" class="form-control form-control-sm add-details mt-2" id="addDetails"
                       maxlength="255" placeholder="Details, z. B. Marke oder Sorte (optional)"
                       aria-label="Details zum Artikel – optional" enterkeyhint="done">
            </form>
            <div id="suggestions" class="suggestions mt-2"></div>
        </div>
    </div>

    <!-- Offene Artikel -->
    <div id="openList" class="list-group shadow-sm mb-2"></div>
    <div id="emptyHint" class="text-center text-muted py-5 d-none">
        <div class="display-6">🎉</div>
        <p class="mt-2 mb-0">Diese Liste ist leer.</p>
    </div>
    <!-- Den Rest einer Liste auf eine andere schieben, z. B. nach dem Supermarkt -->
    <div class="text-end mb-3">
        <button type="button" class="btn btn-sm btn-link text-decoration-none d-none" id="moveAllBtn">
            ↪ Offene Artikel in andere Liste verschieben
        </button>
    </div>

    <!-- Abgehakte Artikel: bleiben stehen, bis jemand aufräumt -->
    <div id="doneWrap" class="d-none">
        <div class="done-head mt-4 mb-2">
            <h2 class="h6 text-muted mb-0">Abgehakt <span id="doneCount" class="badge text-bg-secondary"></span></h2>
            <button type="button" class="btn btn-sm btn-outline-secondary text-nowrap" id="clearDoneBtn">
                🧹 Aufräumen
            </button>
        </div>
        <div id="doneList" class="list-group opacity-75"></div>
        <p class="small text-muted mt-2 mb-0">
            Antippen holt einen Artikel zurück auf die Liste. Ohne weiteres Abhaken
            räumt sich dieser Bereich nach 12 Stunden von selbst auf.
        </p>
    </div>

    <!-- Eintrag bearbeiten: Menge, Details und Liste. Als Dialog außerhalb der
         Liste, damit der 5-Sekunden-Abgleich das Formular nicht überschreibt. -->
    <div class="modal fade" id="editModal" tabindex="-1" aria-labelledby="editTitle" aria-hidden="true">
        <div class="modal-dialog modal-dialog-centered">
            <form class="modal-content" id="editForm" autocomplete="off">
                <div class="modal-header">
                    <h2 class="modal-title h5" id="editTitle">Eintrag bearbeiten</h2>
                    <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Schließen"></button>
                </div>
                <div class="modal-body">
                    <div class="fw-semibold fs-5 mb-3" id="editName"></div>
                    <label class="form-label small text-muted mb-1" for="editAmount">Menge</label>
                    <input type="text" class="form-control mb-3" id="editAmount" maxlength="40"
                           placeholder="z. B. 2 oder 500 g">
                    <label class="form-label small text-muted mb-1" for="editDetails">Details</label>
                    <input type="text" class="form-control mb-3" id="editDetails" maxlength="255"
                           placeholder="z. B. Marke oder Sorte">
                    <div id="editListWrap">
                        <label class="form-label small text-muted mb-1" for="editList">Liste</label>
                        <select class="form-select" id="editList"></select>
                        <div class="form-text">Ein Wechsel wird für die Statistik festgehalten.</div>
                    </div>
                </div>
                <div class="modal-footer">
                    <button type="button" class="btn btn-outline-secondary" data-bs-dismiss="modal">Abbrechen</button>
                    <button type="submit" class="btn btn-success">Speichern</button>
                </div>
            </form>
        </div>
    </div>

    <!-- Alle offenen Artikel der Liste verschieben -->
    <div class="modal fade" id="moveAllModal" tabindex="-1" aria-labelledby="moveAllTitle" aria-hidden="true">
        <div class="modal-dialog modal-dialog-centered">
            <form class="modal-content" id="moveAllForm">
                <div class="modal-header">
                    <h2 class="modal-title h5" id="moveAllTitle">Offene Artikel verschieben</h2>
                    <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Schließen"></button>
                </div>
                <div class="modal-body">
                    <p class="mb-3" id="moveAllText"></p>
                    <label class="form-label small text-muted mb-1" for="moveAllTarget">Nach</label>
                    <select class="form-select" id="moveAllTarget"></select>
                    <div class="form-text">
                        Abgehaktes bleibt, wo es gekauft wurde. Jede Verschiebung wird für die
                        Statistik festgehalten – so sieht man später, was man wo nicht bekommt.
                    </div>
                </div>
                <div class="modal-footer">
                    <button type="button" class="btn btn-outline-secondary" data-bs-dismiss="modal">Abbrechen</button>
                    <button type="submit" class="btn btn-success">Verschieben</button>
                </div>
            </form>
        </div>
    </div>

</div>
<?php page_footer(); ?>
