<?php
declare(strict_types=1);
require __DIR__ . '/inc/bootstrap.php';
require __DIR__ . '/inc/layout.php';

if (current_user() !== null) {
    header('Location: index.php');
    exit;
}

$error = null;

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!csrf_valid()) {
        // Passiert, wenn die Login-Seite lange offen lag und die Session serverseitig
        // abgelaufen ist. Kein harter Fehler: neues Token liegt jetzt im Formular.
        $error = 'Die Seite war zu lange geöffnet. Bitte versuche es jetzt einfach erneut.';
    } else {
    $username = trim((string)($_POST['username'] ?? ''));
    $password = (string)($_POST['password'] ?? '');
    $ip = (string)($_SERVER['REMOTE_ADDR'] ?? '');
    $db = db();

    // Aufräumen + Rate-Limit: max. 8 Fehlversuche pro Benutzername/IP in 15 Minuten
    $db->prepare('DELETE FROM login_attempts WHERE attempted_at < ?')->execute([date('Y-m-d H:i:s', time() - 86400)]);
    $st = $db->prepare('SELECT COUNT(*) FROM login_attempts WHERE success = 0 AND attempted_at > ? AND (username = ? OR ip = ?)');
    $st->execute([date('Y-m-d H:i:s', time() - 900), $username, $ip]);
    $failures = (int)$st->fetchColumn();

    if ($failures >= 8) {
        $error = 'Zu viele Fehlversuche. Bitte warte 15 Minuten und versuche es erneut.';
    } elseif ($username === '' || $password === '') {
        $error = 'Bitte Benutzername und Passwort eingeben.';
    } else {
        $st = $db->prepare('SELECT * FROM users WHERE username = ? OR email = ?');
        $st->execute([$username, $username]);
        $user = $st->fetch();
        $ok = $user && (int)$user['active'] === 1 && $user['pass_hash'] !== null
            && password_verify($password, $user['pass_hash']);

        $db->prepare('INSERT INTO login_attempts (username, ip, success, attempted_at) VALUES (?,?,?,?)')
           ->execute([mb_substr($username, 0, 50), $ip, $ok ? 1 : 0, now()]);

        if ($ok) {
            if (password_needs_rehash($user['pass_hash'], PASSWORD_DEFAULT)) {
                $db->prepare('UPDATE users SET pass_hash = ? WHERE id = ?')
                   ->execute([password_hash($password, PASSWORD_DEFAULT), (int)$user['id']]);
            }
            login_user((int)$user['id']);
            header('Location: index.php');
            exit;
        }
        $error = 'Anmeldung fehlgeschlagen. Bitte prüfe Benutzername und Passwort.';
    }
    }
}

page_header('Anmelden', '', false);
?>
<div class="login-wrap mx-auto">
    <div class="text-center mb-4 mt-4">
        <img src="assets/icon-192.png" alt="" width="72" height="72" class="rounded-4 shadow-sm">
        <h1 class="h4 mt-3 mb-0"><?= h((string)cfg('app', 'name')) ?></h1>
        <p class="text-muted small">Bitte melde dich an</p>
    </div>
    <div class="card shadow-sm">
        <div class="card-body p-4">
            <?php if ($error !== null): ?>
                <div class="alert alert-danger py-2"><?= h($error) ?></div>
            <?php endif; ?>
            <form method="post" action="login.php" autocomplete="on">
                <?= csrf_field() ?>
                <div class="mb-3">
                    <label class="form-label" for="username">Benutzername oder Mailadresse</label>
                    <input class="form-control form-control-lg" type="text" id="username" name="username"
                           required autofocus autocapitalize="none" autocomplete="username"
                           value="<?= h((string)($_POST['username'] ?? '')) ?>">
                </div>
                <div class="mb-4">
                    <label class="form-label" for="password">Passwort</label>
                    <input class="form-control form-control-lg" type="password" id="password" name="password"
                           required autocomplete="current-password">
                </div>
                <button class="btn btn-success btn-lg w-100" type="submit">Anmelden</button>
            </form>
        </div>
    </div>
</div>
<?php page_footer(); ?>
