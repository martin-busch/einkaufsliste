<?php
declare(strict_types=1);
require_once __DIR__ . '/inc/bootstrap.php';
require_once __DIR__ . '/inc/layout.php';

require_login();
$db = db();

$totals = $db->query(
    'SELECT
        (SELECT COUNT(*) FROM purchases WHERE finished_at IS NOT NULL) AS purchases,
        (SELECT COUNT(*) FROM list_items WHERE checked_at IS NOT NULL) AS bought,
        (SELECT COUNT(*) FROM articles) AS articles'
)->fetch();

$byUser = $db->query(
    'SELECT u.name, u.image,
            COUNT(li.id) AS bought,
            (SELECT COUNT(*) FROM purchases p WHERE p.started_by = u.id AND p.finished_at IS NOT NULL) AS purchases
       FROM users u
       LEFT JOIN list_items li ON li.checked_by = u.id AND li.checked_at IS NOT NULL
      GROUP BY u.id, u.name, u.image
     HAVING bought > 0 OR purchases > 0
      ORDER BY bought DESC'
)->fetchAll();
$maxBought = max(array_column($byUser, 'bought') ?: [0]);

$topArticles = $db->query(
    'SELECT a.name, COUNT(*) AS cnt,
            (SELECT u.name FROM list_items x JOIN users u ON u.id = x.checked_by
              WHERE x.article_id = a.id AND x.checked_at IS NOT NULL
              GROUP BY u.id, u.name ORDER BY COUNT(*) DESC, u.name LIMIT 1) AS top_buyer
       FROM list_items li JOIN articles a ON a.id = li.article_id
      WHERE li.checked_at IS NOT NULL
      GROUP BY a.id, a.name
      ORDER BY cnt DESC, a.name
      LIMIT 10'
)->fetchAll();
$maxCnt = max(array_column($topArticles, 'cnt') ?: [0]);

$recent = $db->query(
    'SELECT li.checked_at, a.name AS article, li.details, u.name AS user
       FROM list_items li
       JOIN articles a ON a.id = li.article_id
       JOIN users u ON u.id = li.checked_by
      WHERE li.checked_at IS NOT NULL
      ORDER BY li.checked_at DESC, li.id DESC
      LIMIT 30'
)->fetchAll();

function fmt_dt(string $dt): string
{
    return date('d.m.Y H:i', (int)strtotime($dt));
}

page_header('Statistik', 'stats');
?>
<h1 class="h4 mb-3">Statistik</h1>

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
            <thead><tr><th class="ps-3">Wann</th><th>Wer</th><th>Was</th></tr></thead>
            <tbody>
            <?php if (!$recent): ?>
                <tr><td colspan="3" class="text-muted ps-3">Noch keine Daten.</td></tr>
            <?php endif; ?>
            <?php foreach ($recent as $r): ?>
                <tr>
                    <td class="ps-3 small text-muted text-nowrap"><?= h(fmt_dt($r['checked_at'])) ?></td>
                    <td class="small"><?= h($r['user']) ?></td>
                    <td><?= h($r['article']) ?><?php if ($r['details']): ?> <span class="small text-muted"><?= h($r['details']) ?></span><?php endif; ?></td>
                </tr>
            <?php endforeach; ?>
            </tbody>
        </table>
    </div>
</div>
<?php page_footer(); ?>
