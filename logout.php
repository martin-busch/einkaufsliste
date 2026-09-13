<?php
declare(strict_types=1);
require_once __DIR__ . '/inc/bootstrap.php';

// Abgemeldet wird bei jedem POST – auch ohne gültiges CSRF-Token. Ein veraltetes
// Token (Seite lag lange offen) darf nicht dazu führen, dass die Abmeldung
// stillschweigend ausbleibt und jemand angemeldet zurückbleibt, obwohl er auf
// „Abmelden“ getippt hat. Der Preis ist gering: Fremde Seiten könnten die
// Abmeldung auslösen – lästig, aber ohne Zugriff auf Daten.
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $_SESSION = [];
    if (ini_get('session.use_cookies')) {
        $p = session_get_cookie_params();
        setcookie(session_name(), '', [
            'expires' => time() - 42000, 'path' => $p['path'],
            'secure' => $p['secure'], 'httponly' => $p['httponly'], 'samesite' => $p['samesite'],
        ]);
    }
    session_destroy();
}
header('Location: login.php');
exit;
