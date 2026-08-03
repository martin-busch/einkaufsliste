<?php
declare(strict_types=1);

date_default_timezone_set('Europe/Berlin');
mb_internal_encoding('UTF-8');

define('APP_ROOT', dirname(__DIR__));

// Noch nicht installiert? Dann zum Installations-Assistenten weiterleiten.
if (!is_file(APP_ROOT . '/config.php')) {
    if (is_file(APP_ROOT . '/install.php')) {
        header('Location: install.php');
        exit;
    }
    http_response_code(500);
    exit('config.php fehlt. Bitte install.php erneut hochladen und die Installation ausführen.');
}

$GLOBALS['app_config'] = require APP_ROOT . '/config.php';

function cfg(string $section, string $key): string|int
{
    return $GLOBALS['app_config'][$section][$key];
}

function app_url(string $path = ''): string
{
    return rtrim((string)cfg('app', 'url'), '/') . ($path !== '' ? '/' . ltrim($path, '/') : '');
}

/* ---------- Sicherheits-Header ---------- */

function send_security_headers(): void
{
    header('X-Content-Type-Options: nosniff');
    header('X-Frame-Options: DENY');
    header('Referrer-Policy: same-origin');
    header('Permissions-Policy: camera=(), microphone=(), geolocation=()');
    header("Content-Security-Policy: default-src 'self'; img-src 'self' data:; style-src 'self' 'unsafe-inline'; "
        . "script-src 'self'; connect-src 'self'; base-uri 'self'; form-action 'self'; frame-ancestors 'none'");
}

/* ---------- Session ---------- */

function start_session(): void
{
    if (session_status() === PHP_SESSION_ACTIVE) {
        return;
    }
    // Eigene Session-Ablage: das System-Verzeichnis wird vom OS-Cron schon nach
    // ~24 Minuten geleert und würde Nutzer ständig abmelden. Zugriff von außen
    // ist per sessions/.htaccess gesperrt.
    $sessDir = APP_ROOT . '/sessions';
    if (!is_dir($sessDir)) {
        @mkdir($sessDir, 0700, true);
    }
    if (is_dir($sessDir) && is_writable($sessDir)) {
        ini_set('session.save_path', $sessDir);
    }
    ini_set('session.gc_probability', '1');
    ini_set('session.gc_divisor', '100');
    ini_set('session.gc_maxlifetime', (string)(60 * 60 * 24 * 30));
    ini_set('session.use_strict_mode', '1');
    session_name('EINKAUFSESS');
    session_set_cookie_params([
        'lifetime' => 60 * 60 * 24 * 30,
        'path'     => '/',
        // HTTPS wird dringend empfohlen (PWA funktioniert nur damit); das
        // Secure-Flag folgt der tatsächlichen Verbindung, damit lokale
        // Testumgebungen ohne TLS nicht stillschweigend scheitern.
        'secure'   => !empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off',
        'httponly' => true,
        'samesite' => 'Lax',
    ]);
    session_start();
}

/* ---------- Datenbank ---------- */

function db(): PDO
{
    static $pdo = null;
    if ($pdo === null) {
        $dsn = 'mysql:host=' . cfg('db', 'host') . ';dbname=' . cfg('db', 'name') . ';charset=utf8mb4';
        $pdo = new PDO($dsn, (string)cfg('db', 'user'), (string)cfg('db', 'pass'), [
            PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
            PDO::ATTR_EMULATE_PREPARES   => false,
        ]);
    }
    return $pdo;
}

function now(): string
{
    return date('Y-m-d H:i:s');
}

/* ---------- Ausgabe ---------- */

function h(?string $s): string
{
    return htmlspecialchars((string)$s, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

function json_out(array $data, int $status = 200): never
{
    http_response_code($status);
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode($data, JSON_UNESCAPED_UNICODE);
    exit;
}

/* ---------- CSRF ---------- */

function csrf_token(): string
{
    if (empty($_SESSION['csrf'])) {
        $_SESSION['csrf'] = bin2hex(random_bytes(32));
    }
    return $_SESSION['csrf'];
}

function csrf_field(): string
{
    return '<input type="hidden" name="csrf" value="' . h(csrf_token()) . '">';
}

function csrf_valid(): bool
{
    $sent = $_POST['csrf'] ?? ($_SERVER['HTTP_X_CSRF_TOKEN'] ?? '');
    return !empty($_SESSION['csrf']) && is_string($sent) && hash_equals($_SESSION['csrf'], $sent);
}

function csrf_check(): void
{
    if (!csrf_valid()) {
        http_response_code(403);
        exit('Ungültiges oder fehlendes CSRF-Token. Bitte die Seite neu laden und erneut versuchen.');
    }
}

/* ---------- Auth ---------- */

function current_user(): ?array
{
    static $user = false;
    if ($user === false) {
        $user = null;
        if (!empty($_SESSION['uid'])) {
            $st = db()->prepare('SELECT id, username, name, email, image, is_admin, active FROM users WHERE id = ? AND active = 1');
            $st->execute([(int)$_SESSION['uid']]);
            $user = $st->fetch() ?: null;
        }
    }
    return $user;
}

function login_user(int $userId): void
{
    session_regenerate_id(true);
    $_SESSION['uid'] = $userId;
    $_SESSION['csrf'] = bin2hex(random_bytes(32));
}

function require_login(): array
{
    $u = current_user();
    if ($u === null) {
        header('Location: login.php');
        exit;
    }
    return $u;
}

function require_admin(): array
{
    $u = require_login();
    if ((int)$u['is_admin'] !== 1) {
        http_response_code(403);
        exit('Kein Zugriff.');
    }
    return $u;
}

/* ---------- Passwort-Token ---------- */

function create_password_token(int $userId): string
{
    $raw = bin2hex(random_bytes(32));
    $db  = db();
    $db->prepare('DELETE FROM password_tokens WHERE user_id = ?')->execute([$userId]);
    $db->prepare('INSERT INTO password_tokens (user_id, token_hash, expires_at, created_at) VALUES (?,?,?,?)')
       ->execute([$userId, hash('sha256', $raw), date('Y-m-d H:i:s', time() + 48 * 3600), now()]);
    return $raw;
}

/* ---------- Flash-Meldungen ---------- */

function flash_set(string $type, string $msg): void
{
    $_SESSION['flash'][] = ['type' => $type, 'msg' => $msg];
}

function flash_render(): string
{
    $out = '';
    foreach ($_SESSION['flash'] ?? [] as $f) {
        $out .= '<div class="alert alert-' . h($f['type']) . ' alert-dismissible fade show" role="alert">'
              . h($f['msg'])
              . '<button type="button" class="btn-close" data-bs-dismiss="alert" aria-label="Schließen"></button></div>';
    }
    unset($_SESSION['flash']);
    return $out;
}

send_security_headers();
start_session();
