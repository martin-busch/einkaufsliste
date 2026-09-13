<?php
declare(strict_types=1);
require_once __DIR__ . '/inc/bootstrap.php';
require_once __DIR__ . '/inc/layout.php';

$error = null;
$tokenRaw = (string)($_GET['token'] ?? $_POST['token'] ?? '');
$tokenRow = null;

if ($tokenRaw !== '' && preg_match('/^[a-f0-9]{64}$/', $tokenRaw)) {
    // Der Zusatz zu u.active lässt die Erst-Aktivierung (noch kein Passwort
    // gesetzt) unverändert zu, verhindert aber, dass ein absichtlich
    // deaktivierter Zugang sich über einen alten Link selbst reaktiviert.
    $st = db()->prepare(
        'SELECT t.id AS token_id, t.expires_at, u.id AS user_id, u.name, u.username
           FROM password_tokens t JOIN users u ON u.id = t.user_id
          WHERE t.token_hash = ? AND t.used_at IS NULL AND t.expires_at > ?
            AND (u.active = 1 OR u.pass_hash IS NULL)'
    );
    $st->execute([hash('sha256', $tokenRaw), now()]);
    $tokenRow = $st->fetch() ?: null;
}

if ($tokenRow === null) {
    page_header('Passwort setzen', '', false);
    echo '<div class="login-wrap mx-auto mt-5"><div class="alert alert-warning">'
       . 'Dieser Link ist ungültig oder abgelaufen. Bitte wende dich an die Person, die die Liste verwaltet, damit sie dir einen neuen Link schickt.'
       . '</div><a class="btn btn-outline-success" href="login.php">Zur Anmeldung</a></div>';
    page_footer();
    exit;
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $p1 = (string)($_POST['password'] ?? '');
    $p2 = (string)($_POST['password2'] ?? '');
    if (!csrf_valid()) {
        $error = 'Die Seite war zu lange geöffnet. Bitte sende das Formular jetzt einfach erneut ab.';
    } elseif (mb_strlen($p1) < 10) {
        $error = 'Das Passwort muss mindestens 10 Zeichen lang sein.';
    } elseif ($p1 !== $p2) {
        $error = 'Die beiden Passwörter stimmen nicht überein.';
    } else {
        $db = db();
        // Token zuerst entwerten: Der Vorbehalt used_at IS NULL sorgt dafür, dass
        // zwei parallel abgeschickte Formulare nicht beide ein Passwort setzen.
        $st = $db->prepare('UPDATE password_tokens SET used_at = ? WHERE id = ? AND used_at IS NULL');
        $st->execute([now(), (int)$tokenRow['token_id']]);
        if ($st->rowCount() !== 1) {
            $error = 'Dieser Link wurde bereits verwendet. Bitte melde dich mit dem neuen Passwort an.';
        } else {
            $db->prepare('UPDATE users SET pass_hash = ?, active = 1 WHERE id = ?')
               ->execute([password_hash($p1, PASSWORD_DEFAULT), (int)$tokenRow['user_id']]);
            flash_set('success', 'Passwort gespeichert – du kannst dich jetzt anmelden.');
            header('Location: login.php');
            exit;
        }
    }
}

page_header('Passwort setzen', '', false);
?>
<div class="login-wrap mx-auto">
    <div class="text-center mb-4 mt-4">
        <img src="assets/icon-192.png" alt="" width="72" height="72" class="rounded-4 shadow-sm">
        <h1 class="h4 mt-3 mb-0">Hallo <?= h($tokenRow['name']) ?>!</h1>
        <p class="text-muted small">Setze ein Passwort für den Benutzer <strong><?= h($tokenRow['username']) ?></strong></p>
    </div>
    <div class="card shadow-sm">
        <div class="card-body p-4">
            <?php if ($error !== null): ?>
                <div class="alert alert-danger py-2"><?= h($error) ?></div>
            <?php endif; ?>
            <form method="post" action="set-password.php">
                <?= csrf_field() ?>
                <input type="hidden" name="token" value="<?= h($tokenRaw) ?>">
                <div class="mb-3">
                    <label class="form-label" for="password">Neues Passwort <span class="text-muted small">(mind. 10 Zeichen)</span></label>
                    <input class="form-control form-control-lg" type="password" id="password" name="password"
                           required minlength="10" autocomplete="new-password" autofocus>
                </div>
                <div class="mb-4">
                    <label class="form-label" for="password2">Passwort wiederholen</label>
                    <input class="form-control form-control-lg" type="password" id="password2" name="password2"
                           required minlength="10" autocomplete="new-password">
                </div>
                <button class="btn btn-success btn-lg w-100" type="submit">Passwort speichern</button>
            </form>
        </div>
    </div>
</div>
<?php page_footer(); ?>
