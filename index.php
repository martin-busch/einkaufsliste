<?php
declare(strict_types=1);
require __DIR__ . '/inc/bootstrap.php';
require __DIR__ . '/inc/layout.php';

$user = require_login();
page_header('Liste', 'liste');
?>
<div id="app" data-user-id="<?= (int)$user['id'] ?>">

    <!-- Artikel hinzufügen -->
    <div class="card shadow-sm mb-3 add-card">
        <div class="card-body p-2 p-sm-3">
            <form id="addForm" autocomplete="off">
                <div class="input-group input-group-lg">
                    <input type="text" class="form-control" id="addName" maxlength="100"
                           placeholder="Artikel hinzufügen …" aria-label="Artikelname" enterkeyhint="done">
                    <button class="btn btn-outline-secondary px-3" type="button" id="detailsToggle"
                            title="Details hinzufügen" aria-label="Details hinzufügen">✎</button>
                    <button class="btn btn-success px-3" type="submit" aria-label="Hinzufügen">+</button>
                </div>
                <input type="text" class="form-control mt-2 d-none" id="addDetails" maxlength="255"
                       placeholder="Details (Menge, Marke, …) – optional">
            </form>
            <div id="suggestions" class="suggestions mt-2"></div>
        </div>
    </div>

    <!-- Einkaufs-Steuerung -->
    <div id="purchaseBar" class="mb-3"></div>

    <!-- Offene Artikel -->
    <div id="openList" class="list-group shadow-sm mb-3"></div>
    <div id="emptyHint" class="text-center text-muted py-5 d-none">
        <div class="display-6">🎉</div>
        <p class="mt-2 mb-0">Die Liste ist leer.</p>
    </div>

    <!-- Erledigte Artikel -->
    <div id="doneWrap" class="d-none">
        <h2 class="h6 text-muted mt-4 mb-2">Im Wagen <span id="doneCount" class="badge text-bg-secondary"></span></h2>
        <div id="doneList" class="list-group opacity-75"></div>
    </div>

</div>
<?php page_footer(); ?>
