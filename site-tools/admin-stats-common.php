<?php
declare(strict_types=1);
/** Shared JS-based traffic statistics renderer for the site admin. */

function stats_dates(): array
{
  $today = new DateTimeImmutable('today');
  $to = (string)($_GET['to'] ?? $today->format('Y-m-d'));
  $from = (string)($_GET['from'] ?? $today->modify('-13 days')->format('Y-m-d'));
  $re = '/^\d{4}-\d{2}-\d{2}$/';
  if (!preg_match($re, $from) || !preg_match($re, $to)) {
    $from = $today->modify('-13 days')->format('Y-m-d');
    $to = $today->format('Y-m-d');
  }
  if ($from > $to) [$from, $to] = [$to, $from];
  return [$from, $to];
}

function stats_rows(mysqli $db, string $from, string $to, string $mode): array
{
  if ($mode === 'day') {
    $label = 'DATE(ts)';
  } elseif ($mode === 'country') {
    $label = "COALESCE(NULLIF(UPPER(TRIM(country)),''),'ZZ')";
  } else {
    throw new RuntimeException('unknown stats mode');
  }

  $sql = "
    SELECT {$label} AS label,
           COUNT(DISTINCT click_id) AS visitors,
           SUM(COALESCE(page_views,0)) AS views,
           SUM(COALESCE(watch10,0)) AS videos,
           COUNT(DISTINCT CASE WHEN COALESCE(js,0)>0 THEN click_id END) AS js_hits,
           ROUND(SUM(COALESCE(page_views,0)) / NULLIF(COUNT(DISTINCT click_id),0), 2) AS depth,
           ROUND(100.0 * COUNT(DISTINCT CASE WHEN COALESCE(js,0)>0 THEN click_id END)
                 / NULLIF(COUNT(DISTINCT click_id),0), 1) AS js_pct
    FROM clicks
    WHERE ts >= ? AND ts < DATE_ADD(?, INTERVAL 1 DAY)
      AND COALESCE(campaign_id,'') <> '1'
      AND (COALESCE(js,0)>0 OR COALESCE(page_views,0)>0 OR COALESCE(watch10,0)>0
           OR COALESCE(scroll_max,0)>0 OR COALESCE(active_sec,0)>0)
    GROUP BY {$label}
    ORDER BY label DESC";
  $st = $db->prepare($sql);
  if (!$st) throw new RuntimeException($db->error);
  $st->bind_param('ss', $from, $to);
  $st->execute();
  $res = $st->get_result();
  $rows = [];
  while ($r = $res->fetch_assoc()) $rows[] = $r;
  $st->close();
  $money = stats_money_rows($db, $from, $to, $mode);
  foreach ($rows as &$r) {
    $m = $money[(string)($r['label'] ?? '')] ?? ['spend'=>0.0, 'revenue'=>0.0];
    $r['spend'] = $m['spend'];
    $r['revenue'] = $m['revenue'];
  }
  unset($r);
  return $rows;
}

function stats_money_rows(mysqli $db, string $from, string $to, string $mode): array
{
  if ($mode === 'day') $label = 'DATE(ts)';
  elseif ($mode === 'country') $label = "COALESCE(NULLIF(UPPER(TRIM(country)),''),'ZZ')";
  else return [];
  $sql = "SELECT {$label} AS label,
                 SUM(COALESCE(cost,0)) AS spend,
                 SUM(COALESCE(revenue,0)) AS revenue
          FROM clicks
          WHERE ts >= ? AND ts < DATE_ADD(?, INTERVAL 1 DAY)
            AND COALESCE(campaign_id,'') <> '1'
          GROUP BY {$label}";
  $st = $db->prepare($sql);
  if (!$st) return [];
  $st->bind_param('ss', $from, $to); $st->execute();
  $res = $st->get_result(); $out = [];
  while ($r = $res->fetch_assoc()) {
    $out[(string)$r['label']] = ['spend'=>(float)($r['spend'] ?? 0), 'revenue'=>(float)($r['revenue'] ?? 0)];
  }
  $st->close();
  return $out;
}

function stats_totals(array $rows): array
{
  $visitors = $views = $videos = $jsHits = 0;
  $spend = $revenue = 0.0;
  foreach ($rows as $r) {
    $visitors += (int)($r['visitors'] ?? 0);
    $views += (int)($r['views'] ?? 0);
    $videos += (int)($r['videos'] ?? 0);
    $jsHits += (int)($r['js_hits'] ?? 0);
    $spend += (float)($r['spend'] ?? 0);
    $revenue += (float)($r['revenue'] ?? 0);
  }
  return [
    'visitors' => $visitors,
    'views' => $views,
    'videos' => $videos,
    'spend' => $spend,
    'revenue' => $revenue,
    'depth' => $visitors > 0 ? round($views / $visitors, 2) : 0,
    'js_pct' => $visitors > 0 ? round(100.0 * $jsHits / $visitors, 1) : 0,
  ];
}

function stats_render(string $title, string $pageKey, string $labelTitle, array $rows, string $from, string $to): void
{
  $t = stats_totals($rows);
  ?>
  <div class="d-flex justify-content-between align-items-center mb-3">
    <h3 class="mb-0"><?=h($title)?></h3>
    <a class="btn btn-sm btn-outline-secondary" href="menu.php?page=dashboard">← Назад</a>
  </div>

  <form class="row g-2 mb-3" method="get">
    <input type="hidden" name="page" value="<?=h($pageKey)?>">
    <div class="col-auto"><input class="form-control form-control-sm" type="date" name="from" value="<?=h($from)?>"></div>
    <div class="col-auto"><input class="form-control form-control-sm" type="date" name="to" value="<?=h($to)?>"></div>
    <div class="col-auto"><button class="btn btn-sm btn-primary" type="submit">Показать</button></div>
  </form>

  <div class="row g-2 mb-3">
    <div class="col-6 col-md-2"><div class="card"><div class="card-body py-2"><div class="small text-muted">Посетители</div><div class="h6 mb-0"><?=number_format($t['visitors'])?></div></div></div></div>
    <div class="col-6 col-md-2"><div class="card"><div class="card-body py-2"><div class="small text-muted">Просмотры</div><div class="h6 mb-0"><?=number_format($t['views'])?></div></div></div></div>
    <div class="col-6 col-md-2"><div class="card"><div class="card-body py-2"><div class="small text-muted">Видео</div><div class="h6 mb-0"><?=number_format($t['videos'])?></div></div></div></div>
    <div class="col-6 col-md-2"><div class="card"><div class="card-body py-2"><div class="small text-muted">Расход</div><div class="h6 mb-0">$<?=number_format((float)$t['spend'], 2)?></div></div></div></div>
    <div class="col-6 col-md-2"><div class="card"><div class="card-body py-2"><div class="small text-muted">Доход</div><div class="h6 mb-0">$<?=number_format((float)$t['revenue'], 2)?></div></div></div></div>
    <div class="col-6 col-md-2"><div class="card"><div class="card-body py-2"><div class="small text-muted">Глубина</div><div class="h6 mb-0"><?=number_format((float)$t['depth'], 2)?></div></div></div></div>
    <div class="col-6 col-md-2"><div class="card"><div class="card-body py-2"><div class="small text-muted">JS</div><div class="h6 mb-0"><?=number_format((float)$t['js_pct'], 1)?>%</div></div></div></div>
  </div>

  <div class="small text-muted mb-2">Данные JS-трекинга: только события `js_ready`, `page_view`, `behavior`, `video_watch10`.</div>

  <div class="table-responsive">
    <table class="table table-sm table-striped align-middle">
      <thead><tr>
        <th><?=h($labelTitle)?></th><th class="text-end">Посетители</th><th class="text-end">Просмотры</th>
        <th class="text-end">Видео</th><th class="text-end">Расход</th><th class="text-end">Доход</th><th class="text-end">Глубина</th><th class="text-end">JS</th>
      </tr></thead>
      <tbody>
      <?php if (!$rows): ?>
        <tr><td colspan="8" class="text-center text-muted">Нет данных за период.</td></tr>
      <?php else: ?>
        <?php foreach ($rows as $r): ?>
          <tr>
            <td><?=h((string)$r['label'])?></td>
            <td class="text-end"><?=number_format((int)($r['visitors'] ?? 0))?></td>
            <td class="text-end"><?=number_format((int)($r['views'] ?? 0))?></td>
            <td class="text-end"><?=number_format((int)($r['videos'] ?? 0))?></td>
            <td class="text-end">$<?=number_format((float)($r['spend'] ?? 0), 2)?></td>
            <td class="text-end">$<?=number_format((float)($r['revenue'] ?? 0), 2)?></td>
            <td class="text-end"><?=number_format((float)($r['depth'] ?? 0), 2)?></td>
            <td class="text-end"><?=number_format((float)($r['js_pct'] ?? 0), 1)?>%</td>
          </tr>
        <?php endforeach; ?>
      <?php endif; ?>
      </tbody>
    </table>
  </div>
  <?php
}
