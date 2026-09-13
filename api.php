<?php
declare(strict_types=1);
require_once __DIR__ . '/inc/bootstrap.php';

$user = current_user();
if ($user === null) {
    json_out(['ok' => false, 'error' => 'auth'], 401);
}

/**
 * Holt einen skalaren Wert aus einem Eingabefeld. Arrays und Objekte gelten als
 * leer – ohne diese Prüfung würde etwa `?action[]=x` oder `{"id":[1]}` einen
 * Cast auf einen unsinnigen Wert erzwingen und dabei auf einen fremden Datensatz
 * zeigen.
 */
function in_scalar(array $data, string $key): string
{
    $v = $data[$key] ?? null;
    return is_scalar($v) ? (string)$v : '';
}

$action = in_scalar($_GET, 'action');
$isPost = $_SERVER['REQUEST_METHOD'] === 'POST';
$input  = [];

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

/**
 * Wie lange abgehakte Artikel unter der Liste stehen bleiben, wenn niemand
 * aufräumt. Danach schließt die Einkaufsrunde von selbst ab, damit die Liste
 * der abgehakten Artikel nicht unbegrenzt wächst.
 */
const ROUND_TIMEOUT = 12 * 3600;

/**
 * Schließt alle Runden, in denen seit ROUND_TIMEOUT nichts mehr abgehakt wurde,
 * auf den Zeitpunkt des letzten Abhakens. Normalerweise ist höchstens eine Runde
 * offen; die Schleife räumt auch den seltenen Fall auf, dass zwei Geräte im
 * selben Moment die erste Runde eröffnet haben.
 */
function close_stale_rounds(PDO $db): void
{
    $rounds = $db->query(
        'SELECT p.id,
                COALESCE((SELECT MAX(li.checked_at) FROM list_items li WHERE li.purchase_id = p.id),
                         p.started_at) AS last_activity
           FROM purchases p
          WHERE p.finished_at IS NULL'
    )->fetchAll();

    $limit = time() - ROUND_TIMEOUT;
    foreach ($rounds as $r) {
        $last = strtotime((string)$r['last_activity']);
        if ($last !== false && $last < $limit) {
            // Der IS-NULL-Vorbehalt macht parallele Aufrufe unschädlich.
            $db->prepare('UPDATE purchases SET finished_at = ? WHERE id = ? AND finished_at IS NULL')
               ->execute([(string)$r['last_activity'], (int)$r['id']]);
        }
    }
}

/**
 * Runde, der neu abgehakte Artikel zugeschlagen werden – oder null, wenn keine läuft.
 *
 * Bewusst ohne FOR UPDATE: Ist keine Runde offen, gibt es gar keine Zeile zum
 * Sperren; InnoDB nähme stattdessen einen Gap-Lock, den zwei Transaktionen
 * gleichzeitig halten dürfen – die anschließenden INSERTs liefen dann in einen
 * Deadlock statt in eine saubere Reihenfolge. Der übrige Code kommt mit zwei
 * parallel eröffneten Runden zurecht (close_stale_rounds läuft über alle, die
 * Abgehakt-Liste zeigt alle offenen, „Aufräumen“ schließt alle).
 */
function current_round_id(PDO $db): ?int
{
    $id = $db->query('SELECT id FROM purchases WHERE finished_at IS NULL ORDER BY id DESC LIMIT 1')->fetchColumn();
    return $id === false ? null : (int)$id;
}

/**
 * Positionen einer Runde lückenlos auf 1..n bringen.
 *
 * Nötig nach dem Zurückholen eines Artikels: Sonst bliebe eine Lücke, und der
 * Artikel bekäme beim erneuten Abhaken MAX+1 – er rutschte also in der lernenden
 * Sortierung dauerhaft nach hinten, ausgerechnet weil sich jemand vertippt hat.
 */
function renumber_round(PDO $db, int $roundId): void
{
    $st = $db->prepare('SELECT id FROM list_items WHERE purchase_id = ? AND check_pos IS NOT NULL ORDER BY check_pos, id');
    $st->execute([$roundId]);
    $ids = $st->fetchAll(PDO::FETCH_COLUMN);
    $upd = $db->prepare('UPDATE list_items SET check_pos = ? WHERE id = ?');
    foreach ($ids as $i => $itemId) {
        $upd->execute([$i + 1, (int)$itemId]);
    }
}

function state_payload(PDO $db): array
{
    close_stale_rounds($db);

    // Offene Artikel, sortiert nach typischer Einkaufsreihenfolge (Ø-Abhakposition
    // über alle bisherigen Runden), neue/unbekannte Artikel nach Eintragsdatum unten.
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

    // Abgehakte Artikel der noch offenen Runde(n): stehen durchgestrichen unter
    // der Liste, bis jemand aufräumt oder ROUND_TIMEOUT abläuft.
    $done = $db->query(
        'SELECT li.id, a.name, li.details, uc.name AS checked_by_name
           FROM list_items li
           JOIN articles a ON a.id = li.article_id
           JOIN users uc ON uc.id = li.checked_by
           JOIN purchases p ON p.id = li.purchase_id
          WHERE li.checked_at IS NOT NULL AND p.finished_at IS NULL
          ORDER BY li.checked_at DESC, li.id DESC'
    )->fetchAll();

    $payload = ['ok' => true, 'open' => $open, 'done' => $done];
    $payload['version'] = md5((string)json_encode($payload));
    return $payload;
}

switch ($action) {

    case 'state':
        json_out(state_payload($db));

    case 'suggest':
        $q = trim(in_scalar($_GET, 'q'));
        $params = [];
        $where = '';
        if ($q !== '') {
            // Fluchtzeichen ausdrücklich festlegen: Unter der SQL-Betriebsart
            // NO_BACKSLASH_ESCAPES wäre der Backslash keins, und „%“ im
            // Suchbegriff würde zum Platzhalter. Erst das Fluchtzeichen selbst
            // verdoppeln, dann die Platzhalter maskieren.
            $where = "AND a.name LIKE ? ESCAPE '!'";
            $needle = str_replace(['!', '%', '_'], ['!!', '!%', '!_'], mb_substr($q, 0, 100));
            $params[] = '%' . $needle . '%';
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
        $name = trim(in_scalar($input, 'name'));
        $details = trim(in_scalar($input, 'details'));
        if ($name === '' || mb_strlen($name) > 100) {
            json_out(['ok' => false, 'error' => 'Bitte einen Artikelnamen mit max. 100 Zeichen angeben.'], 422);
        }
        // In die Artikeldatenbank wandert ausschließlich der Name. Details hängen
        // am einzelnen Listeneintrag und werden nie zu einem eigenen Artikel.
        $details = mb_substr($details, 0, 255);

        $st = $db->prepare('SELECT id FROM articles WHERE name = ?');
        $st->execute([$name]);
        $articleId = $st->fetchColumn();
        if ($articleId === false) {
            try {
                $db->prepare('INSERT INTO articles (name, created_at) VALUES (?,?)')->execute([$name, now()]);
                $articleId = (int)$db->lastInsertId();
            } catch (PDOException $e) {
                // Zwei Geräte haben denselben neuen Artikel im selben Moment
                // angelegt; articles.name ist UNIQUE. Dann gewinnt der zuerst
                // eingefügte Datensatz und wir arbeiten mit dessen ID weiter.
                $st->execute([$name]);
                $articleId = $st->fetchColumn();
                if ($articleId === false) {
                    throw $e;
                }
                $articleId = (int)$articleId;
            }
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
        $id = (int)in_scalar($input, 'id');
        // Bewusst VOR der Transaktion: Sonst hielte das Abhaken die Sperren auf
        // den abgelaufenen Runden bis zum Commit fest und koppelte zwei völlig
        // unabhängige Vorgänge aneinander.
        close_stale_rounds($db);
        $db->beginTransaction();
        try {
            $st = $db->prepare('SELECT id FROM list_items WHERE id = ? AND checked_at IS NULL FOR UPDATE');
            $st->execute([$id]);
            if ($st->fetchColumn() === false) {
                $db->rollBack();
                json_out(state_payload($db));
            }
            // Das erste Abhaken eröffnet die Runde – ohne Zutun des Nutzers.
            $roundId = current_round_id($db);
            if ($roundId === null) {
                $db->prepare('INSERT INTO purchases (started_by, started_at) VALUES (?,?)')
                   ->execute([(int)$user['id'], now()]);
                $roundId = (int)$db->lastInsertId();
            }
            $st = $db->prepare('SELECT COALESCE(MAX(check_pos), 0) FROM list_items WHERE purchase_id = ? FOR UPDATE');
            $st->execute([$roundId]);
            $pos = (int)$st->fetchColumn() + 1;

            $db->prepare('UPDATE list_items SET checked_by = ?, checked_at = ?, purchase_id = ?, check_pos = ? WHERE id = ?')
               ->execute([(int)$user['id'], now(), $roundId, $pos, $id]);
            $db->commit();
        } catch (Throwable $e) {
            // inTransaction() prüfen: Sonst wirft rollBack() seinerseits und
            // verdeckt im Log die eigentliche Fehlerursache.
            if ($db->inTransaction()) {
                $db->rollBack();
            }
            throw $e;
        }
        json_out(state_payload($db));

    case 'uncheck':
        if (!$isPost) json_out(['ok' => false], 405);
        $id = (int)in_scalar($input, 'id');
        // Zurücklegen geht, solange die zugehörige Runde offen ist – also bis
        // jemand aufräumt. Danach ist der Eintrag Historie.
        $st = $db->prepare(
            'SELECT li.purchase_id FROM list_items li
               JOIN purchases p ON p.id = li.purchase_id
              WHERE li.id = ? AND li.checked_at IS NOT NULL AND p.finished_at IS NULL'
        );
        $st->execute([$id]);
        $roundId = $st->fetchColumn();
        if ($roundId !== false) {
            $roundId = (int)$roundId;
            $db->prepare('UPDATE list_items SET checked_by = NULL, checked_at = NULL, purchase_id = NULL, check_pos = NULL WHERE id = ?')
               ->execute([$id]);
            renumber_round($db, $roundId);
            // War das der letzte Artikel der Runde, hat es diese Runde nie
            // gegeben. Sonst bliebe sie unschließbar offen (ohne abgehakte
            // Artikel gibt es keinen Aufräumen-Knopf) und zählte nach zwölf
            // Stunden als Einkauf ohne einen einzigen gekauften Artikel.
            $db->prepare(
                'DELETE FROM purchases
                  WHERE id = ? AND finished_at IS NULL
                    AND NOT EXISTS (SELECT 1 FROM list_items li WHERE li.purchase_id = ?)'
            )->execute([$roundId, $roundId]);
        }
        json_out(state_payload($db));

    case 'delete':
        if (!$isPost) json_out(['ok' => false], 405);
        $id = (int)in_scalar($input, 'id');
        $db->prepare('DELETE FROM list_items WHERE id = ? AND checked_at IS NULL')->execute([$id]);
        json_out(state_payload($db));

    case 'clear_done':
        if (!$isPost) json_out(['ok' => false], 405);
        // Schließt jede offene Runde ab: Die abgehakten Artikel verschwinden von
        // der Liste, bleiben aber als Historie für Statistik und Sortierung.
        // Erst die IDs lesen, dann gezielt über den Primärschlüssel schreiben –
        // ein UPDATE über „finished_at IS NULL“ müsste die Tabelle scannen und
        // dabei jede Zeile sperren.
        $openIds = $db->query('SELECT id FROM purchases WHERE finished_at IS NULL')->fetchAll(PDO::FETCH_COLUMN);
        if ($openIds) {
            $upd = $db->prepare('UPDATE purchases SET finished_by = ?, finished_at = ? WHERE id = ? AND finished_at IS NULL');
            foreach ($openIds as $rid) {
                $upd->execute([(int)$user['id'], now(), (int)$rid]);
            }
        }
        json_out(state_payload($db));

    default:
        json_out(['ok' => false, 'error' => 'Unbekannte Aktion.'], 400);
}
