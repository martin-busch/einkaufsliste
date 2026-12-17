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

/**
 * Baut eine Einschränkung auf die gewählte Liste.
 *
 * Bei „alle Listen“ bleibt die Abfrage unverändert – so zählen die Werte wie
 * vor Version 1.2 und bleiben mit den alten Zahlen vergleichbar.
 *
 * $listId wird direkt in die Abfrage geschrieben, weil dieselbe Einschränkung
 * in Unterabfragen mehrfach vorkommt. Das ist hier unbedenklich: Der Wert ist
 * oben nach (int) gecastet und gegen die vorhandenen Listen geprüft worden.
 */
$nur = static function (string $alias) use ($listId): string {
    return $listId > 0 ? " AND {$alias}.list_id = " . $listId : '';
};

$st = $db->prepare(
    'SELECT
        (SELECT COUNT(*) FROM purchases p WHERE p.finished_at IS NOT NULL' . $nur('p') . ') AS purchases,
        (SELECT COUNT(*) FROM list_items li WHERE li.checked_at IS NOT NULL' . $nur('li') . ') AS bought,
        (SELECT COUNT(*) FROM articles) AS articles'
);
$st->execute();
$totals = $st->fetch();

$st = $db->prepare(
    'SELECT u.name, u.image,
            COUNT(li.id) AS bought,
            (SELECT COUNT(*) FROM purchases p
              WHERE p.started_by = u.id AND p.finished_at IS NOT NULL' . $nur('p') . ') AS purchases
       FROM users u
       LEFT JOIN list_items li ON li.checked_by = u.id AND li.checked_at IS NOT NULL' . $nur('li') . '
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
              WHERE x.article_id = a.id AND x.checked_at IS NOT NULL' . $nur('x') . '
              GROUP BY u.id, u.name ORDER BY COUNT(*) DESC, u.name LIMIT 1) AS top_buyer
       FROM list_items li JOIN articles a ON a.id = li.article_id
      WHERE li.checked_at IS NOT NULL' . $nur('li') . '
      GROUP BY a.id, a.name
      ORDER BY cnt DESC, a.name
      LIMIT 10'
);
$st->execute();
$topArticles = $st->fetchAll();
$maxCnt = max(array_column($topArticles, 'cnt') ?: [0]);

$st = $db->prepare(
    'SELECT li.checked_at, a.name AS article, li.details, u.name AS user, l.name AS list
       FROM list_items li
       JOIN articles a ON a.id = li.article_id
       JOIN users u ON u.id = li.checked_by
       JOIN lists l ON l.id = li.list_id
      WHERE li.checked_at IS NOT NULL' . $nur('li') . '
      ORDER BY li.checked_at DESC, li.id DESC
      LIMIT 30'
);
$st->execute();
$recent = $st->fetchAll();

function fmt_dt(string $dt): string
{
    return date('d.m.Y H:i', (int)strtotime($dt));
}

page_header('Statistik', 'stats');
?>
<h1 class="h4 mb-3">Statistik<?= $listName !== '' ? ' <span class="text-muted fs-6">· ' . h($listName) . '</span>' : '' ?></h1>

<?php if (count($lists) > 1): ?>
    <div class="list-tabs mb-3">
        <a class="list-tab<?= $listId === 0 ? ' active' : '' ?>" href="stats.php">Alle Listen</a>
        <?php foreach ($lists as $l): ?>
            <a class="list-tab<?= $listId === (int)$l['id'] ? ' active' : '' ?><?= $l['archived'] ? ' archived' : '' ?>"
               href="stats.php?list=<?= (int)$l['id'] ?>"><?= h($l['name']) ?></a>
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
                    <td><?= h($r['article']) ?><?php if ($r['details']): ?> <span class="small text-muted"><?= h($r['details']) ?></span><?php endif; ?></td>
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
