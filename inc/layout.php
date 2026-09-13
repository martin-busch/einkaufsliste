<?php
declare(strict_types=1);

/**
 * Adresse eines eigenen Assets samt Versionskennung.
 *
 * Der Service Worker liefert alles unter /assets/ aus dem Cache aus. Ohne neue
 * Adresse bekäme ein bereits installiertes Gerät nach einem Update die alte
 * app.js zum neuen HTML – und die stolperte über Elemente, die es dort nicht
 * mehr gibt. Die Kennung muss mit der Liste in sw.js übereinstimmen.
 */
function asset(string $file): string
{
    return 'assets/' . $file . '?v=' . rawurlencode(APP_VERSION);
}

function page_header(string $title, string $active = '', bool $withNav = true): void
{
    $u = current_user();
    $appName = h((string)cfg('app', 'name'));
    echo '<!doctype html><html lang="de"><head><meta charset="utf-8">';
    echo '<meta name="viewport" content="width=device-width, initial-scale=1, viewport-fit=cover">';
    echo '<meta name="csrf" content="' . h(csrf_token()) . '">';
    echo '<meta name="theme-color" content="#16479e">';
    echo '<title>' . h($title) . ' – ' . $appName . '</title>';
    echo '<link rel="stylesheet" href="' . asset('bootstrap.min.css') . '">';
    echo '<link rel="stylesheet" href="' . asset('app.css') . '">';
    echo '<link rel="icon" type="image/png" href="assets/icon-192.png">';
    echo '<link rel="apple-touch-icon" href="assets/icon-192.png">';
    echo '<link rel="manifest" href="manifest.webmanifest">';
    echo '</head><body class="bg-body-tertiary">';

    if ($withNav && $u !== null) {
        $avatar = $u['image']
            ? '<img src="uploads/' . h($u['image']) . '" alt="" class="avatar me-1">'
            : '<span class="avatar avatar-initials me-1">' . h(mb_strtoupper(mb_substr($u['name'], 0, 1))) . '</span>';
        echo '<nav class="navbar navbar-expand navbar-dark bg-success sticky-top">';
        echo '<div class="container-fluid px-3">';
        echo '<a class="navbar-brand fw-semibold" href="index.php">🛒<span class="d-none d-sm-inline"> ' . $appName . '</span></a>';
        echo '<ul class="navbar-nav ms-auto align-items-center">';
        echo '<li class="nav-item"><a class="nav-link' . ($active === 'liste' ? ' active' : '') . '" href="index.php">Liste</a></li>';
        echo '<li class="nav-item"><a class="nav-link' . ($active === 'stats' ? ' active' : '') . '" href="stats.php">Statistik</a></li>';
        if ((int)$u['is_admin'] === 1) {
            echo '<li class="nav-item"><a class="nav-link' . ($active === 'admin' ? ' active' : '') . '" href="admin.php">Backend</a></li>';
        }
        echo '<li class="nav-item dropdown"><a class="nav-link dropdown-toggle d-flex align-items-center" href="#" data-bs-toggle="dropdown" aria-expanded="false">' . $avatar . '</a>';
        echo '<ul class="dropdown-menu dropdown-menu-end">';
        echo '<li><span class="dropdown-item-text small text-muted">' . h($u['name']) . '</span></li>';
        echo '<li><hr class="dropdown-divider"></li>';
        echo '<li><form method="post" action="logout.php">' . csrf_field() . '<button class="dropdown-item" type="submit">Abmelden</button></form></li>';
        echo '</ul></li>';
        echo '</ul></div></nav>';
    }
    echo '<main class="container-md app-main px-2 px-sm-3 py-3">';
    echo flash_render();
}

function page_footer(): void
{
    echo '</main>';
    echo '<script src="' . asset('bootstrap.bundle.min.js') . '"></script>';
    echo '<script src="' . asset('app.js') . '"></script>';
    echo '</body></html>';
}
