<?php
declare(strict_types=1);
require_once __DIR__ . '/inc/bootstrap.php';
require_once __DIR__ . '/inc/layout.php';

if (current_user() !== null) {
    header('Location: index.php');
    exit;
}

/**
 * Vergleichs-Hash für Anmeldeversuche mit unbekanntem Benutzernamen: Ohne ihn
 * käme die Antwort messbar früher zurück als bei einem echten Konto und verriete
 * damit, welche Konten es gibt. Das Ergebnis wird verworfen, der zugehörige
 * Klartext ist bedeutungslos – wichtig ist allein die Rechenzeit.
 *
 * Der Kostenfaktor muss deshalb dem von PASSWORD_DEFAULT entsprechen. Seit
 * PHP 8.4 vergibt bcrypt standardmäßig 12 statt 10; da login.php außerdem jedes
 * Passwort beim Anmelden per password_needs_rehash() nachzieht, laufen echte
 * Konten dort. Bei einem künftigen PHP-Sprung diesen Wert mitziehen.
 */
const DUMMY_HASH = '$2y$12$N9qo8uLOickgx2ZMRZoMyeIjZAgcfl7p92ldGxad68LJZdL17lhWy';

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

    // Protokolliert wird der auf die Spaltenbreite gekürzte Wert – die Abfragen
    // müssen denselben Ausschnitt benutzen, sonst greift das Limit bei langen
    // Mailadressen (users.email ist VARCHAR(190)) überhaupt nicht.
    $userKey = mb_substr($username, 0, 50);
    $since   = date('Y-m-d H:i:s', time() - 900);

    $db->prepare('DELETE FROM login_attempts WHERE attempted_at < ?')->execute([date('Y-m-d H:i:s', time() - 86400)]);

    // Zwei getrennte Zähler statt einer ODER-Verknüpfung:
    //  * Die IP-Sperre greift erst spät, weil sich der ganze Haushalt hinter dem
    //    Router eine öffentliche IP teilt – ein Vertipper darf nicht alle aussperren.
    //  * Auf den bloßen Benutzernamen wird NICHT gesperrt. Sonst könnte jeder ein
    //    fremdes Konto mutwillig dauerhaft aussperren, indem er achtmal rät.
    $st = $db->prepare('SELECT COUNT(*) FROM login_attempts WHERE success = 0 AND attempted_at > ? AND ip = ?');
    $st->execute([$since, $ip]);
    $ipFailures = (int)$st->fetchColumn();

    $st = $db->prepare('SELECT COUNT(*) FROM login_attempts WHERE success = 0 AND attempted_at > ? AND username = ? AND ip = ?');
    $st->execute([$since, $userKey, $ip]);
    $pairFailures = (int)$st->fetchColumn();

    if ($ipFailures >= 25 || $pairFailures >= 8) {
        $error = 'Zu viele Fehlversuche. Bitte warte 15 Minuten und versuche es erneut.';
    } elseif ($username === '' || $password === '') {
        $error = 'Bitte Benutzername und Passwort eingeben.';
    } else {
        // Statt einer Sperre bremst ein wachsender Wartezeit-Aufschlag verteiltes
        // Raten auf ein einzelnes Konto aus, ohne dessen Besitzer auszusperren.
        $st = $db->prepare('SELECT COUNT(*) FROM login_attempts WHERE success = 0 AND attempted_at > ? AND username = ?');
        $st->execute([$since, $userKey]);
        usleep(min((int)$st->fetchColumn(), 10) * 200000);

        $st = $db->prepare('SELECT * FROM users WHERE username = ? OR email = ?');
        $st->execute([$username, $username]);
        $user = $st->fetch();

        if ($user && $user['pass_hash'] !== null) {
            // Erst rechnen, dann bewerten: Stünde die active-Prüfung vorn, wäre
            // die Antwort bei deaktivierten Konten um die volle bcrypt-Rechenzeit
            // schneller – und genau daran ließen sie sich erkennen.
            $pwOk = password_verify($password, $user['pass_hash']);
            $ok = $pwOk && (int)$user['active'] === 1;
        } else {
            // Ohne Treffer trotzdem einmal prüfen: Sonst verrät die Antwortzeit,
            // welche Benutzernamen es gibt. Das Ergebnis wird verworfen.
            password_verify($password, DUMMY_HASH);
            $ok = false;
        }

        $db->prepare('INSERT INTO login_attempts (username, ip, success, attempted_at) VALUES (?,?,?,?)')
           ->execute([$userKey, $ip, $ok ? 1 : 0, now()]);

        if ($ok) {
            // Geglückte Anmeldung räumt die eigenen Fehlversuche weg, damit ein
            // vergessenes Passwort nicht 15 Minuten nachhallt.
            $db->prepare('DELETE FROM login_attempts WHERE success = 0 AND (username = ? OR ip = ?)')
               ->execute([$userKey, $ip]);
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
