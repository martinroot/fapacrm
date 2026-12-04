<?php
declare(strict_types=1);
/** Per-minute traffic volume chart from JS-tracked clicks. */
require_once __DIR__ . '/../config.php';

function sm_params(): array
{
  $day = (string)($_GET['day'] ?? date('Y-m-d'));
  if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $day)) $day = date('Y-m-d');
  $hour = (int)($_GET['hour'] ?? date('H'));
  $hour = max(0, min(23, $hour));
  return [$day, $hour];
}

$err = '';
$by = [];
try {
  [$day, $hour] = sm_params();
  $from = $day . ' ' . sprintf('%02d', $hour) . ':00:00';
  $to = gmdate('Y-m-d H:i:s', strtotime($from . ' +1 hour'));
  for ($i = 0; $i < 60; $i++) {
    $label = sprintf('%02d:%02d', $hour, $i);
    $by[$label] = ['clicks' => 0, 'uniq_clicks' => 0, 'js_clicks' => 0, 'views' => 0];
  }

  $db = db_connect();
  $sql = "
    SELECT DATE_FORMAT(ts,'%H:%i') AS label,
           COUNT(*) AS clicks,
           COUNT(DISTINCT click_id) AS uniq_clicks,
           COUNT(DISTINCT CASE WHEN COALESCE(js,0)>0 THEN click_id END) AS js_clicks,
           SUM(COALESCE(page_views,0)) AS views
    FROM clicks
    WHERE ts >= ? AND ts < ?
      AND COALESCE(campaign_id,'') <> '1'
    GROUP BY DATE_FORMAT(ts,'%H:%i')
    ORDER BY label";
  $st = $db->prepare($sql);
  if (!$st) throw new RuntimeException($db->error);
  $st->bind_param('ss', $from, $to);
  $st->execute();
  $res = $st->get_result();
  while ($r = $res->fetch_assoc()) {
    $label = (string)($r['label'] ?? '');
    if (!isset($by[$label])) continue;
    $by[$label] = [
      'clicks' => (int)($r['clicks'] ?? 0),
      'uniq_clicks' => (int)($r['uniq_clicks'] ?? 0),
      'js_clicks' => (int)($r['js_clicks'] ?? 0),
      'views' => (int)($r['views'] ?? 0),
    ];
  }
  $st->close();
} catch (Throwable $e) {
  $err = $e->getMessage();
}

$maxClicks = 0;
$totClicks = $totUniq = $totJs = $totViews = 0;
foreach ($by as $d) {
  $maxClicks = max($maxClicks, (int)$d['clicks']);
  $totClicks += (int)$d['clicks'];
  $totUniq += (int)$d['uniq_clicks'];
  $totJs += (int)$d['js_clicks'];
  $totViews += (int)$d['views'];
}
$nonZero = array_filter($by, fn($d) => (int)$d['clicks'] > 0 || (int)$d['views'] > 0);
?>
<div class="d-flex justify-content-between align-items-center mb-3">
  <h3 class="mb-0">⏱️ График объёма по минутам</h3>
  <a class="btn btn-sm btn-outline-secondary" href="menu.php?page=dashboard">← Назад</a>
</div>
<?php if ($err !== ''): ?><div class="alert alert-danger"><?=h($err)?></div><?php endif; ?>

<form class="row g-2 mb-3" method="get">
  <input type="hidden" name="page" value="stats_minute">
  <div class="col-auto"><input class="form-control form-control-sm" type="date" name="day" value="<?=h($day ?? date('Y-m-d'))?>"></div>
  <div class="col-auto">
    <select class="form-select form-select-sm" name="hour">
      <?php for ($i = 0; $i < 24; $i++): ?>
        <option value="<?=$i?>" <?=((int)($hour ?? 0) === $i ? 'selected' : '')?>><?=sprintf('%02d', $i)?>:00</option>
      <?php endfor; ?>
    </select>
  </div>
  <div class="col-auto"><button class="btn btn-sm btn-primary" type="submit">Показать</button></div>
</form>

<div class="row g-2 mb-3">
  <div class="col-6 col-md-3"><div class="card"><div class="card-body py-2"><div class="small text-muted">Клики</div><div class="h6 mb-0"><?=number_format($totClicks)?></div></div></div></div>
  <div class="col-6 col-md-3"><div class="card"><div class="card-body py-2"><div class="small text-muted">Уник. клики</div><div class="h6 mb-0"><?=number_format($totUniq)?></div></div></div></div>
  <div class="col-6 col-md-3"><div class="card"><div class="card-body py-2"><div class="small text-muted">JS-клики</div><div class="h6 mb-0"><?=number_format($totJs)?></div></div></div></div>
  <div class="col-6 col-md-3"><div class="card"><div class="card-body py-2"><div class="small text-muted">Просмотры</div><div class="h6 mb-0"><?=number_format($totViews)?></div></div></div></div>
</div>

<div class="card mb-3">
  <div class="card-header">Объём кликов по минутам, <?=h((string)($day ?? ''))?> <?=sprintf('%02d', (int)($hour ?? 0))?>:00</div>
  <div class="card-body">
    <div style="height:220px; display:flex; align-items:flex-end; gap:2px; overflow-x:auto;">
      <?php foreach ($by as $label => $d): ?>
        <?php
          $pct = $maxClicks > 0 ? max(1, (int)round((int)$d['clicks'] / $maxClicks * 100)) : 0;
          $min = substr($label, -2);
          $showLabel = ((int)$min % 5 === 0);
        ?>
        <div style="flex:1 0 7px; height:100%; display:flex; flex-direction:column; justify-content:flex-end;" title="<?=h($label)?> — кликов <?=(int)$d['clicks']?>, просмотров <?=(int)$d['views']?>">
          <div class="bg-primary" style="height:<?=$pct?>%; border-radius:2px 2px 0 0; min-height:1px;"></div>
          <div class="text-center text-muted" style="font-size:9px; height:14px;"><?=$showLabel ? h($min) : ''?></div>
        </div>
      <?php endforeach; ?>
    </div>
    <div class="small text-muted mt-2">Внутренние клики <code>campaign_id=1</code> исключены. Время — как в БД <code>clicks.ts</code>.</div>
  </div>
</div>

<div class="table-responsive">
  <table class="table table-sm table-striped">
    <thead><tr><th>Минута</th><th class="text-end">Клики</th><th class="text-end">Уник. клики</th><th class="text-end">JS-клики</th><th class="text-end">Просмотры</th></tr></thead>
    <tbody>
    <?php if (!$nonZero): ?><tr><td colspan="5" class="text-center text-muted">Нет данных за этот час.</td></tr><?php endif; ?>
    <?php foreach ($nonZero as $label => $d): ?>
      <tr>
        <td><?=h((string)$label)?></td>
        <td class="text-end"><?=number_format((int)$d['clicks'])?></td>
        <td class="text-end"><?=number_format((int)$d['uniq_clicks'])?></td>
        <td class="text-end"><?=number_format((int)$d['js_clicks'])?></td>
        <td class="text-end"><?=number_format((int)$d['views'])?></td>
      </tr>
    <?php endforeach; ?>
    </tbody>
  </table>
</div>
