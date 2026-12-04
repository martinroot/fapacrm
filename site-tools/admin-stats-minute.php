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

function sm_live24(mysqli $db): array
{
  $sql = "
    SELECT DATE_FORMAT(ts,'%Y-%m-%d %H:%i') AS label,
           SUM(COALESCE(cost,0)) AS spend,
           SUM(COALESCE(revenue,0)) AS revenue
    FROM clicks
    WHERE ts >= DATE_SUB(NOW(), INTERVAL 24 HOUR)
      AND COALESCE(campaign_id,'') <> '1'
    GROUP BY DATE_FORMAT(ts,'%Y-%m-%d %H:%i')
    ORDER BY label";
  $st = $db->prepare($sql);
  if (!$st) throw new RuntimeException($db->error);
  $st->execute();
  $res = $st->get_result();
  $points = []; $cumSpend = 0.0; $cumRevenue = 0.0;
  while ($r = $res->fetch_assoc()) {
    $cumSpend += (float)($r['spend'] ?? 0);
    $cumRevenue += (float)($r['revenue'] ?? 0);
    $points[] = [
      'label' => (string)($r['label'] ?? ''),
      'spend' => (float)($r['spend'] ?? 0),
      'revenue' => (float)($r['revenue'] ?? 0),
      'cum_spend' => $cumSpend,
      'cum_revenue' => $cumRevenue,
    ];
  }
  $st->close();
  return ['points'=>$points, 'spend'=>$cumSpend, 'revenue'=>$cumRevenue];
}

$err = '';
$by = [];
$live = ['points'=>[], 'spend'=>0.0, 'revenue'=>0.0];
try {
  [$day, $hour] = sm_params();
  $from = $day . ' ' . sprintf('%02d', $hour) . ':00:00';
  $to = gmdate('Y-m-d H:i:s', strtotime($from . ' +1 hour'));
  for ($i = 0; $i < 60; $i++) {
    $label = sprintf('%02d:%02d', $hour, $i);
    $by[$label] = ['clicks' => 0, 'uniq_clicks' => 0, 'js_clicks' => 0, 'views' => 0];
  }

  $db = db_connect();
  $live = sm_live24($db);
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

$livePoints = (array)($live['points'] ?? []);
$maxCum = 0.0;
foreach ($livePoints as $p) $maxCum = max($maxCum, (float)($p['cum_spend'] ?? 0), (float)($p['cum_revenue'] ?? 0));
if ($maxCum <= 0) $maxCum = 1.0;
$chartW = 1000; $chartH = 180; $chartN = max(1, count($livePoints) - 1);
$chartSpend = []; $chartRevenue = [];
foreach ($livePoints as $i => $p) {
  $x = $chartN > 0 ? ($i / $chartN) * $chartW : 0;
  $ys = $chartH - ((float)($p['cum_spend'] ?? 0) / $maxCum) * $chartH;
  $yr = $chartH - ((float)($p['cum_revenue'] ?? 0) / $maxCum) * $chartH;
  $chartSpend[] = sprintf('%.1f,%.1f', $x, $ys);
  $chartRevenue[] = sprintf('%.1f,%.1f', $x, $yr);
}
$tableLive = array_slice($livePoints, -60);
?>
<script>setTimeout(function(){ location.reload(); }, 60000);</script>
<div class="d-flex justify-content-between align-items-center mb-3">
  <h3 class="mb-0">⏱️ График объёма по минутам</h3>
  <a class="btn btn-sm btn-outline-secondary" href="menu.php?page=dashboard">← Назад</a>
</div>
<?php if ($err !== ''): ?><div class="alert alert-danger"><?=h($err)?></div><?php endif; ?>

<div class="card mb-3" id="live24">
  <div class="card-header d-flex justify-content-between">
    <span>Live 24h — нарастающий итог</span>
    <span class="small text-muted">обновление раз в 60 сек</span>
  </div>
  <div class="card-body">
    <div class="row g-2 mb-3">
      <div class="col-6 col-md-3"><div class="card"><div class="card-body py-2"><div class="small text-muted">Расход Kadam</div><div class="h6 mb-0">$<?=number_format((float)($live['spend'] ?? 0), 4)?></div></div></div></div>
      <div class="col-6 col-md-3"><div class="card"><div class="card-body py-2"><div class="small text-muted">Доход Сетки</div><div class="h6 mb-0">$<?=number_format((float)($live['revenue'] ?? 0), 4)?></div></div></div></div>
    </div>
    <div style="overflow-x:auto;">
      <svg viewBox="0 0 <?=$chartW?> <?=$chartH + 20?>" width="100%" height="220" preserveAspectRatio="none" role="img" aria-label="cumulative chart">
        <line x1="0" y1="<?=$chartH?>" x2="<?=$chartW?>" y2="<?=$chartH?>" stroke="#ccc" />
        <?php if ($chartSpend): ?><polyline fill="none" stroke="#dc3545" stroke-width="2" points="<?=h(implode(' ', $chartSpend))?>" />><?php endif; ?>
        <?php if ($chartRevenue): ?><polyline fill="none" stroke="#198754" stroke-width="2" points="<?=h(implode(' ', $chartRevenue))?>" />><?php endif; ?>
      </svg>
    </div>
    <div class="small text-muted">
      <span class="text-danger">●</span> Расход Kadam &nbsp; <span class="text-success">●</span> Доход Сетки &nbsp;
      cumulative по минутным бакетам <code>clicks.cost</code> / <code>clicks.revenue</code>.
    </div>
  </div>
</div>

<div class="card mb-3">
  <div class="card-header">Eжеминутная таблица — последние 60 минут</div>
  <div class="table-responsive">
    <table class="table table-sm table-striped mb-0">
      <thead><tr><th>Минута</th><th class="text-end">Расход Kadam</th><th class="text-end">Доход Сетки</th><th class="text-end">Cumulative spend</th><th class="text-end">Cumulative revenue</th></tr></thead>
      <tbody>
      <?php if (!$tableLive): ?><tr><td colspan="5" class="text-center text-muted">Нет данных за 24 часа.</td></tr><?php endif; ?>
      <?php foreach ($tableLive as $p): ?>
        <tr>
          <td><?=h((string)($p['label'] ?? ''))?></td>
          <td class="text-end">$<?=number_format((float)($p['spend'] ?? 0), 4)?></td>
          <td class="text-end">$<?=number_format((float)($p['revenue'] ?? 0), 4)?></td>
          <td class="text-end">$<?=number_format((float)($p['cum_spend'] ?? 0), 4)?></td>
          <td class="text-end">$<?=number_format((float)($p['cum_revenue'] ?? 0), 4)?></td>
        </tr>
      <?php endforeach; ?>
      </tbody>
    </table>
  </div>
</div>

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
