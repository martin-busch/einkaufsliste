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

    <!-- Artikel hinzufügen: Name und Details in einem Rutsch -->
    <div class="card shadow-sm mb-3 add-card">
        <div class="card-body p-2 p-sm-3">
            <form id="addForm" autocomplete="off">
                <div class="input-group input-group-lg">
                    <input type="text" class="form-control" id="addName" maxlength="100"
                           placeholder="Artikel hinzufügen …" aria-label="Artikelname" enterkeyhint="done">
                    <button class="btn btn-success px-3" type="submit" aria-label="Hinzufügen">+</button>
                </div>
                <input type="text" class="form-control form-control-sm add-details mt-2" id="addDetails"
                       maxlength="255" placeholder="Menge, Marke … (optional)"
                       aria-label="Details zum Artikel – optional" enterkeyhint="done">
            </form>
            <div id="suggestions" class="suggestions mt-2"></div>
        </div>
    </div>

    <!-- Offene Artikel -->
    <div id="openList" class="list-group shadow-sm mb-3"></div>
    <div id="emptyHint" class="text-center text-muted py-5 d-none">
        <div class="display-6">🎉</div>
        <p class="mt-2 mb-0">Die Liste ist leer.</p>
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

</div>
<?php page_footer(); ?>
