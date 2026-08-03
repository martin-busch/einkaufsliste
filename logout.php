<?php
declare(strict_types=1);
require __DIR__ . '/inc/bootstrap.php';

// Bei ungültigem/abgelaufenem Token nicht hart abbrechen, sondern nur umleiten –
// die Session ist in dem Fall ohnehin nicht mehr die des Formulars.
if ($_SERVER['REQUEST_METHOD'] === 'POST' && csrf_valid()) {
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
