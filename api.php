<?php
declare(strict_types=1);
require __DIR__ . '/inc/bootstrap.php';

$user = current_user();
if ($user === null) {
    json_out(['ok' => false, 'error' => 'auth'], 401);
}

$action = (string)($_GET['action'] ?? '');
$isPost = $_SERVER['REQUEST_METHOD'] === 'POST';

if ($isPost) {
    if (!csrf_valid()) {
        json_out(['ok' => false, 'error' => 'csrf'], 403);
    }
    $input = json_decode(file_get_contents('php://input') ?: '[]', true);
    if (!is_array($input)) {
        $input = [];
    }
}

$db = db();

/** Aktiver (nicht beendeter) Einkauf oder null. */
function active_purchase(PDO $db): ?array
{
    $st = $db->query(
        'SELECT p.id, p.started_at, u.name AS started_by_name
           FROM purchases p JOIN users u ON u.id = p.started_by
          WHERE p.finished_at IS NULL ORDER BY p.id DESC LIMIT 1'
    );
    return $st->fetch() ?: null;
}

function state_payload(PDO $db): array
{
    $purchase = active_purchase($db);

    // Offene Artikel, sortiert nach typischer Einkaufsreihenfolge (Ø-Abhakposition
    // über alle bisherigen Einkäufe), neue/unbekannte Artikel nach Eintragsdatum unten.
    $open = $db->query(
        'SELECT li.id, a.name, li.details, ua.name AS added_by_name
           FROM list_items li
           JOIN articles a ON a.id = li.article_id
           JOIN users ua ON ua.id = li.added_by
           LEFT JOIN (
                SELECT article_id, AVG(check_pos) AS avg_pos
                  FROM list_items
                 WHERE purchase_id IS NOT NULL AND check_pos IS NOT NULL
                 GROUP BY article_id
           ) r ON r.article_id = li.article_id
          WHERE li.checked_at IS NULL
          ORDER BY COALESCE(r.avg_pos, 999999), li.added_at, li.id'
    )->fetchAll();

    // Kürzlich abgehakte: alles aus dem laufenden Einkauf bzw. außerhalb eines
    // Einkaufs abgehakte Artikel der letzten 8 Stunden.
    $st = $db->prepare(
        'SELECT li.id, a.name, li.details, uc.name AS checked_by_name
           FROM list_items li
           JOIN articles a ON a.id = li.article_id
           JOIN users uc ON uc.id = li.checked_by
          WHERE li.checked_at IS NOT NULL
            AND ( (? IS NOT NULL AND li.purchase_id = ?)
               OR (li.purchase_id IS NULL AND li.checked_at > ?) )
          ORDER BY li.checked_at DESC, li.id DESC'
    );
    $pid = $purchase ? (int)$purchase['id'] : null;
    $st->execute([$pid, $pid, date('Y-m-d H:i:s', time() - 8 * 3600)]);
    $done = $st->fetchAll();

    $payload = ['ok' => true, 'purchase' => $purchase, 'open' => $open, 'done' => $done];
    $payload['version'] = md5(json_encode($payload));
    return $payload;
}

switch ($action) {

    case 'state':
        json_out(state_payload($db));

    case 'suggest':
        $q = trim((string)($_GET['q'] ?? ''));
        $params = [];
        $where = '';
        if ($q !== '') {
            $where = 'AND a.name LIKE ?';
            $params[] = '%' . addcslashes(mb_substr($q, 0, 100), '%_\\') . '%';
        }
        $st = $db->prepare(
            "SELECT a.name,
                    (SELECT COUNT(*) FROM list_items x WHERE x.article_id = a.id AND x.checked_at IS NOT NULL) AS cnt
               FROM articles a
              WHERE a.id NOT IN (SELECT article_id FROM list_items WHERE checked_at IS NULL)
                    $where
              ORDER BY cnt DESC, a.name ASC
              LIMIT 12"
        );
        $st->execute($params);
        json_out(['ok' => true, 'suggestions' => $st->fetchAll()]);

    case 'add':
        if (!$isPost) json_out(['ok' => false], 405);
        $name = trim((string)($input['name'] ?? ''));
        $details = trim((string)($input['details'] ?? ''));
        if ($name === '' || mb_strlen($name) > 100) {
            json_out(['ok' => false, 'error' => 'Bitte einen Artikelnamen mit max. 100 Zeichen angeben.'], 422);
        }
        $details = mb_substr($details, 0, 255);

        $st = $db->prepare('SELECT id FROM articles WHERE name = ?');
        $st->execute([$name]);
        $articleId = $st->fetchColumn();
        if ($articleId === false) {
            $db->prepare('INSERT INTO articles (name, created_at) VALUES (?,?)')->execute([$name, now()]);
            $articleId = (int)$db->lastInsertId();
        } else {
            $articleId = (int)$articleId;
        }

        // Steht der Artikel schon offen auf der Liste? Dann ggf. nur Details ergänzen.
        $st = $db->prepare('SELECT id FROM list_items WHERE article_id = ? AND checked_at IS NULL LIMIT 1');
        $st->execute([$articleId]);
        $existing = $st->fetchColumn();
        if ($existing !== false) {
            if ($details !== '') {
                $db->prepare('UPDATE list_items SET details = ? WHERE id = ?')->execute([$details, (int)$existing]);
            }
            json_out(state_payload($db));
        }

        $db->prepare('INSERT INTO list_items (article_id, details, added_by, added_at) VALUES (?,?,?,?)')
           ->execute([$articleId, $details !== '' ? $details : null, (int)$user['id'], now()]);
        json_out(state_payload($db));

    case 'check':
        if (!$isPost) json_out(['ok' => false], 405);
        $id = (int)($input['id'] ?? 0);
        $db->beginTransaction();
        try {
            $st = $db->prepare('SELECT id FROM list_items WHERE id = ? AND checked_at IS NULL FOR UPDATE');
            $st->execute([$id]);
            if ($st->fetchColumn() === false) {
                $db->rollBack();
                json_out(state_payload($db));
            }
            $purchase = active_purchase($db);
            $pid = null;
            $pos = null;
            if ($purchase !== null) {
                $pid = (int)$purchase['id'];
                $st = $db->prepare('SELECT COALESCE(MAX(check_pos), 0) FROM list_items WHERE purchase_id = ? FOR UPDATE');
                $st->execute([$pid]);
                $pos = (int)$st->fetchColumn() + 1;
            }
            $db->prepare('UPDATE list_items SET checked_by = ?, checked_at = ?, purchase_id = ?, check_pos = ? WHERE id = ?')
               ->execute([(int)$user['id'], now(), $pid, $pos, $id]);
            $db->commit();
        } catch (Throwable $e) {
            $db->rollBack();
            throw $e;
        }
        json_out(state_payload($db));

    case 'uncheck':
        if (!$isPost) json_out(['ok' => false], 405);
        $id = (int)($input['id'] ?? 0);
        // Nur rückgängig machen, solange der zugehörige Einkauf nicht beendet ist.
        $st = $db->prepare(
            'SELECT li.id FROM list_items li
              LEFT JOIN purchases p ON p.id = li.purchase_id
             WHERE li.id = ? AND li.checked_at IS NOT NULL
               AND (li.purchase_id IS NULL OR p.finished_at IS NULL)'
        );
        $st->execute([$id]);
        if ($st->fetchColumn() !== false) {
            $db->prepare('UPDATE list_items SET checked_by = NULL, checked_at = NULL, purchase_id = NULL, check_pos = NULL WHERE id = ?')
               ->execute([$id]);
        }
        json_out(state_payload($db));

    case 'delete':
        if (!$isPost) json_out(['ok' => false], 405);
        $id = (int)($input['id'] ?? 0);
        $db->prepare('DELETE FROM list_items WHERE id = ? AND checked_at IS NULL')->execute([$id]);
        json_out(state_payload($db));

    case 'start_purchase':
        if (!$isPost) json_out(['ok' => false], 405);
        if (active_purchase($db) === null) {
            $db->prepare('INSERT INTO purchases (started_by, started_at) VALUES (?,?)')
               ->execute([(int)$user['id'], now()]);
        }
        json_out(state_payload($db));

    case 'finish_purchase':
        if (!$isPost) json_out(['ok' => false], 405);
        $purchase = active_purchase($db);
        if ($purchase !== null) {
            $db->prepare('UPDATE purchases SET finished_by = ?, finished_at = ? WHERE id = ?')
               ->execute([(int)$user['id'], now(), (int)$purchase['id']]);
        }
        json_out(state_payload($db));

    default:
        json_out(['ok' => false, 'error' => 'Unbekannte Aktion.'], 400);
}
