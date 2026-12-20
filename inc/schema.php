<?php
declare(strict_types=1);

/**
 * Datenbankschema der Einkaufsliste – Anlegen und Fortschreiben.
 *
 * Die Datei hat bewusst keine Abhängigkeiten außer einer fertigen PDO-Verbindung:
 * Sie wird sowohl vom Installations-Assistenten (der ohne inc/bootstrap.php läuft)
 * als auch im laufenden Betrieb benutzt.
 *
 * Alles hier ist mehrfach ausführbar. Jede Änderung prüft vorher, ob sie schon
 * erledigt ist – ein halb durchgelaufenes Update kann also einfach wiederholt
 * werden.
 */

/** Stand des Schemas, den dieser Code erwartet. Bei jeder Schemaänderung erhöhen. */
const SCHEMA_VERSION = 3;

/** Name der Liste, in die beim Update von Schema 1 alle bisherigen Daten wandern. */
const DEFAULT_LIST_NAME = 'Einkaufsliste';

/* ---------- Hilfsmittel: Was gibt es schon? ---------- */

function schema_table_exists(PDO $db, string $table): bool
{
    $st = $db->prepare(
        'SELECT 1 FROM information_schema.TABLES
          WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? LIMIT 1'
    );
    $st->execute([$table]);
    return $st->fetchColumn() !== false;
}

function schema_column_exists(PDO $db, string $table, string $column): bool
{
    $st = $db->prepare(
        'SELECT 1 FROM information_schema.COLUMNS
          WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? AND COLUMN_NAME = ? LIMIT 1'
    );
    $st->execute([$table, $column]);
    return $st->fetchColumn() !== false;
}

function schema_column_nullable(PDO $db, string $table, string $column): bool
{
    $st = $db->prepare(
        'SELECT IS_NULLABLE FROM information_schema.COLUMNS
          WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? AND COLUMN_NAME = ? LIMIT 1'
    );
    $st->execute([$table, $column]);
    return $st->fetchColumn() === 'YES';
}

function schema_index_exists(PDO $db, string $table, string $index): bool
{
    $st = $db->prepare(
        'SELECT 1 FROM information_schema.STATISTICS
          WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? AND INDEX_NAME = ? LIMIT 1'
    );
    $st->execute([$table, $index]);
    return $st->fetchColumn() !== false;
}

function schema_constraint_exists(PDO $db, string $table, string $name): bool
{
    $st = $db->prepare(
        'SELECT 1 FROM information_schema.TABLE_CONSTRAINTS
          WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? AND CONSTRAINT_NAME = ? LIMIT 1'
    );
    $st->execute([$table, $name]);
    return $st->fetchColumn() !== false;
}

/** Gespeicherter Schemastand; 0 bedeutet „noch gar nichts“ oder „Stand vor Version 1.2“. */
function schema_version(PDO $db): int
{
    if (!schema_table_exists($db, 'app_meta')) {
        // Gibt es die Alttabellen, ist es eine 1.x-Installation (Schema 1),
        // sonst eine leere Datenbank.
        return schema_table_exists($db, 'list_items') ? 1 : 0;
    }
    $st = $db->prepare('SELECT meta_value FROM app_meta WHERE meta_key = ?');
    $st->execute(['schema_version']);
    $v = $st->fetchColumn();
    return $v === false ? 1 : (int)$v;
}

/* ---------- Anlegen ---------- */

/**
 * Legt alle Tabellen im aktuellen Zuschnitt an. Für eine bestehende Datenbank
 * passiert hier nichts – das Fortschreiben übernimmt migrate_schema().
 */
function create_schema(PDO $db): void
{
    $db->exec("
        CREATE TABLE IF NOT EXISTS app_meta (
            meta_key VARCHAR(50) NOT NULL PRIMARY KEY,
            meta_value VARCHAR(255) NOT NULL
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
    ");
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
    // Listen: seit Version 1.2. Artikel bleiben gemeinsam, der Laufweg wird je
    // Liste gelernt. archived_at blendet eine Liste aus, ohne ihre Historie
    // anzutasten – gelöscht werden darf nur eine Liste ohne jeden Eintrag.
    $db->exec("
        CREATE TABLE IF NOT EXISTS lists (
            id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
            name VARCHAR(50) NOT NULL UNIQUE,
            sort_pos INT UNSIGNED NOT NULL DEFAULT 0,
            archived_at DATETIME DEFAULT NULL,
            created_by INT UNSIGNED DEFAULT NULL,
            created_at DATETIME NOT NULL,
            INDEX idx_sort (archived_at, sort_pos, id),
            CONSTRAINT fk_l_creator FOREIGN KEY (created_by) REFERENCES users(id) ON DELETE SET NULL
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
    ");
    $db->exec("
        CREATE TABLE IF NOT EXISTS purchases (
            id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
            list_id INT UNSIGNED NOT NULL,
            started_by INT UNSIGNED NOT NULL,
            started_at DATETIME NOT NULL,
            finished_by INT UNSIGNED DEFAULT NULL,
            finished_at DATETIME DEFAULT NULL,
            INDEX idx_open (finished_at, id),
            INDEX idx_list_open (list_id, finished_at),
            CONSTRAINT fk_p_list FOREIGN KEY (list_id) REFERENCES lists(id),
            CONSTRAINT fk_p_start FOREIGN KEY (started_by) REFERENCES users(id),
            CONSTRAINT fk_p_finish FOREIGN KEY (finished_by) REFERENCES users(id)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
    ");
    $db->exec("
        CREATE TABLE IF NOT EXISTS list_items (
            id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
            list_id INT UNSIGNED NOT NULL,
            article_id INT UNSIGNED NOT NULL,
            amount VARCHAR(40) DEFAULT NULL,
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
            INDEX idx_list_open (list_id, checked_at),
            INDEX idx_list_article (list_id, article_id, check_pos),
            INDEX idx_purchase_pos (purchase_id, check_pos),
            CONSTRAINT fk_li_list FOREIGN KEY (list_id) REFERENCES lists(id),
            CONSTRAINT fk_li_article FOREIGN KEY (article_id) REFERENCES articles(id),
            CONSTRAINT fk_li_added FOREIGN KEY (added_by) REFERENCES users(id),
            CONSTRAINT fk_li_checked FOREIGN KEY (checked_by) REFERENCES users(id),
            CONSTRAINT fk_li_purchase FOREIGN KEY (purchase_id) REFERENCES purchases(id)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
    ");
    create_item_moves_table($db);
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

/**
 * Protokoll der Verschiebungen zwischen Listen (seit Version 1.3).
 *
 * Eine Zeile je verschobenem Artikel: aus welcher Liste, in welche, wann und von
 * wem. Daraus lässt sich später ablesen, was man wo nicht bekommen hat – und im
 * Zusammenspiel mit den Käufen, wo man es am besten bekommt. Gehört ein Artikel
 * nicht mehr zur Datenbank, verschwinden seine Verschiebungen mit ihm.
 *
 * Als eigene Funktion, weil Neuinstallation und Update dieselbe Tabelle anlegen
 * müssen und zwei Fassungen derselben Anweisung früher oder später auseinanderlaufen.
 */
function create_item_moves_table(PDO $db): void
{
    $db->exec("
        CREATE TABLE IF NOT EXISTS item_moves (
            id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
            article_id INT UNSIGNED NOT NULL,
            from_list_id INT UNSIGNED NOT NULL,
            to_list_id INT UNSIGNED NOT NULL,
            moved_by INT UNSIGNED NOT NULL,
            moved_at DATETIME NOT NULL,
            INDEX idx_moved_at (moved_at),
            INDEX idx_article (article_id, moved_at),
            INDEX idx_from (from_list_id, moved_at),
            CONSTRAINT fk_im_article FOREIGN KEY (article_id) REFERENCES articles(id) ON DELETE CASCADE,
            CONSTRAINT fk_im_from FOREIGN KEY (from_list_id) REFERENCES lists(id),
            CONSTRAINT fk_im_to FOREIGN KEY (to_list_id) REFERENCES lists(id),
            CONSTRAINT fk_im_user FOREIGN KEY (moved_by) REFERENCES users(id)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
    ");
}

/* ---------- Fortschreiben ---------- */

/** Sorgt dafür, dass es mindestens eine Liste gibt, und liefert deren ID. */
function ensure_default_list(PDO $db): int
{
    $id = $db->query('SELECT id FROM lists ORDER BY id LIMIT 1')->fetchColumn();
    if ($id !== false) {
        return (int)$id;
    }
    $db->prepare('INSERT INTO lists (name, sort_pos, created_at) VALUES (?, 0, ?)')
       ->execute([DEFAULT_LIST_NAME, date('Y-m-d H:i:s')]);
    return (int)$db->lastInsertId();
}

/**
 * Bringt eine bestehende Datenbank auf SCHEMA_VERSION.
 *
 * Schritt 1 → 2 (Version 1.2): mehrere Listen. Die Spalte `list_id` kommt
 * zunächst als NULL hinzu, alle vorhandenen Zeilen wandern in die Standardliste,
 * und erst danach wird sie auf NOT NULL gesetzt und der Fremdschlüssel gezogen.
 * So geht kein Eintrag und keine Historie verloren.
 */
function migrate_schema(PDO $db): void
{
    // Neue Tabellen kann CREATE TABLE IF NOT EXISTS gefahrlos nachziehen.
    $db->exec("
        CREATE TABLE IF NOT EXISTS app_meta (
            meta_key VARCHAR(50) NOT NULL PRIMARY KEY,
            meta_value VARCHAR(255) NOT NULL
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
    ");
    $db->exec("
        CREATE TABLE IF NOT EXISTS lists (
            id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
            name VARCHAR(50) NOT NULL UNIQUE,
            sort_pos INT UNSIGNED NOT NULL DEFAULT 0,
            archived_at DATETIME DEFAULT NULL,
            created_by INT UNSIGNED DEFAULT NULL,
            created_at DATETIME NOT NULL,
            INDEX idx_sort (archived_at, sort_pos, id),
            CONSTRAINT fk_l_creator FOREIGN KEY (created_by) REFERENCES users(id) ON DELETE SET NULL
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
    ");

    $listId = ensure_default_list($db);

    foreach (['list_items', 'purchases'] as $table) {
        if (!schema_column_exists($db, $table, 'list_id')) {
            $db->exec("ALTER TABLE `$table` ADD COLUMN list_id INT UNSIGNED NULL AFTER id");
        }
        // Nur solange die Spalte noch NULL zulässt: Altbestand in die
        // Standardliste holen und erst danach verbindlich machen – auch dann,
        // wenn ein früherer Durchlauf nach dem ALTER abgebrochen ist.
        //
        // Die Prüfung ist zwingend. Spätere Schemaversionen durchlaufen diese
        // Funktion erneut, und dann trägt list_id längst einen Fremdschlüssel.
        // Ein bedingungsloses MODIFY würde die Tabelle unnötig neu aufbauen und
        // kann an „used in a foreign key constraint“ scheitern.
        if (schema_column_nullable($db, $table, 'list_id')) {
            $db->prepare("UPDATE `$table` SET list_id = ? WHERE list_id IS NULL")->execute([$listId]);
            $db->exec("ALTER TABLE `$table` MODIFY COLUMN list_id INT UNSIGNED NOT NULL");
        }
    }

    if (!schema_index_exists($db, 'list_items', 'idx_list_open')) {
        $db->exec('ALTER TABLE list_items ADD INDEX idx_list_open (list_id, checked_at)');
    }
    if (!schema_index_exists($db, 'list_items', 'idx_list_article')) {
        $db->exec('ALTER TABLE list_items ADD INDEX idx_list_article (list_id, article_id, check_pos)');
    }
    if (!schema_index_exists($db, 'list_items', 'idx_purchase_pos')) {
        $db->exec('ALTER TABLE list_items ADD INDEX idx_purchase_pos (purchase_id, check_pos)');
    }
    if (!schema_index_exists($db, 'purchases', 'idx_open')) {
        $db->exec('ALTER TABLE purchases ADD INDEX idx_open (finished_at, id)');
    }
    if (!schema_index_exists($db, 'purchases', 'idx_list_open')) {
        $db->exec('ALTER TABLE purchases ADD INDEX idx_list_open (list_id, finished_at)');
    }
    if (!schema_constraint_exists($db, 'list_items', 'fk_li_list')) {
        $db->exec('ALTER TABLE list_items ADD CONSTRAINT fk_li_list FOREIGN KEY (list_id) REFERENCES lists(id)');
    }
    if (!schema_constraint_exists($db, 'purchases', 'fk_p_list')) {
        $db->exec('ALTER TABLE purchases ADD CONSTRAINT fk_p_list FOREIGN KEY (list_id) REFERENCES lists(id)');
    }

    // Schritt 2 → 3 (Version 1.3): eigenes Mengenfeld je Listeneintrag und das
    // Protokoll der Verschiebungen zwischen Listen. Beides ist rein additiv –
    // die Mengenspalte darf leer bleiben, und das Protokoll beginnt leer.
    if (!schema_column_exists($db, 'list_items', 'amount')) {
        $db->exec('ALTER TABLE list_items ADD COLUMN amount VARCHAR(40) DEFAULT NULL AFTER article_id');
    }
    create_item_moves_table($db);

    $st = $db->prepare(
        'INSERT INTO app_meta (meta_key, meta_value) VALUES (?, ?)
         ON DUPLICATE KEY UPDATE meta_value = ?'
    );
    $st->execute(['schema_version', (string)SCHEMA_VERSION, (string)SCHEMA_VERSION]);
}

/**
 * Prüft einmal je Aufruf, ob das Schema aktuell ist, und zieht es sonst nach.
 *
 * Der Normalfall kostet eine einzige Abfrage auf eine einzeilige Tabelle. Steht
 * tatsächlich ein Update an, serialisiert eine benannte Datenbanksperre die
 * gleichzeitigen Aufrufe – sonst würden mehrere Geräte dieselbe ALTER-Anweisung
 * nebeneinander absetzen.
 */
function ensure_schema(PDO $db): void
{
    static $geprueft = false;
    if ($geprueft) {
        return;
    }
    $geprueft = true;

    if (schema_version($db) >= SCHEMA_VERSION) {
        return;
    }

    $lock = 'einkaufsliste_schema_' . (string)$db->query('SELECT DATABASE()')->fetchColumn();
    $lock = substr($lock, 0, 60);
    $st = $db->prepare('SELECT GET_LOCK(?, 15)');
    $st->execute([$lock]);
    if ((int)$st->fetchColumn() !== 1) {
        throw new RuntimeException('Datenbank-Update: Sperre nicht erhalten.');
    }
    try {
        // Innerhalb der Sperre erneut prüfen: Ein paralleler Aufruf war
        // vielleicht schneller und hat das Update schon erledigt.
        if (schema_version($db) < SCHEMA_VERSION) {
            migrate_schema($db);
        }
    } finally {
        $rel = $db->prepare('SELECT RELEASE_LOCK(?)');
        $rel->execute([$lock]);
    }
}
