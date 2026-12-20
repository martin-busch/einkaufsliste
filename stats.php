<?php
declare(strict_types=1);
require_once __DIR__ . '/inc/bootstrap.php';
require_once __DIR__ . '/inc/layout.php';

require_login();
$db = db();

// Alle Listen für die Auswahl – auch archivierte, weil ihre Einkäufe in der
// Historie stehen und sonst unerreichbar wären.
$lists = $db->query('SELECT id, name, archived_at IS NOT NULL AS archived
                       FROM lists ORDER BY archived_at IS NOT NULL, sort_pos, id')->fetchAll();

// 0 bedeutet „alle Listen zusammen“. Eine unbekannte ID fällt darauf zurück.
$listId = (int)($_GET['list'] ?? 0);
if ($listId > 0 && !in_array($listId, array_map('intval', array_column($lists, 'id')), true)) {
    $listId = 0;
}
$listName = '';
foreach ($lists as $l) {
    if ((int)$l['id'] === $listId) {
        $listName = (string)$l['name'];
    }
}

// Jahre, aus denen es Käufe oder Verschiebungen gibt – neueste zuerst.
$years = array_map('intval', $db->query(
    'SELECT y FROM (
        SELECT DISTINCT YEAR(checked_at) AS y FROM list_items WHERE checked_at IS NOT NULL
        UNION
        SELECT DISTINCT YEAR(moved_at) FROM item_moves
     ) j WHERE y IS NOT NULL ORDER BY y DESC'
)->fetchAll(PDO::FETCH_COLUMN));

// 0 bedeutet „alle Jahre“. Nur Jahre aus der Auswahl sind zulässig.
$year = (int)($_GET['year'] ?? 0);
if ($year !== 0 && !in_array($year, $years, true)) {
    $year = 0;
}

/**
 * Einschränkungen auf die gewählte Liste bzw. das gewählte Jahr.
 *
 * Ohne Auswahl bleiben die Abfragen unverändert – so zählen die Werte wie vor
 * Version 1.2 und bleiben mit den alten Zahlen vergleichbar.
 *
 * $listId und $year werden direkt in die Abfrage geschrieben, weil dieselbe
 * Einschränkung in Unterabfragen mehrfach vorkommt. Das ist hier unbedenklich:
 * Beide Werte sind oben nach (int) gecastet und gegen die tatsächlich
 * vorhandenen Listen bzw. Jahre geprüft worden.
 */
$nur = static function (string $alias) use ($listId): string {
    return $listId > 0 ? " AND {$alias}.list_id = " . $listId : '';
};
// Zeitraum als Bereich statt YEAR(): So kann die Datenbank die Indizes nutzen.
$im = static function (string $spalte) use ($year): string {
    return $year > 0
        ? " AND {$spalte} >= '" . $year . "-01-01 00:00:00' AND {$spalte} < '" . ($year + 1) . "-01-01 00:00:00'"
        : '';
};

/** Adresse dieser Seite mit geänderter Auswahl, die andere bleibt erhalten. */
function stats_url(int $list, int $year): string
{
    $q = array_filter(['list' => $list, 'year' => $year]);
    return 'stats.php' . ($q ? '?' . http_build_query($q) : '');
}

$st = $db->prepare(
    'SELECT
        (SELECT COUNT(*) FROM purchases p WHERE p.finished_at IS NOT NULL' . $nur('p') . $im('p.finished_at') . ') AS purchases,
        (SELECT COUNT(*) FROM list_items li WHERE li.checked_at IS NOT NULL' . $nur('li') . $im('li.checked_at') . ') AS bought,
        (SELECT COUNT(*) FROM articles) AS articles'
);
$st->execute();
$totals = $st->fetch();

$st = $db->prepare(
    'SELECT u.name, u.image,
            COUNT(li.id) AS bought,
            (SELECT COUNT(*) FROM purchases p
              WHERE p.started_by = u.id AND p.finished_at IS NOT NULL' . $nur('p') . $im('p.finished_at') . ') AS purchases
       FROM users u
       LEFT JOIN list_items li ON li.checked_by = u.id AND li.checked_at IS NOT NULL' . $nur('li') . $im('li.checked_at') . '
      GROUP BY u.id, u.name, u.image
     HAVING bought > 0 OR purchases > 0
      ORDER BY bought DESC'
);
$st->execute();
$byUser = $st->fetchAll();
$maxBought = max(array_column($byUser, 'bought') ?: [0]);

$st = $db->prepare(
    'SELECT a.name, COUNT(*) AS cnt,
            (SELECT u.name FROM list_items x JOIN users u ON u.id = x.checked_by
              WHERE x.article_id = a.id AND x.checked_at IS NOT NULL' . $nur('x') . $im('x.checked_at') . '
              GROUP BY u.id, u.name ORDER BY COUNT(*) DESC, u.name LIMIT 1) AS top_buyer
       FROM list_items li JOIN articles a ON a.id = li.article_id
      WHERE li.checked_at IS NOT NULL' . $nur('li') . $im('li.checked_at') . '
      GROUP BY a.id, a.name
      ORDER BY cnt DESC, a.name
      LIMIT 10'
);
$st->execute();
$topArticles = $st->fetchAll();
$maxCnt = max(array_column($topArticles, 'cnt') ?: [0]);

$st = $db->prepare(
    'SELECT li.checked_at, a.name AS article, li.amount, li.details, u.name AS user, l.name AS list
       FROM list_items li
       JOIN articles a ON a.id = li.article_id
       JOIN users u ON u.id = li.checked_by
       JOIN lists l ON l.id = li.list_id
      WHERE li.checked_at IS NOT NULL' . $nur('li') . $im('li.checked_at') . '
      ORDER BY li.checked_at DESC, li.id DESC
      LIMIT 30'
);
$st->execute();
$recent = $st->fetchAll();

/* ---------- Wo gibt es was? ---------- */

// Der Bereich vergleicht Listen miteinander und erscheint deshalb nur in der
// Gesamtansicht. Er wertet aus, was gekauft und was weitergeschoben wurde – eine
// Verschiebung heißt in aller Regel: In dieser Liste war es nicht zu bekommen.
$woListen = [];
$woArtikel = [];
if ($listId === 0 && count($lists) > 1) {
    // Trefferquote je Liste: gekauft gegen weitergeschoben.
    $st = $db->prepare(
        'SELECT l.id, l.name, l.archived_at IS NOT NULL AS archived,
                (SELECT COUNT(*) FROM list_items li
                  WHERE li.list_id = l.id AND li.checked_at IS NOT NULL' . $im('li.checked_at') . ') AS bought,
                (SELECT COUNT(*) FROM item_moves m
                  WHERE m.from_list_id = l.id' . $im('m.moved_at') . ') AS moved_away
           FROM lists l
          ORDER BY l.archived_at IS NOT NULL, l.sort_pos, l.id'
    );
    $st->execute();
    foreach ($st->fetchAll() as $r) {
        if ((int)$r['bought'] + (int)$r['moved_away'] > 0) {
            $woListen[] = $r;
        }
    }

    // Artikel, die im Zeitraum mindestens einmal verschoben wurden – nur die
    // erzählen etwas darüber, wo man sie bekommt und wo nicht.
    $st = $db->prepare(
        'SELECT m.article_id, a.name, COUNT(*) AS moves
           FROM item_moves m JOIN articles a ON a.id = m.article_id
          WHERE 1 = 1' . $im('m.moved_at') . '
          GROUP BY m.article_id, a.name
          ORDER BY moves DESC, a.name
          LIMIT 30'
    );
    $st->execute();
    foreach ($st->fetchAll() as $r) {
        $woArtikel[(int)$r['article_id']] = ['name' => $r['name'], 'gekauft' => [], 'nicht' => []];
    }

    if ($woArtikel) {
        // Die IDs stammen aus der Datenbank und sind nach int gecastet.
        $ids = implode(',', array_keys($woArtikel));
        $st = $db->prepare(
            'SELECT li.article_id, l.name, COUNT(*) AS n
               FROM list_items li JOIN lists l ON l.id = li.list_id
              WHERE li.article_id IN (' . $ids . ') AND li.checked_at IS NOT NULL' . $im('li.checked_at') . '
              GROUP BY li.article_id, l.id, l.name
              ORDER BY n DESC, l.name'
        );
        $st->execute();
        foreach ($st->fetchAll() as $r) {
            $woArtikel[(int)$r['article_id']]['gekauft'][] = $r;
        }
        $st = $db->prepare(
            'SELECT m.article_id, l.name, COUNT(*) AS n
               FROM item_moves m JOIN lists l ON l.id = m.from_list_id
              WHERE m.article_id IN (' . $ids . ')' . $im('m.moved_at') . '
              GROUP BY m.article_id, l.id, l.name
              ORDER BY n DESC, l.name'
        );
        $st->execute();
        foreach ($st->fetchAll() as $r) {
            $woArtikel[(int)$r['article_id']]['nicht'][] = $r;
        }
    }
}

function fmt_dt(string $dt): string
{
    return date('d.m.Y H:i', (int)strtotime($dt));
}

/** „Bio-Laden 4×, Supermarkt 1×“ */
function fmt_orte(array $rows): string
{
    return implode(', ', array_map(static fn(array $r): string => h($r['name']) . ' ' . (int)$r['n'] . '×', $rows));
}

page_header('Statistik', 'stats');
?>
<h1 class="h4 mb-3">Statistik<?php
    $teile = array_filter([$listName !== '' ? h($listName) : '', $year > 0 ? (string)$year : '']);
    echo $teile ? ' <span class="text-muted fs-6">· ' . implode(' · ', $teile) . '</span>' : '';
?></h1>

<?php if (count($lists) > 1): ?>
    <div class="list-tabs mb-2">
        <a class="list-tab<?= $listId === 0 ? ' active' : '' ?>" href="<?= h(stats_url(0, $year)) ?>">Alle Listen</a>
        <?php foreach ($lists as $l): ?>
            <a class="list-tab<?= $listId === (int)$l['id'] ? ' active' : '' ?><?= $l['archived'] ? ' archived' : '' ?>"
               href="<?= h(stats_url((int)$l['id'], $year)) ?>"><?= h($l['name']) ?></a>
        <?php endforeach; ?>
    </div>
<?php endif; ?>

<?php if ($years): ?>
    <div class="list-tabs mb-3">
        <a class="list-tab<?= $year === 0 ? ' active' : '' ?>" href="<?= h(stats_url($listId, 0)) ?>">Alle Jahre</a>
        <?php foreach ($years as $y): ?>
            <a class="list-tab<?= $year === $y ? ' active' : '' ?>" href="<?= h(stats_url($listId, $y)) ?>"><?= $y ?></a>
        <?php endforeach; ?>
    </div>
<?php endif; ?>

<div class="row g-2 mb-3 text-center">
    <div class="col-4"><div class="card shadow-sm"><div class="card-body py-3">
        <div class="h3 mb-0 text-success"><?= (int)$totals['purchases'] ?></div><div class="small text-muted">Einkäufe</div>
    </div></div></div>
    <div class="col-4"><div class="card shadow-sm"><div class="card-body py-3">
        <div class="h3 mb-0 text-success"><?= (int)$totals['bought'] ?></div><div class="small text-muted">Artikel gekauft</div>
    </div></div></div>
    <div class="col-4"><div class="card shadow-sm"><div class="card-body py-3">
        <div class="h3 mb-0 text-success"><?= (int)$totals['articles'] ?></div><div class="small text-muted">Artikel bekannt</div>
    </div></div></div>
</div>

<?php if ($listId === 0 && count($lists) > 1): ?>
<div class="card shadow-sm mb-3">
    <div class="card-header bg-body">Wo gibt es was?</div>
    <div class="card-body">
        <?php if (!$woListen): ?>
            <p class="text-muted mb-0">Noch keine Daten.</p>
        <?php else: ?>
            <p class="small text-muted">
                Je Liste, wie viel dort gekauft und wie viel weitergeschoben wurde – also dort nicht
                zu bekommen war. Verschiebungen werden seit Version 1.3 festgehalten.
            </p>
            <?php foreach ($woListen as $r):
                $b = (int)$r['bought']; $w = (int)$r['moved_away'];
                $quote = $b + $w > 0 ? (int)round($b / ($b + $w) * 100) : 0; ?>
                <div class="mb-2">
                    <div class="d-flex justify-content-between small">
                        <span><?= h($r['name']) ?><?= $r['archived'] ? ' <span class="text-muted fst-italic">(archiviert)</span>' : '' ?></span>
                        <span class="text-muted"><?= $b ?> gekauft · <?= $w ?> weitergeschoben · <strong><?= $quote ?> %</strong></span>
                    </div>
                    <div class="progress" style="height:6px" title="<?= $quote ?> % der Artikel dort bekommen">
                        <div class="progress-bar bg-success" style="width:<?= $quote ?>%"></div>
                    </div>
                </div>
            <?php endforeach; ?>

            <?php if ($woArtikel): ?>
                <h3 class="h6 mt-4 mb-2">Artikel, die weitergeschoben wurden</h3>
                <div class="list-group list-group-flush border-top">
                    <?php foreach ($woArtikel as $a): ?>
                        <div class="list-group-item px-0">
                            <div class="fw-semibold"><?= h($a['name']) ?></div>
                            <?php if ($a['gekauft']): ?>
                                <div class="small"><span class="text-success">✓ gekauft in</span> <?= fmt_orte($a['gekauft']) ?></div>
                            <?php endif; ?>
                            <div class="small"><span class="text-danger">↪ nicht bekommen in</span> <?= fmt_orte($a['nicht']) ?></div>
                        </div>
                    <?php endforeach; ?>
                </div>
            <?php else: ?>
                <p class="small text-muted mt-3 mb-0">
                    <?= $year > 0 ? 'In diesem Jahr wurde' : 'Bisher wurde' ?> noch kein Artikel in eine andere Liste verschoben.
                </p>
            <?php endif; ?>
        <?php endif; ?>
    </div>
</div>
<?php endif; ?>

<div class="card shadow-sm mb-3">
    <div class="card-header bg-body">Wer kauft am meisten?</div>
    <div class="card-body">
        <?php if (!$byUser): ?><p class="text-muted mb-0">Noch keine Daten.</p><?php endif; ?>
        <?php foreach ($byUser as $u): ?>
            <div class="d-flex align-items-center gap-2 mb-2">
                <?php if ($u['image']): ?>
                    <img class="stat-avatar" src="uploads/<?= h($u['image']) ?>" alt="">
                <?php else: ?>
                    <span class="stat-avatar d-inline-block text-center bg-success-subtle rounded-circle" style="line-height:28px"><?= h(mb_strtoupper(mb_substr($u['name'], 0, 1))) ?></span>
                <?php endif; ?>
                <div class="flex-grow-1">
                    <div class="d-flex justify-content-between small">
                        <span><?= h($u['name']) ?></span>
                        <span class="text-muted"><?= (int)$u['bought'] ?> Artikel · <?= (int)$u['purchases'] ?> Einkäufe</span>
                    </div>
                    <div class="progress" style="height:6px">
                        <div class="progress-bar bg-success" style="width:<?= $maxBought ? (int)round($u['bought'] / $maxBought * 100) : 0 ?>%"></div>
                    </div>
                </div>
            </div>
        <?php endforeach; ?>
    </div>
</div>

<div class="card shadow-sm mb-3">
    <div class="card-header bg-body">Top-Artikel</div>
    <div class="card-body">
        <?php if (!$topArticles): ?><p class="text-muted mb-0">Noch keine Daten.</p><?php endif; ?>
        <?php foreach ($topArticles as $a): ?>
            <div class="mb-2">
                <div class="d-flex justify-content-between small">
                    <span><?= h($a['name']) ?></span>
                    <span class="text-muted"><?= (int)$a['cnt'] ?>× · meist von <?= h((string)$a['top_buyer']) ?></span>
                </div>
                <div class="progress" style="height:6px">
                    <div class="progress-bar bg-success" style="width:<?= $maxCnt ? (int)round($a['cnt'] / $maxCnt * 100) : 0 ?>%"></div>
                </div>
            </div>
        <?php endforeach; ?>
    </div>
</div>

<div class="card shadow-sm">
    <div class="card-header bg-body">Zuletzt gekauft</div>
    <div class="table-responsive">
        <table class="table table-sm table-hover align-middle mb-0">
            <thead><tr><th class="ps-3">Wann</th><th>Wer</th><th>Was</th><?php if ($listId === 0 && count($lists) > 1): ?><th class="d-none d-sm-table-cell">Liste</th><?php endif; ?></tr></thead>
            <tbody>
            <?php if (!$recent): ?>
                <tr><td colspan="4" class="text-muted ps-3">Noch keine Daten.</td></tr>
            <?php endif; ?>
            <?php foreach ($recent as $r): ?>
                <tr>
                    <td class="ps-3 small text-muted text-nowrap"><?= h(fmt_dt($r['checked_at'])) ?></td>
                    <td class="small"><?= h($r['user']) ?></td>
                    <td><?= h($r['article']) ?><?php if ($r['amount']): ?> <span class="item-amount"><?= h($r['amount']) ?></span><?php endif; ?><?php if ($r['details']): ?> <span class="small text-muted"><?= h($r['details']) ?></span><?php endif; ?></td>
                    <?php if ($listId === 0 && count($lists) > 1): ?>
                        <td class="small text-muted d-none d-sm-table-cell text-nowrap"><?= h($r['list']) ?></td>
                    <?php endif; ?>
                </tr>
            <?php endforeach; ?>
            </tbody>
        </table>
    </div>
</div>
<?php page_footer(); ?>
