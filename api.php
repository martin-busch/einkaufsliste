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

/* ---------- Listen ---------- */

/**
 * Die gewünschte Liste – oder, wenn sie fehlt, archiviert ist oder gar nicht
 * mitgeschickt wurde, die erste verfügbare. So landet ein Gerät mit veralteter
 * Auswahl nie im Leeren.
 */
function resolve_list_id(PDO $db, int $wanted): int
{
    if ($wanted > 0) {
        $st = $db->prepare('SELECT id FROM lists WHERE id = ? AND archived_at IS NULL');
        $st->execute([$wanted]);
        $id = $st->fetchColumn();
        if ($id !== false) {
            return (int)$id;
        }
    }
    $id = $db->query('SELECT id FROM lists WHERE archived_at IS NULL ORDER BY sort_pos, id LIMIT 1')->fetchColumn();
    if ($id !== false) {
        return (int)$id;
    }
    // Es gibt keine einzige aktive Liste mehr (alle archiviert): die erste
    // wieder hervorholen, damit die App bedienbar bleibt.
    $id = $db->query('SELECT id FROM lists ORDER BY sort_pos, id LIMIT 1')->fetchColumn();
    if ($id !== false) {
        $db->prepare('UPDATE lists SET archived_at = NULL WHERE id = ?')->execute([(int)$id]);
        return (int)$id;
    }
    return ensure_default_list($db);
}

/** Alle aktiven Listen samt Anzahl offener Artikel – Grundlage der Umschaltleiste. */
function list_overview(PDO $db): array
{
    return $db->query(
        'SELECT l.id, l.name,
                (SELECT COUNT(*) FROM list_items li
                  WHERE li.list_id = l.id AND li.checked_at IS NULL) AS open_count
           FROM lists l
          WHERE l.archived_at IS NULL
          ORDER BY l.sort_pos, l.id'
    )->fetchAll();
}

/** Prüft einen eingegebenen Listennamen und liefert ihn gesäubert zurück. */
function clean_list_name(string $raw): string
{
    $name = trim(preg_replace('/\s+/u', ' ', $raw) ?? '');
    if ($name === '' || mb_strlen($name) > 50) {
        json_out(['ok' => false, 'error' => 'Bitte einen Listennamen mit 1 bis 50 Zeichen angeben.'], 422);
    }
    return $name;
}

/* ---------- Einkaufsrunden ---------- */

/**
 * Schließt alle Runden, in denen seit ROUND_TIMEOUT nichts mehr abgehakt wurde,
 * auf den Zeitpunkt des letzten Abhakens. Läuft bewusst über alle Listen: Eine
 * vergessene Runde soll auch dann auslaufen, wenn gerade eine andere Liste
 * offen ist.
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
 * Laufende Runde dieser Liste – oder null, wenn keine offen ist.
 *
 * Bewusst ohne FOR UPDATE: Ist keine Runde offen, gibt es gar keine Zeile zum
 * Sperren; InnoDB nähme stattdessen einen Gap-Lock, den zwei Transaktionen
 * gleichzeitig halten dürfen – die anschließenden INSERTs liefen dann in einen
 * Deadlock statt in eine saubere Reihenfolge. Der übrige Code kommt mit zwei
 * parallel eröffneten Runden zurecht.
 */
function current_round_id(PDO $db, int $listId): ?int
{
    $st = $db->prepare('SELECT id FROM purchases WHERE list_id = ? AND finished_at IS NULL ORDER BY id DESC LIMIT 1');
    $st->execute([$listId]);
    $id = $st->fetchColumn();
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

function state_payload(PDO $db, int $listId): array
{
    close_stale_rounds($db);

    // Offene Artikel, sortiert nach der typischen Einkaufsreihenfolge DIESER
    // Liste (Ø-Abhakposition über ihre bisherigen Runden). Jede Liste lernt also
    // ihren eigenen Laufweg; neue/unbekannte Artikel stehen nach Eintragsdatum
    // unten.
    $st = $db->prepare(
        'SELECT li.id, a.name, li.details, ua.name AS added_by_name
           FROM list_items li
           JOIN articles a ON a.id = li.article_id
           JOIN users ua ON ua.id = li.added_by
           LEFT JOIN (
                SELECT article_id, AVG(check_pos) AS avg_pos
                  FROM list_items
                 WHERE list_id = ? AND purchase_id IS NOT NULL AND check_pos IS NOT NULL
                 GROUP BY article_id
           ) r ON r.article_id = li.article_id
          WHERE li.list_id = ? AND li.checked_at IS NULL
          ORDER BY COALESCE(r.avg_pos, 999999), li.added_at, li.id'
    );
    $st->execute([$listId, $listId]);
    $open = $st->fetchAll();

    // Abgehakte Artikel der noch offenen Runde(n) dieser Liste: stehen
    // durchgestrichen darunter, bis jemand aufräumt oder ROUND_TIMEOUT abläuft.
    $st = $db->prepare(
        'SELECT li.id, a.name, li.details, uc.name AS checked_by_name
           FROM list_items li
           JOIN articles a ON a.id = li.article_id
           JOIN users uc ON uc.id = li.checked_by
           JOIN purchases p ON p.id = li.purchase_id
          WHERE li.list_id = ? AND li.checked_at IS NOT NULL AND p.finished_at IS NULL
          ORDER BY li.checked_at DESC, li.id DESC'
    );
    $st->execute([$listId]);
    $done = $st->fetchAll();

    $payload = [
        'ok'    => true,
        'lists' => list_overview($db),
        'list'  => $listId,
        'open'  => $open,
        'done'  => $done,
    ];
    $payload['version'] = md5((string)json_encode($payload));
    return $payload;
}

/** Die Liste, um die es im aktuellen Aufruf geht. */
$gewuenscht = in_scalar($_GET, 'list');
if ($gewuenscht === '') {
    $gewuenscht = in_scalar($input, 'list');
}
$listId = resolve_list_id($db, (int)$gewuenscht);

switch ($action) {

    case 'state':
        json_out(state_payload($db, $listId));

    case 'suggest':
        $q = trim(in_scalar($_GET, 'q'));

        // Ohne Suchbegriff zeigen die Chips nur, was in DIESER Liste schon
        // einmal gekauft wurde – im Baumarkt also keine Lebensmittel. Sobald
        // jemand tippt, durchsucht die Abfrage die ganze Artikeldatenbank,
        // sortiert aber weiterhin das nach vorn, was hier oft gekauft wird.
        $suggest = static function (bool $nurBekannte) use ($db, $listId, $q): array {
            $params = [$listId, $listId];
            $sql = "SELECT a.name,
                           (SELECT COUNT(*) FROM list_items x
                             WHERE x.article_id = a.id AND x.list_id = ? AND x.checked_at IS NOT NULL) AS cnt,
                           (SELECT COUNT(*) FROM list_items y
                             WHERE y.article_id = a.id AND y.checked_at IS NOT NULL) AS cnt_all
                      FROM articles a
                     WHERE a.id NOT IN (SELECT article_id FROM list_items
                                         WHERE list_id = ? AND checked_at IS NULL)";
            if ($nurBekannte) {
                $sql .= ' AND EXISTS (SELECT 1 FROM list_items z
                                       WHERE z.article_id = a.id AND z.list_id = ? AND z.checked_at IS NOT NULL)';
                $params[] = $listId;
            }
            if ($q !== '') {
                // Fluchtzeichen ausdrücklich festlegen: Unter der SQL-Betriebsart
                // NO_BACKSLASH_ESCAPES wäre der Backslash keins, und „%“ im
                // Suchbegriff würde zum Platzhalter. Erst das Fluchtzeichen
                // selbst verdoppeln, dann die Platzhalter maskieren.
                $sql .= " AND a.name LIKE ? ESCAPE '!'";
                $params[] = '%' . str_replace(['!', '%', '_'], ['!!', '!%', '!_'], mb_substr($q, 0, 100)) . '%';
            }
            $sql .= ' ORDER BY cnt DESC, cnt_all DESC, a.name ASC LIMIT 12';
            $st = $db->prepare($sql);
            $st->execute($params);
            return $st->fetchAll();
        };

        $rows = $suggest($q === '');
        if (!$rows && $q === '') {
            // Frisch angelegte Liste: Noch gibt es keine eigene Historie –
            // dann lieber die insgesamt häufigsten Artikel anbieten als nichts.
            $rows = $suggest(false);
        }
        json_out(['ok' => true, 'suggestions' => $rows]);

    case 'add':
        if (!$isPost) json_out(['ok' => false], 405);
        $name = trim(in_scalar($input, 'name'));
        $details = trim(in_scalar($input, 'details'));
        if ($name === '' || mb_strlen($name) > 100) {
            json_out(['ok' => false, 'error' => 'Bitte einen Artikelnamen mit max. 100 Zeichen angeben.'], 422);
        }
        // In die Artikeldatenbank wandert ausschließlich der Name. Details hängen
        // am einzelnen Listeneintrag und werden nie zu einem eigenen Artikel.
        // Die Artikeldatenbank ist für alle Listen dieselbe.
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

        // Steht der Artikel in DIESER Liste schon offen? Dann ggf. nur Details
        // ergänzen. In einer anderen Liste darf er gleichzeitig stehen.
        $st = $db->prepare('SELECT id FROM list_items WHERE list_id = ? AND article_id = ? AND checked_at IS NULL LIMIT 1');
        $st->execute([$listId, $articleId]);
        $existing = $st->fetchColumn();
        if ($existing !== false) {
            if ($details !== '') {
                $db->prepare('UPDATE list_items SET details = ? WHERE id = ?')->execute([$details, (int)$existing]);
            }
            json_out(state_payload($db, $listId));
        }

        $db->prepare('INSERT INTO list_items (list_id, article_id, details, added_by, added_at) VALUES (?,?,?,?,?)')
           ->execute([$listId, $articleId, $details !== '' ? $details : null, (int)$user['id'], now()]);
        json_out(state_payload($db, $listId));

    case 'check':
        if (!$isPost) json_out(['ok' => false], 405);
        $id = (int)in_scalar($input, 'id');
        // Bewusst VOR der Transaktion: Sonst hielte das Abhaken die Sperren auf
        // den abgelaufenen Runden bis zum Commit fest und koppelte zwei völlig
        // unabhängige Vorgänge aneinander.
        close_stale_rounds($db);
        $db->beginTransaction();
        try {
            $st = $db->prepare('SELECT list_id FROM list_items WHERE id = ? AND checked_at IS NULL FOR UPDATE');
            $st->execute([$id]);
            $itemList = $st->fetchColumn();
            if ($itemList === false) {
                $db->rollBack();
                json_out(state_payload($db, $listId));
            }
            $itemList = (int)$itemList;
            // Die Runde gehört zur Liste des Artikels, nicht zur gerade
            // angezeigten – sonst vermischten sich die Laufwege zweier Listen.
            $roundId = current_round_id($db, $itemList);
            if ($roundId === null) {
                $db->prepare('INSERT INTO purchases (list_id, started_by, started_at) VALUES (?,?,?)')
                   ->execute([$itemList, (int)$user['id'], now()]);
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
        json_out(state_payload($db, $listId));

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
        json_out(state_payload($db, $listId));

    case 'delete':
        if (!$isPost) json_out(['ok' => false], 405);
        $id = (int)in_scalar($input, 'id');
        $db->prepare('DELETE FROM list_items WHERE id = ? AND checked_at IS NULL')->execute([$id]);
        json_out(state_payload($db, $listId));

    case 'clear_done':
        if (!$isPost) json_out(['ok' => false], 405);
        // Schließt die offenen Runden DIESER Liste ab: Die abgehakten Artikel
        // verschwinden von der Liste, bleiben aber als Historie für Statistik
        // und Sortierung. Eine andere Liste bleibt unberührt.
        $st = $db->prepare('SELECT id FROM purchases WHERE list_id = ? AND finished_at IS NULL');
        $st->execute([$listId]);
        $openIds = $st->fetchAll(PDO::FETCH_COLUMN);
        if ($openIds) {
            $upd = $db->prepare('UPDATE purchases SET finished_by = ?, finished_at = ? WHERE id = ? AND finished_at IS NULL');
            foreach ($openIds as $rid) {
                $upd->execute([(int)$user['id'], now(), (int)$rid]);
            }
        }
        json_out(state_payload($db, $listId));

    /* ---------- Listen verwalten ---------- */

    case 'list_manage':
        // Nur für den Verwaltungsbereich: alle Listen samt archivierten, dazu
        // die Angabe, ob eine Liste noch restlos gelöscht werden darf. Bewusst
        // eine eigene Aktion, damit der 5-Sekunden-Abgleich schlank bleibt.
        json_out([
            'ok' => true,
            'lists' => $db->query(
                'SELECT l.id, l.name, l.archived_at IS NOT NULL AS archived,
                        (SELECT COUNT(*) FROM list_items li WHERE li.list_id = l.id AND li.checked_at IS NULL) AS open_count,
                        (SELECT COUNT(*) FROM list_items li WHERE li.list_id = l.id)
                      + (SELECT COUNT(*) FROM purchases p WHERE p.list_id = l.id) AS used
                   FROM lists l
                  ORDER BY l.archived_at IS NOT NULL, l.sort_pos, l.id'
            )->fetchAll(),
        ]);

    case 'list_restore':
        if (!$isPost) json_out(['ok' => false], 405);
        $id = (int)in_scalar($input, 'id');
        $db->prepare('UPDATE lists SET archived_at = NULL WHERE id = ?')->execute([$id]);
        json_out(state_payload($db, $listId));

    case 'list_create':
        if (!$isPost) json_out(['ok' => false], 405);
        $name = clean_list_name(in_scalar($input, 'name'));
        $pos = (int)$db->query('SELECT COALESCE(MAX(sort_pos), 0) + 1 FROM lists')->fetchColumn();
        try {
            $db->prepare('INSERT INTO lists (name, sort_pos, created_by, created_at) VALUES (?,?,?,?)')
               ->execute([$name, $pos, (int)$user['id'], now()]);
            $neu = (int)$db->lastInsertId();
        } catch (PDOException $e) {
            // lists.name ist UNIQUE – zwei gleich benannte Listen wären nicht
            // auseinanderzuhalten.
            json_out(['ok' => false, 'error' => "Es gibt bereits eine Liste „{$name}“."], 422);
        }
        json_out(state_payload($db, $neu));

    case 'list_rename':
        if (!$isPost) json_out(['ok' => false], 405);
        $id = (int)in_scalar($input, 'id');
        $name = clean_list_name(in_scalar($input, 'name'));
        try {
            $db->prepare('UPDATE lists SET name = ? WHERE id = ?')->execute([$name, $id]);
        } catch (PDOException $e) {
            json_out(['ok' => false, 'error' => "Es gibt bereits eine Liste „{$name}“."], 422);
        }
        json_out(state_payload($db, $listId));

    case 'list_archive':
        if (!$isPost) json_out(['ok' => false], 405);
        $id = (int)in_scalar($input, 'id');
        // Die letzte aktive Liste darf nicht verschwinden – sonst stünde man vor
        // einer App ohne jede Liste.
        $uebrig = (int)$db->query('SELECT COUNT(*) FROM lists WHERE archived_at IS NULL')->fetchColumn();
        if ($uebrig <= 1) {
            json_out(['ok' => false, 'error' => 'Die letzte Liste lässt sich nicht archivieren.'], 422);
        }
        $db->prepare('UPDATE lists SET archived_at = ? WHERE id = ? AND archived_at IS NULL')->execute([now(), $id]);
        // War es die gerade angezeigte Liste, auf die erste verbliebene wechseln.
        json_out(state_payload($db, $id === $listId ? resolve_list_id($db, 0) : $listId));

    case 'list_delete':
        if (!$isPost) json_out(['ok' => false], 405);
        $id = (int)in_scalar($input, 'id');
        // Endgültig löschen nur, solange nichts daran hängt. Alles andere würde
        // Historie und Statistik zerreißen – dafür gibt es das Archivieren.
        $st = $db->prepare('SELECT (SELECT COUNT(*) FROM list_items WHERE list_id = ?)
                                 + (SELECT COUNT(*) FROM purchases WHERE list_id = ?)');
        $st->execute([$id, $id]);
        if ((int)$st->fetchColumn() > 0) {
            json_out(['ok' => false, 'error' => 'In dieser Liste stecken Artikel oder Einkäufe. '
                . 'Sie lässt sich deshalb nur archivieren, nicht löschen.'], 422);
        }
        $gesamt = (int)$db->query('SELECT COUNT(*) FROM lists')->fetchColumn();
        if ($gesamt <= 1) {
            json_out(['ok' => false, 'error' => 'Die letzte Liste lässt sich nicht löschen.'], 422);
        }
        $db->prepare('DELETE FROM lists WHERE id = ?')->execute([$id]);
        json_out(state_payload($db, $id === $listId ? resolve_list_id($db, 0) : $listId));

    default:
        json_out(['ok' => false, 'error' => 'Unbekannte Aktion.'], 400);
}
