<?php
declare(strict_types=1);

/**
 * Installations-Assistent der Einkaufsliste.
 *
 * Selbstständige Datei ohne weitere Abhängigkeiten: prüft die Server-
 * Voraussetzungen, fragt Datenbank-, Mail- und Admin-Daten ab, legt die
 * Tabellen an, schreibt config.php und löscht sich danach selbst.
 *
 * Nach erfolgreicher Installation darf diese Datei NICHT auf dem Server
 * verbleiben (sie versucht, sich selbst zu löschen und meldet, falls das
 * nicht klappt).
 */

// install.php läuft bewusst ohne inc/bootstrap.php – die Version steht daher hier
// noch einmal separat und muss bei einem Release mitgezogen werden.
const APP_VERSION = '1.1.1';
// PHP 8.1 ist seit dem 31.12.2025 End of Life, 8.2 erhält nur noch bis Ende 2026
// Sicherheitsupdates. 8.3 ist die älteste Version, die noch gepflegt wird – und
// bei allen gängigen Hostern ohne Aufpreis wählbar.
const MIN_PHP = '8.3.0';

header('X-Content-Type-Options: nosniff');
header('X-Frame-Options: DENY');
header('Referrer-Policy: same-origin');

// Bereits installiert? Dann keinerlei Aktionen mehr zulassen.
if (is_file(__DIR__ . '/config.php')) {
    http_response_code(403);
    header('Content-Type: text/html; charset=utf-8');
    exit('<!doctype html><meta charset="utf-8"><title>Bereits installiert</title>'
        . '<p style="font-family:sans-serif;max-width:40em;margin:3em auto">Die Einkaufsliste ist bereits installiert. '
        . 'Aus Sicherheitsgründen tut dieses Skript jetzt nichts mehr &ndash; bitte lösche <code>install.php</code> vom Server. '
        . 'Für eine Neuinstallation zuerst <code>config.php</code> löschen.</p>');
}

session_name('EINKAUFINSTALL');
session_start();
if (empty($_SESSION['csrf'])) {
    $_SESSION['csrf'] = bin2hex(random_bytes(32));
}

function h(?string $s): string
{
    return htmlspecialchars((string)$s, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

function is_https(): bool
{
    return (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off')
        || (($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '') === 'https');
}

/** Basis-URL der Installation aus dem Request ableiten (als Vorschlag im Formular). */
function detect_url(): string
{
    $scheme = is_https() ? 'https' : 'http';
    $host = (string)($_SERVER['HTTP_HOST'] ?? 'example.org');
    $path = rtrim(str_replace('\\', '/', dirname((string)($_SERVER['SCRIPT_NAME'] ?? '/'))), '/');
    return $scheme . '://' . $host . $path;
}

/** Server-Voraussetzungen prüfen; liefert [ok(bool), label, detail] je Prüfung. */
function check_requirements(): array
{
    $checks = [];
    $checks[] = [version_compare(PHP_VERSION, MIN_PHP, '>='), 'PHP ≥ ' . MIN_PHP, 'gefunden: ' . PHP_VERSION];
    foreach (['pdo_mysql' => 'MySQL/MariaDB-Anbindung', 'gd' => 'Bildverarbeitung (Profilbilder)',
              'mbstring' => 'UTF-8-Textverarbeitung', 'fileinfo' => 'Upload-Prüfung',
              'openssl' => 'TLS für Mailversand'] as $ext => $why) {
        $checks[] = [extension_loaded($ext), "PHP-Erweiterung „{$ext}“", $why];
    }
    $checks[] = [is_writable(__DIR__), 'Hauptverzeichnis beschreibbar', 'zum Anlegen der config.php'];
    foreach (['uploads', 'sessions'] as $dir) {
        $p = __DIR__ . '/' . $dir;
        $ok = is_dir($p) ? is_writable($p) : @mkdir($p, 0700, true);
        $checks[] = [(bool)$ok, "Verzeichnis „{$dir}/“ beschreibbar", ''];
    }
    return $checks;
}

/** Alle Tabellen anlegen (idempotent). */
function create_schema(PDO $db): void
{
    $db->exec("
        CREATE TABLE IF NOT EXISTS users (
            id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
            username VARCHAR(50) NOT NULL UNIQUE,
            name VARCHAR(100) NOT NULL,
            email VARCHAR(190) NOT NULL UNIQUE,
            image VARCHAR(120) DEFAULT NULL,
            pass_hash VARCHAR(255) DEFAULT NULL,
            is_admin TINYINT(1) NOT NULL DEFAULT 0,
            active TINYINT(1) NOT NULL DEFAULT 0,
            created_at DATETIME NOT NULL
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
    ");
    $db->exec("
        CREATE TABLE IF NOT EXISTS password_tokens (
            id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
            user_id INT UNSIGNED NOT NULL,
            token_hash CHAR(64) NOT NULL,
            expires_at DATETIME NOT NULL,
            used_at DATETIME DEFAULT NULL,
            created_at DATETIME NOT NULL,
            INDEX idx_token (token_hash),
            CONSTRAINT fk_pt_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
    ");
    $db->exec("
        CREATE TABLE IF NOT EXISTS articles (
            id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
            name VARCHAR(100) NOT NULL UNIQUE,
            created_at DATETIME NOT NULL
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
    ");
    $db->exec("
        CREATE TABLE IF NOT EXISTS purchases (
            id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
            started_by INT UNSIGNED NOT NULL,
            started_at DATETIME NOT NULL,
            finished_by INT UNSIGNED DEFAULT NULL,
            finished_at DATETIME DEFAULT NULL,
            CONSTRAINT fk_p_start FOREIGN KEY (started_by) REFERENCES users(id),
            CONSTRAINT fk_p_finish FOREIGN KEY (finished_by) REFERENCES users(id)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
    ");
    $db->exec("
        CREATE TABLE IF NOT EXISTS list_items (
            id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
            article_id INT UNSIGNED NOT NULL,
            details VARCHAR(255) DEFAULT NULL,
            added_by INT UNSIGNED NOT NULL,
            added_at DATETIME NOT NULL,
            checked_by INT UNSIGNED DEFAULT NULL,
            checked_at DATETIME DEFAULT NULL,
            purchase_id INT UNSIGNED DEFAULT NULL,
            check_pos INT UNSIGNED DEFAULT NULL,
            INDEX idx_checked (checked_at),
            INDEX idx_article (article_id),
            INDEX idx_purchase (purchase_id),
            CONSTRAINT fk_li_article FOREIGN KEY (article_id) REFERENCES articles(id),
            CONSTRAINT fk_li_added FOREIGN KEY (added_by) REFERENCES users(id),
            CONSTRAINT fk_li_checked FOREIGN KEY (checked_by) REFERENCES users(id),
            CONSTRAINT fk_li_purchase FOREIGN KEY (purchase_id) REFERENCES purchases(id)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
    ");
    $db->exec("
        CREATE TABLE IF NOT EXISTS login_attempts (
            id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
            username VARCHAR(50) NOT NULL,
            ip VARCHAR(45) NOT NULL,
            success TINYINT(1) NOT NULL DEFAULT 0,
            attempted_at DATETIME NOT NULL,
            INDEX idx_user_time (username, attempted_at),
            INDEX idx_ip_time (ip, attempted_at)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
    ");
}

$checks = check_requirements();
$checksOk = !in_array(false, array_column($checks, 0), true);

$errors = [];
$done = false;
$selfDeleted = false;

// Eingaben (für Wiederanzeige nach Fehlern); Passwörter werden nie zurückgegeben.
$in = [
    'app_name'  => trim((string)($_POST['app_name'] ?? 'Einkaufsliste')),
    'app_url'   => trim((string)($_POST['app_url'] ?? detect_url())),
    'db_host'   => trim((string)($_POST['db_host'] ?? 'localhost')),
    'db_name'   => trim((string)($_POST['db_name'] ?? '')),
    'db_user'   => trim((string)($_POST['db_user'] ?? '')),
    'smtp_host' => trim((string)($_POST['smtp_host'] ?? '')),
    'smtp_port' => trim((string)($_POST['smtp_port'] ?? '587')),
    'smtp_user' => trim((string)($_POST['smtp_user'] ?? '')),
    'smtp_from' => trim((string)($_POST['smtp_from'] ?? '')),
    'smtp_from_name' => trim((string)($_POST['smtp_from_name'] ?? 'Einkaufsliste')),
    'adm_name'  => trim((string)($_POST['adm_name'] ?? '')),
    'adm_user'  => trim((string)($_POST['adm_user'] ?? '')),
    'adm_email' => trim((string)($_POST['adm_email'] ?? '')),
];

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $dbPass   = (string)($_POST['db_pass'] ?? '');
    $smtpPass = (string)($_POST['smtp_pass'] ?? '');
    $admPass  = (string)($_POST['adm_pass'] ?? '');
    $admPass2 = (string)($_POST['adm_pass2'] ?? '');

    if (!hash_equals($_SESSION['csrf'], (string)($_POST['csrf'] ?? ''))) {
        $errors[] = 'Die Seite war zu lange geöffnet (Sitzung abgelaufen). Bitte das Formular erneut absenden.';
    }
    if (!$checksOk) {
        $errors[] = 'Es sind noch nicht alle Server-Voraussetzungen erfüllt (siehe oben).';
    }

    if ($in['app_name'] === '' || mb_strlen($in['app_name']) > 50) {
        $errors[] = 'Bitte einen App-Namen mit max. 50 Zeichen angeben.';
    }
    if (!preg_match('#^https?://[^\s]+$#', $in['app_url'])) {
        $errors[] = 'Bitte eine gültige Basis-URL angeben (beginnend mit http:// oder https://).';
    }
    if ($in['db_name'] === '' || $in['db_user'] === '') {
        $errors[] = 'Bitte Datenbankname und Datenbank-Benutzer angeben.';
    }
    $smtpWanted = $in['smtp_host'] !== '';
    if ($smtpWanted && (!filter_var($in['smtp_from'], FILTER_VALIDATE_EMAIL) || !ctype_digit($in['smtp_port']))) {
        $errors[] = 'SMTP: Bitte Absenderadresse und Port prüfen (oder alle SMTP-Felder leer lassen).';
    }
    if (!preg_match('/^[A-Za-z0-9ÄÖÜäöüß._-]{2,50}$/u', $in['adm_user'])) {
        $errors[] = 'Admin-Benutzername: 2–50 Zeichen, nur Buchstaben, Zahlen, Punkt, Minus, Unterstrich.';
    }
    if ($in['adm_name'] === '' || mb_strlen($in['adm_name']) > 100) {
        $errors[] = 'Bitte einen Admin-Anzeigenamen (max. 100 Zeichen) angeben.';
    }
    if (!filter_var($in['adm_email'], FILTER_VALIDATE_EMAIL)) {
        $errors[] = 'Bitte eine gültige Admin-Mailadresse angeben.';
    }
    if (mb_strlen($admPass) < 10) {
        $errors[] = 'Das Admin-Passwort muss mindestens 10 Zeichen lang sein.';
    } elseif ($admPass !== $admPass2) {
        $errors[] = 'Die beiden Admin-Passwörter stimmen nicht überein.';
    }

    $db = null;
    if (!$errors) {
        try {
            $db = new PDO(
                'mysql:host=' . $in['db_host'] . ';dbname=' . $in['db_name'] . ';charset=utf8mb4',
                $in['db_user'],
                $dbPass,
                [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_EMULATE_PREPARES => false]
            );
        } catch (PDOException $e) {
            $errors[] = 'Datenbankverbindung fehlgeschlagen: ' . $e->getMessage();
        }
    }

    if (!$errors && $db !== null) {
        try {
            create_schema($db);

            // Admin anlegen (aktiv, Passwort direkt gesetzt – kein Mailversand nötig)
            $st = $db->prepare('SELECT COUNT(*) FROM users WHERE username = ? OR email = ?');
            $st->execute([$in['adm_user'], $in['adm_email']]);
            if ((int)$st->fetchColumn() === 0) {
                $db->prepare('INSERT INTO users (username, name, email, is_admin, active, pass_hash, created_at) VALUES (?,?,?,1,1,?,?)')
                   ->execute([$in['adm_user'], $in['adm_name'], $in['adm_email'],
                              password_hash($admPass, PASSWORD_DEFAULT), date('Y-m-d H:i:s')]);
            }

            $config = [
                'db' => [
                    'host' => $in['db_host'],
                    'name' => $in['db_name'],
                    'user' => $in['db_user'],
                    'pass' => $dbPass,
                ],
                'smtp' => [
                    'host' => $in['smtp_host'],
                    'port' => (int)($in['smtp_port'] !== '' ? $in['smtp_port'] : 587),
                    'user' => $in['smtp_user'],
                    'pass' => $smtpPass,
                    'from' => $in['smtp_from'],
                    'from_name' => $in['smtp_from_name'] !== '' ? $in['smtp_from_name'] : $in['app_name'],
                ],
                'app' => [
                    'url'  => rtrim($in['app_url'], '/'),
                    'name' => $in['app_name'],
                ],
            ];
            $php = "<?php\n// Zentrale Konfiguration – von install.php erzeugt, von inc/bootstrap.php geladen.\n"
                 . "// Direktzugriff ist per .htaccess gesperrt; die Datei gibt zudem nichts aus.\n"
                 . 'return ' . var_export($config, true) . ";\n";
            if (file_put_contents(__DIR__ . '/config.php', $php, LOCK_EX) === false) {
                throw new RuntimeException('config.php konnte nicht geschrieben werden.');
            }

            $done = true;
            $selfDeleted = @unlink(__FILE__);
            session_destroy();
        } catch (Throwable $e) {
            $errors[] = 'Installation fehlgeschlagen: ' . $e->getMessage();
        }
    }
}

header('Content-Type: text/html; charset=utf-8');
?>
<!doctype html>
<html lang="de">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Einkaufsliste <?= h(APP_VERSION) ?> – Installation</title>
    <link rel="stylesheet" href="assets/bootstrap.min.css">
    <link rel="stylesheet" href="assets/app.css">
</head>
<body class="bg-body-tertiary">
<main class="container-md px-2 px-sm-3 py-4" style="max-width:760px">
    <div class="text-center mb-4">
        <img src="assets/icon-192.png" alt="" width="72" height="72" class="rounded-4 shadow-sm">
        <h1 class="h3 mt-3 mb-0">Einkaufsliste <?= h(APP_VERSION) ?> installieren</h1>
        <p class="text-muted">Ein Formular, dann ist alles eingerichtet.</p>
    </div>

<?php if ($done): ?>
    <div class="alert alert-success">
        <strong>Installation abgeschlossen!</strong> Datenbanktabellen und Admin-Konto wurden angelegt,
        die Konfiguration wurde in <code>config.php</code> gespeichert.
    </div>
    <?php if ($selfDeleted): ?>
        <div class="alert alert-secondary">Diese Installationsdatei hat sich selbst vom Server gelöscht.</div>
    <?php else: ?>
        <div class="alert alert-warning"><strong>Wichtig:</strong> Bitte lösche jetzt die Datei
        <code>install.php</code> vom Server – das automatische Löschen war nicht möglich.</div>
    <?php endif; ?>
    <a class="btn btn-success btn-lg" href="login.php">Zur Anmeldung</a>
<?php else: ?>

    <div class="card shadow-sm mb-4">
        <div class="card-header bg-body">1&nbsp;·&nbsp;Server-Voraussetzungen</div>
        <ul class="list-group list-group-flush">
            <?php foreach ($checks as [$ok, $label, $detail]): ?>
                <li class="list-group-item d-flex justify-content-between align-items-center">
                    <span><?= $ok ? '✅' : '❌' ?> <?= h($label) ?></span>
                    <span class="small text-muted"><?= h($detail) ?></span>
                </li>
            <?php endforeach; ?>
            <li class="list-group-item d-flex justify-content-between align-items-center">
                <span><?= is_https() ? '✅' : '⚠️' ?> HTTPS</span>
                <span class="small text-muted"><?= is_https() ? 'aktiv' : 'dringend empfohlen – ohne HTTPS keine App-Installation (PWA) möglich' ?></span>
            </li>
        </ul>
    </div>

    <?php foreach ($errors as $e): ?>
        <div class="alert alert-danger py-2"><?= h($e) ?></div>
    <?php endforeach; ?>

    <form method="post" action="install.php" autocomplete="off">
        <input type="hidden" name="csrf" value="<?= h($_SESSION['csrf']) ?>">

        <div class="card shadow-sm mb-4">
            <div class="card-header bg-body">2&nbsp;·&nbsp;App</div>
            <div class="card-body row g-3">
                <div class="col-12 col-md-5">
                    <label class="form-label" for="app_name">Name der Liste</label>
                    <input class="form-control" type="text" id="app_name" name="app_name" required maxlength="50"
                           value="<?= h($in['app_name']) ?>">
                    <div class="form-text">Erscheint in Überschrift und Mails, z.&nbsp;B. „Familie Muster“.</div>
                </div>
                <div class="col-12 col-md-7">
                    <label class="form-label" for="app_url">Basis-URL</label>
                    <input class="form-control" type="url" id="app_url" name="app_url" required
                           value="<?= h($in['app_url']) ?>">
                    <div class="form-text">Adresse, unter der die App erreichbar ist (für Links in Mails).</div>
                </div>
            </div>
        </div>

        <div class="card shadow-sm mb-4">
            <div class="card-header bg-body">3&nbsp;·&nbsp;Datenbank (MySQL/MariaDB)</div>
            <div class="card-body row g-3">
                <div class="col-12 col-md-6">
                    <label class="form-label" for="db_host">Host</label>
                    <input class="form-control" type="text" id="db_host" name="db_host" required
                           value="<?= h($in['db_host']) ?>">
                </div>
                <div class="col-12 col-md-6">
                    <label class="form-label" for="db_name">Datenbankname</label>
                    <input class="form-control" type="text" id="db_name" name="db_name" required
                           value="<?= h($in['db_name']) ?>">
                </div>
                <div class="col-12 col-md-6">
                    <label class="form-label" for="db_user">Benutzer</label>
                    <input class="form-control" type="text" id="db_user" name="db_user" required
                           value="<?= h($in['db_user']) ?>">
                </div>
                <div class="col-12 col-md-6">
                    <label class="form-label" for="db_pass">Passwort</label>
                    <input class="form-control" type="password" id="db_pass" name="db_pass" autocomplete="new-password">
                </div>
                <div class="col-12 form-text">Die Datenbank muss bereits existieren (bei den meisten Hostern im Kundenmenü anlegbar). Tabellen legt der Assistent selbst an.</div>
            </div>
        </div>

        <div class="card shadow-sm mb-4">
            <div class="card-header bg-body">4&nbsp;·&nbsp;Mailversand (SMTP, optional)</div>
            <div class="card-body row g-3">
                <div class="col-12 form-text pt-0">
                    Für Aktivierungs- und Passwort-Reset-Mails. Kann leer bleiben – dann zeigt das Backend
                    die Aktivierungslinks zum manuellen Weitergeben an.
                </div>
                <div class="col-12 col-md-8">
                    <label class="form-label" for="smtp_host">SMTP-Server</label>
                    <input class="form-control" type="text" id="smtp_host" name="smtp_host"
                           value="<?= h($in['smtp_host']) ?>" placeholder="z. B. mail.example.org">
                </div>
                <div class="col-12 col-md-4">
                    <label class="form-label" for="smtp_port">Port (STARTTLS)</label>
                    <input class="form-control" type="text" id="smtp_port" name="smtp_port" inputmode="numeric"
                           value="<?= h($in['smtp_port']) ?>">
                </div>
                <div class="col-12 col-md-6">
                    <label class="form-label" for="smtp_user">Benutzer</label>
                    <input class="form-control" type="text" id="smtp_user" name="smtp_user"
                           value="<?= h($in['smtp_user']) ?>">
                </div>
                <div class="col-12 col-md-6">
                    <label class="form-label" for="smtp_pass">Passwort</label>
                    <input class="form-control" type="password" id="smtp_pass" name="smtp_pass" autocomplete="new-password">
                </div>
                <div class="col-12 col-md-6">
                    <label class="form-label" for="smtp_from">Absenderadresse</label>
                    <input class="form-control" type="text" id="smtp_from" name="smtp_from"
                           value="<?= h($in['smtp_from']) ?>" placeholder="einkauf@example.org">
                </div>
                <div class="col-12 col-md-6">
                    <label class="form-label" for="smtp_from_name">Absendername</label>
                    <input class="form-control" type="text" id="smtp_from_name" name="smtp_from_name"
                           value="<?= h($in['smtp_from_name']) ?>">
                </div>
            </div>
        </div>

        <div class="card shadow-sm mb-4">
            <div class="card-header bg-body">5&nbsp;·&nbsp;Dein Admin-Konto</div>
            <div class="card-body row g-3">
                <div class="col-12 col-md-6">
                    <label class="form-label" for="adm_name">Anzeigename</label>
                    <input class="form-control" type="text" id="adm_name" name="adm_name" required maxlength="100"
                           value="<?= h($in['adm_name']) ?>">
                </div>
                <div class="col-12 col-md-6">
                    <label class="form-label" for="adm_user">Benutzername</label>
                    <input class="form-control" type="text" id="adm_user" name="adm_user" required maxlength="50"
                           value="<?= h($in['adm_user']) ?>">
                </div>
                <div class="col-12">
                    <label class="form-label" for="adm_email">Mailadresse</label>
                    <input class="form-control" type="email" id="adm_email" name="adm_email" required maxlength="190"
                           value="<?= h($in['adm_email']) ?>">
                </div>
                <div class="col-12 col-md-6">
                    <label class="form-label" for="adm_pass">Passwort <span class="text-muted small">(mind. 10 Zeichen)</span></label>
                    <input class="form-control" type="password" id="adm_pass" name="adm_pass" required minlength="10"
                           autocomplete="new-password">
                </div>
                <div class="col-12 col-md-6">
                    <label class="form-label" for="adm_pass2">Passwort wiederholen</label>
                    <input class="form-control" type="password" id="adm_pass2" name="adm_pass2" required minlength="10"
                           autocomplete="new-password">
                </div>
            </div>
        </div>

        <button class="btn btn-success btn-lg w-100 mb-5" type="submit" <?= $checksOk ? '' : 'disabled' ?>>
            Jetzt installieren
        </button>
    </form>
<?php endif; ?>
</main>
</body>
</html>
