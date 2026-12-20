<?php
declare(strict_types=1);
require_once __DIR__ . '/inc/bootstrap.php';
require_once __DIR__ . '/inc/layout.php';
require_once __DIR__ . '/inc/mailer.php';

$admin = require_admin();
$db = db();

/** JPG validieren, neu kodieren (entfernt Metadaten/Schadcode) und verkleinert speichern. */
function store_user_image(array $file): ?string
{
    if (($file['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK) {
        return null;
    }
    if ($file['size'] > 8 * 1024 * 1024) {
        throw new RuntimeException('Das Bild ist zu groß (max. 8 MB).');
    }
    $finfo = new finfo(FILEINFO_MIME_TYPE);
    if ($finfo->file($file['tmp_name']) !== 'image/jpeg') {
        throw new RuntimeException('Bitte ein Bild im JPG-Format hochladen.');
    }
    // Vor dem Dekodieren die Maße prüfen: Ein wenige Kilobyte großes JPG kann
    // 30.000 × 30.000 Pixel beanspruchen und damit den PHP-Prozess umbringen.
    $size = @getimagesize($file['tmp_name']);
    if ($size === false) {
        throw new RuntimeException('Das Bild konnte nicht gelesen werden.');
    }
    if ((int)$size[0] * (int)$size[1] > 50_000_000) {
        throw new RuntimeException('Das Bild hat zu viele Bildpunkte (max. 50 Megapixel).');
    }
    $img = @imagecreatefromjpeg($file['tmp_name']);
    if ($img === false) {
        throw new RuntimeException('Das Bild konnte nicht gelesen werden.');
    }
    $w = imagesx($img);
    $h = imagesy($img);
    $side = min($w, $h);
    $dst = imagecreatetruecolor(256, 256);
    imagecopyresampled($dst, $img, 0, 0, intdiv($w - $side, 2), intdiv($h - $side, 2), 256, 256, $side, $side);
    $name = 'u_' . bin2hex(random_bytes(12)) . '.jpg';
    $written = imagejpeg($dst, APP_ROOT . '/uploads/' . $name, 85);
    // Kein imagedestroy(): Seit PHP 8.0 sind GD-Bilder Objekte und werden von
    // selbst freigegeben; seit PHP 8.5 ist die Funktion deprecated und würde bei
    // jedem Upload eine Meldung erzeugen. unset() gibt den Speicher sofort frei.
    unset($img, $dst);
    if (!$written) {
        throw new RuntimeException('Das Bild konnte nicht gespeichert werden.');
    }
    return $name;
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    // Formulare mit data-ajax schicken ajax=1 mit und bekommen JSON statt Redirect.
    $isAjax = ($_POST['ajax'] ?? '') === '1';
    if ($isAjax && !csrf_valid()) {
        json_out(['ok' => false, 'error' => 'csrf'], 403);
    }
    csrf_check();
    $do = (string)($_POST['do'] ?? '');
    try {
        if ($do === 'create') {
            $username = trim((string)($_POST['username'] ?? ''));
            $name     = trim((string)($_POST['name'] ?? ''));
            $email    = trim((string)($_POST['email'] ?? ''));
            if (!preg_match('/^[A-Za-z0-9ÄÖÜäöüß._-]{2,50}$/u', $username)) {
                throw new RuntimeException('Benutzername: 2–50 Zeichen, nur Buchstaben, Zahlen, Punkt, Minus, Unterstrich.');
            }
            if ($name === '' || mb_strlen($name) > 100) {
                throw new RuntimeException('Bitte einen Namen (max. 100 Zeichen) angeben.');
            }
            if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
                throw new RuntimeException('Bitte eine gültige Mailadresse angeben.');
            }
            $st = $db->prepare('SELECT COUNT(*) FROM users WHERE username = ? OR email = ?');
            $st->execute([$username, $email]);
            if ((int)$st->fetchColumn() > 0) {
                throw new RuntimeException('Benutzername oder Mailadresse ist bereits vergeben.');
            }
            $image = store_user_image($_FILES['image'] ?? []);
            $db->prepare('INSERT INTO users (username, name, email, image, is_admin, active, created_at) VALUES (?,?,?,?,0,0,?)')
               ->execute([$username, $name, $email, $image, now()]);
            $userId = (int)$db->lastInsertId();
            $token = create_password_token($userId);
            $newUser = ['name' => $name, 'username' => $username, 'email' => $email];
            if (send_password_mail($newUser, $token, false)) {
                flash_set('success', "Benutzer „{$name}“ angelegt. Die Aktivierungs-Mail wurde an {$email} gesendet.");
            } else {
                flash_set('warning', "Benutzer „{$name}“ angelegt, aber die Mail konnte NICHT gesendet werden. "
                    . 'Link zum Passwort-Setzen (bitte manuell weitergeben): '
                    . app_url('set-password.php') . '?token=' . $token);
            }
        } elseif ($do === 'reset') {
            $uid = (int)($_POST['user_id'] ?? 0);
            $st = $db->prepare('SELECT id, username, name, email, active, pass_hash FROM users WHERE id = ?');
            $st->execute([$uid]);
            $u = $st->fetch();
            if (!$u) {
                throw new RuntimeException('Benutzer nicht gefunden.');
            }
            // Ein Link für einen gesperrten Zugang würde beim Einlösen abgelehnt
            // (set-password.php reaktiviert bewusst niemanden). Dann lieber hier
            // klar sagen, statt eine Mail zu schicken, die ins Leere läuft.
            if ((int)$u['active'] !== 1 && $u['pass_hash'] !== null) {
                throw new RuntimeException("Der Zugang von „{$u['name']}“ ist deaktiviert. "
                    . 'Bitte zuerst aktivieren, dann den Passwort-Link senden.');
            }
            $token = create_password_token((int)$u['id']);
            if (send_password_mail($u, $token, true)) {
                flash_set('success', "Passwort-Reset-Mail an {$u['email']} gesendet.");
            } else {
                flash_set('warning', 'Mail konnte NICHT gesendet werden. Link bitte manuell weitergeben: '
                    . app_url('set-password.php') . '?token=' . $token);
            }
        } elseif ($do === 'setimage') {
            $uid = (int)($_POST['user_id'] ?? 0);
            $st = $db->prepare('SELECT id, name, image FROM users WHERE id = ?');
            $st->execute([$uid]);
            $u = $st->fetch();
            if (!$u) {
                throw new RuntimeException('Benutzer nicht gefunden.');
            }
            $image = store_user_image($_FILES['image'] ?? []);
            if ($image === null) {
                throw new RuntimeException('Bitte ein JPG-Bild auswählen.');
            }
            if ($u['image'] !== null && $u['image'] !== '' && basename($u['image']) === $u['image']) {
                @unlink(APP_ROOT . '/uploads/' . $u['image']);
            }
            $db->prepare('UPDATE users SET image = ? WHERE id = ?')->execute([$image, $uid]);
            flash_set('success', "Bild für „{$u['name']}“ gespeichert.");
        } elseif ($do === 'toggle') {
            $uid = (int)($_POST['user_id'] ?? 0);
            if ($uid === (int)$admin['id']) {
                throw new RuntimeException('Du kannst dich nicht selbst deaktivieren.');
            }
            $db->prepare('UPDATE users SET active = 1 - active WHERE id = ? AND is_admin = 0')->execute([$uid]);
            // Offene Passwort-Links nur entwerten, wenn der Zugang danach
            // wirklich gesperrt ist. Beim Aktivieren eines frisch angelegten
            // Benutzers würde das sonst genau den Link kaputt machen, den er
            // gerade per Mail bekommen hat.
            $st = $db->prepare('SELECT active FROM users WHERE id = ?');
            $st->execute([$uid]);
            if ((int)$st->fetchColumn() === 0) {
                $db->prepare('DELETE FROM password_tokens WHERE user_id = ?')->execute([$uid]);
            }
            flash_set('success', 'Status geändert.');
        } elseif ($do === 'art_rename') {
            $aid = (int)($_POST['article_id'] ?? 0);
            $name = trim((string)($_POST['name'] ?? ''));
            if ($name === '' || mb_strlen($name) > 100) {
                throw new RuntimeException('Bitte einen Artikelnamen mit max. 100 Zeichen angeben.');
            }
            $st = $db->prepare('SELECT id FROM articles WHERE name = ? AND id <> ?');
            $st->execute([$name, $aid]);
            if ($st->fetchColumn() !== false) {
                throw new RuntimeException("Es gibt bereits einen Artikel „{$name}“.");
            }
            $db->prepare('UPDATE articles SET name = ? WHERE id = ?')->execute([$name, $aid]);
            if ($isAjax) {
                json_out(['ok' => true]);
            }
            flash_set('success', 'Artikel umbenannt.');
        } elseif ($do === 'art_delete') {
            $aid = (int)($_POST['article_id'] ?? 0);
            $db->prepare('DELETE FROM list_items WHERE article_id = ?')->execute([$aid]);
            $db->prepare('DELETE FROM articles WHERE id = ?')->execute([$aid]);
            flash_set('success', 'Artikel samt zugehöriger Listeneinträge und Historie gelöscht.');
        } elseif ($do === 'reset_purchases') {
            // In einer Transaktion, damit ein Fremdschlüsselfehler nicht auf
            // halbem Weg einen widersprüchlichen Zustand hinterlässt.
            $db->beginTransaction();
            $db->exec('DELETE FROM list_items WHERE checked_at IS NOT NULL');
            $db->exec('DELETE FROM purchases');
            // Verschiebungen gehören zur Statistik („Wo gibt es was?“) und gehen mit.
            $db->exec('DELETE FROM item_moves');
            $db->commit();
            flash_set('success', 'Einkäufe und Statistik wurden zurückgesetzt. Artikel und die offenen Einträge aller Listen bleiben erhalten.');
        } elseif ($do === 'reset_all') {
            $db->beginTransaction();
            $db->exec('DELETE FROM list_items');
            $db->exec('DELETE FROM purchases');
            $db->exec('DELETE FROM item_moves');
            $db->exec('DELETE FROM articles');
            $db->commit();
            flash_set('success', 'App zurückgesetzt: alle Artikel, Listeneinträge und Einkäufe wurden gelöscht. Die Listen selbst bleiben bestehen.');
        }
    } catch (PDOException $e) {
        // PDOException erbt von RuntimeException – sie muss deshalb VOR dem
        // nächsten catch stehen, sonst landet der rohe SQL-Fehlertext samt
        // Tabellen- und Spaltennamen in der Oberfläche.
        if ($db->inTransaction()) {
            $db->rollBack();
        }
        error_log('Einkaufsliste Backend: ' . $e->getMessage());
        $msg = 'Die Aktion ist fehlgeschlagen. Bitte die Seite neu laden und es noch einmal versuchen.';
        if ($isAjax) {
            json_out(['ok' => false, 'error' => $msg], 500);
        }
        flash_set('danger', $msg);
    } catch (RuntimeException $e) {
        if ($isAjax) {
            json_out(['ok' => false, 'error' => $e->getMessage()], 422);
        }
        flash_set('danger', $e->getMessage());
    }
    header('Location: admin.php');
    exit;
}

$users = $db->query('SELECT id, username, name, email, image, is_admin, active, pass_hash IS NOT NULL AS has_pw FROM users ORDER BY name')->fetchAll();

$articles = $db->query(
    'SELECT a.id, a.name,
            COALESCE(SUM(li.checked_at IS NOT NULL), 0) AS bought,
            COALESCE(SUM(li.checked_at IS NULL), 0) AS open_now
       FROM articles a
       LEFT JOIN list_items li ON li.article_id = a.id
      GROUP BY a.id, a.name
      ORDER BY a.name'
)->fetchAll();

page_header('Backend', 'admin');
?>
<h1 class="h4 mb-3">Benutzerverwaltung</h1>

<div class="card shadow-sm mb-4">
    <div class="card-header bg-body">Neuen Benutzer anlegen</div>
    <div class="card-body">
        <form method="post" action="admin.php" enctype="multipart/form-data" class="row g-3">
            <?= csrf_field() ?>
            <input type="hidden" name="do" value="create">
            <div class="col-12 col-md-6">
                <label class="form-label" for="nu_username">Benutzername</label>
                <input class="form-control" type="text" id="nu_username" name="username" required maxlength="50">
            </div>
            <div class="col-12 col-md-6">
                <label class="form-label" for="nu_name">Name</label>
                <input class="form-control" type="text" id="nu_name" name="name" required maxlength="100">
            </div>
            <div class="col-12 col-md-6">
                <label class="form-label" for="nu_email">Mailadresse</label>
                <input class="form-control" type="email" id="nu_email" name="email" required maxlength="190">
            </div>
            <div class="col-12 col-md-6">
                <label class="form-label" for="nu_image">Bild (JPG, optional)</label>
                <input class="form-control" type="file" id="nu_image" name="image" accept=".jpg,.jpeg,image/jpeg">
            </div>
            <div class="col-12">
                <button class="btn btn-success" type="submit">Benutzer anlegen &amp; Mail senden</button>
            </div>
        </form>
    </div>
</div>

<div class="card shadow-sm">
    <div class="card-header bg-body">Benutzer</div>
    <div class="table-responsive">
        <table class="table table-hover align-middle mb-0 table-stack">
            <thead><tr><th></th><th>Name</th><th class="d-none d-md-table-cell">Mail</th><th>Status</th><th class="text-end">Aktionen</th></tr></thead>
            <tbody>
            <?php foreach ($users as $u): ?>
                <tr>
                    <td class="ps-3" style="width:44px">
                        <?php if ($u['image']): ?>
                            <img class="stat-avatar" src="uploads/<?= h($u['image']) ?>" alt="">
                        <?php else: ?>
                            <span class="stat-avatar d-inline-block text-center bg-success-subtle rounded-circle" style="line-height:28px"><?= h(mb_strtoupper(mb_substr($u['name'], 0, 1))) ?></span>
                        <?php endif; ?>
                    </td>
                    <td>
                        <div class="fw-semibold"><?= h($u['name']) ?> <?php if ($u['is_admin']): ?><span class="badge text-bg-success">Admin</span><?php endif; ?></div>
                        <div class="small text-muted"><?= h($u['username']) ?></div>
                    </td>
                    <td class="d-none d-md-table-cell small text-break cell-mail"><?= h($u['email']) ?></td>
                    <td>
                        <?php if ($u['active']): ?>
                            <span class="badge text-bg-success">aktiv</span>
                        <?php elseif (!$u['has_pw']): ?>
                            <span class="badge text-bg-warning">wartet auf Aktivierung</span>
                        <?php else: ?>
                            <span class="badge text-bg-secondary">deaktiviert</span>
                        <?php endif; ?>
                    </td>
                    <td class="pe-3 cell-actions cell-full">
                        <?php /* Feste Spaltenbreite statt nebeneinander laufender Formulare: Das
                                 native Dateifeld bringt eine eigene Mindestbreite mit und ließ die
                                 Tabelle sonst waagerecht aus dem Container laufen. */ ?>
                        <div class="d-flex flex-column gap-1 ms-auto" style="width:13.5rem;max-width:100%">
                            <form method="post" action="admin.php" class="m-0">
                                <?= csrf_field() ?>
                                <input type="hidden" name="do" value="reset">
                                <input type="hidden" name="user_id" value="<?= (int)$u['id'] ?>">
                                <button class="btn btn-sm btn-outline-secondary w-100" type="submit"
                                        title="Mail mit Link zum (neuen) Passwort senden">Passwort-Link senden</button>
                            </form>
                            <?php /* Dateifeld auf eigener Zeile: Das native Steuerelement
                                     zeigt Knopf und Dateinamen nebeneinander und wird sonst
                                     unleserlich abgeschnitten. */ ?>
                            <form method="post" action="admin.php" enctype="multipart/form-data"
                                  class="d-flex flex-column gap-1 m-0">
                                <?= csrf_field() ?>
                                <input type="hidden" name="do" value="setimage">
                                <input type="hidden" name="user_id" value="<?= (int)$u['id'] ?>">
                                <input class="form-control form-control-sm" style="min-width:0"
                                       type="file" name="image" accept=".jpg,.jpeg,image/jpeg"
                                       required aria-label="Neues Profilbild (JPG)">
                                <button class="btn btn-sm btn-outline-secondary w-100" type="submit">Bild speichern</button>
                            </form>
                            <?php if (!$u['is_admin']): ?>
                                <form method="post" action="admin.php" class="m-0">
                                    <?= csrf_field() ?>
                                    <input type="hidden" name="do" value="toggle">
                                    <input type="hidden" name="user_id" value="<?= (int)$u['id'] ?>">
                                    <button class="btn btn-sm btn-outline-<?= $u['active'] ? 'danger' : 'success' ?> w-100" type="submit">
                                        <?= $u['active'] ? 'Deaktivieren' : 'Aktivieren' ?>
                                    </button>
                                </form>
                            <?php endif; ?>
                        </div>
                    </td>
                </tr>
            <?php endforeach; ?>
            </tbody>
        </table>
    </div>
</div>

<div class="card shadow-sm mt-4">
    <div class="card-header bg-body d-flex justify-content-between align-items-center">
        <span>Artikeldatenbank <span class="badge text-bg-secondary"><?= count($articles) ?></span></span>
        <button class="btn btn-sm btn-outline-secondary" type="button"
                data-bs-toggle="collapse" data-bs-target="#articleList"
                aria-expanded="false" aria-controls="articleList">Anzeigen</button>
    </div>
    <div class="collapse" id="articleList">
        <?php if (!$articles): ?>
            <div class="card-body text-muted">Noch keine Artikel vorhanden.</div>
        <?php else: ?>
        <div class="table-responsive">
            <table class="table table-sm table-hover align-middle mb-0 table-stack">
                <thead><tr><th class="ps-3">Artikel</th><th class="text-center">gekauft</th><th class="text-end pe-3">Aktion</th></tr></thead>
                <tbody>
                <?php foreach ($articles as $a): ?>
                    <tr>
                        <td class="ps-3 cell-full">
                            <form method="post" action="admin.php" class="d-flex align-items-center gap-1" data-ajax>
                                <?= csrf_field() ?>
                                <input type="hidden" name="do" value="art_rename">
                                <input type="hidden" name="article_id" value="<?= (int)$a['id'] ?>">
                                <input class="form-control form-control-sm" type="text" name="name" required
                                       maxlength="100" value="<?= h($a['name']) ?>" aria-label="Artikelname">
                                <button class="btn btn-sm btn-outline-secondary" type="submit">Umbenennen</button>
                            </form>
                        </td>
                        <td class="text-center small text-muted text-nowrap">
                            <?= (int)$a['bought'] ?>×<?php if ((int)$a['open_now'] > 0): ?> <span class="badge text-bg-success">auf der Liste</span><?php endif; ?>
                        </td>
                        <td class="text-end pe-3 cell-push">
                            <form method="post" action="admin.php" class="d-inline"
                                  data-confirm="Artikel „<?= h($a['name']) ?>“ wirklich löschen? Auch seine Einkaufs-Historie (<?= (int)$a['bought'] ?>×) wird entfernt.">
                                <?= csrf_field() ?>
                                <input type="hidden" name="do" value="art_delete">
                                <input type="hidden" name="article_id" value="<?= (int)$a['id'] ?>">
                                <button class="btn btn-sm btn-outline-danger" type="submit">Löschen</button>
                            </form>
                        </td>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
        </div>
        <?php endif; ?>
    </div>
</div>

<div class="card shadow-sm mt-4 border-danger">
    <div class="card-header bg-body text-danger fw-semibold">Zurücksetzen</div>
    <div class="card-body">
        <div class="d-flex flex-column flex-sm-row justify-content-between align-items-sm-center gap-2 mb-3">
            <div>
                <div class="fw-semibold">Einkäufe zurücksetzen</div>
                <div class="small text-muted">Löscht alle Einkäufe und die Statistik. Artikeldatenbank und die offenen Einträge aller Listen bleiben erhalten; die gelernte Sortierung beginnt in jeder Liste von vorn.</div>
            </div>
            <form method="post" action="admin.php"
                  data-confirm="Wirklich ALLE Einkäufe und die gesamte Statistik löschen? Das kann nicht rückgängig gemacht werden.">
                <?= csrf_field() ?>
                <input type="hidden" name="do" value="reset_purchases">
                <button class="btn btn-outline-danger text-nowrap" type="submit">Einkäufe zurücksetzen</button>
            </form>
        </div>
        <hr>
        <div class="d-flex flex-column flex-sm-row justify-content-between align-items-sm-center gap-2">
            <div>
                <div class="fw-semibold">App zurücksetzen</div>
                <div class="small text-muted">Löscht Einkäufe, Statistik, die komplette Artikeldatenbank und die Einträge aller Listen. Benutzer und die Listen selbst bleiben erhalten.</div>
            </div>
            <form method="post" action="admin.php"
                  data-confirm="Wirklich die KOMPLETTE App zurücksetzen? Alle Artikel, Listeneinträge und Einkäufe werden unwiderruflich gelöscht.">
                <?= csrf_field() ?>
                <input type="hidden" name="do" value="reset_all">
                <button class="btn btn-danger text-nowrap" type="submit">App zurücksetzen</button>
            </form>
        </div>
    </div>
</div>

<p class="text-center small text-muted mt-4 mb-0">
    Einkaufsliste Version <?= h(APP_VERSION) ?> · PHP <?= h(PHP_VERSION) ?>
</p>
<?php page_footer(); ?>
