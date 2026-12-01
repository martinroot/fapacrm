<?php
declare(strict_types=1);
/** pages/finance_publishers.php — независимый контроль качества паблишеров по домену. */
csrf_check();
require_once __DIR__ . '/../lib/PublisherFilter.php';
require_once __DIR__ . '/../lib/PublisherMetrics.php';
$db = db_connect();
function pf_h($v): string { return htmlspecialchars((string)$v, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'); }
function pf_num($v, int $d = 2): string { return number_format((float)$v, $d, '.', ' '); }
function pf_curl_json(string $url, string $token, ?array $body = null): array {
  $ch = curl_init($url);
  $h = ['Authorization: Bearer ' . $token, 'Accept: application/json', 'User-Agent: curl/8.5.0'];
  $opt = [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 60, CURLOPT_CONNECTTIMEOUT => 10, CURLOPT_ENCODING => '', CURLOPT_HTTPHEADER => $h];
  if ($body !== null) {
    $h[] = 'Content-Type: application/json'; $opt[CURLOPT_HTTPHEADER] = $h;
    $opt[CURLOPT_CUSTOMREQUEST] = 'POST'; $opt[CURLOPT_POSTFIELDS] = json_encode($body, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
  }
  curl_setopt_array($ch, $opt);
  $raw = curl_exec($ch); $code = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE); curl_close($ch);
  $j = json_decode((string)$raw, true);
  return ['http' => $code, 'json' => is_array($j) ? $j : [], 'raw' => (string)$raw];
}

$domainId = req_int('domain_id', 0);
$fresh = req_int('fresh', 0) === 1;
$q = $db->query('SELECT id, domain, db_name FROM crm_domains WHERE id=' . $domainId . " AND status='live' LIMIT 1");
$domain = ($q && ($x = $q->fetch_assoc())) ? $x : null;
if (!$domain) { echo '<div class="alert alert-danger">Домен не найден</div>'; return; }

$q = $db->query('SELECT campaign_id FROM crm_buy_campaigns WHERE domain_id=' . $domainId . ' AND is_enabled=1 LIMIT 1');
$cid = ($q && ($x = $q->fetch_row())) ? (int)$x[0] : 0;
$q = $db->query("SELECT params_json FROM crm_cron_jobs WHERE connector='kadam_cost_v1' AND is_enabled=1 ORDER BY updated_at DESC LIMIT 1");
$token = ($q && ($x = $q->fetch_row())) ? (string)(json_decode((string)$x[0], true)['bearer'] ?? '') : '';

$siteRows = [];
if ($cid > 0 && $token !== '') {
  $r = pf_curl_json('https://partners.kadam.net/api/v1/stats/sites', $token, [
    'page' => 1, 'perPage' => 200, 'filters' => ['campaignIds' => [$cid], 'view' => 'all'],
  ]);
  foreach ((array)($r['json']['data']['rows'] ?? []) as $s) {
    $siteRows[] = [
      'zone' => (string)($s['macrosId'] ?? ''), 'bl' => !empty($s['isInBlackList']),
      'views' => (float)str_replace([' ', '$'], '', (string)($s['views'] ?? 0)),
      'clicks' => (float)str_replace([' ', '$'], '', (string)($s['clicks'] ?? 0)),
      'spend' => (float)str_replace([' ', '$'], '', (string)($s['spending'] ?? 0)),
      'roi' => (float)($s['ROI'] ?? 0), 'cpm' => (float)($s['CPM'] ?? 0),
      'bid' => $s['bid'] ?? null,
    ];
  }
  usort($siteRows, static fn($a, $b) => $b['clicks'] <=> $a['clicks']);
}

$clone = (string)$domain['db_name'];
$pubOur = [];
if (preg_match('/^[A-Za-z0-9_]+$/', $clone)) {
  try {
    $clickRows = [];
    $r = $db->query("SELECT c1, click_id, js, page_views, watch10, watch_sec, cost, revenue
                     FROM `$clone`.clicks WHERE ts>=UTC_DATE() AND campaign_id='" . $db->real_escape_string((string)$cid) . "'
                       AND c1<>''");
    while ($r && ($x = $r->fetch_assoc())) $clickRows[] = $x;
    $pubOur = PublisherMetrics::byPublisher($clickRows);
  } catch (Throwable $e) { /* нет таблицы — наши метрики н/д */ }
}
$vmDepth = null;
$r = $db->query("SELECT meta_json FROM crm_finance_ticks WHERE domain_id=" . $domainId
              . " AND kind='metric' AND connector='vibemetrics_today' ORDER BY ts DESC LIMIT 1");
if ($r && ($x = $r->fetch_row())) { $m = json_decode((string)$x[0], true); $vmDepth = is_array($m) ? ($m['depth'] ?? null) : null; }
$q = $db->query('SELECT * FROM crm_publisher_filter WHERE domain_id=' . $domainId . ' LIMIT 1');
$crit = ($q && ($x = $q->fetch_assoc())) ? $x : PublisherFilter::defaults();
$rows = [];
foreach ($siteRows as $s) {
  $o = $pubOur[$s['zone']] ?? null;
  $row = [
    'zone' => $s['zone'], 'bl' => $s['bl'], 'views' => $s['views'], 'k_clicks' => $s['clicks'],
    'spend' => $s['spend'], 'roi' => $s['roi'], 'k_roi' => $s['roi'], 'cpm' => $s['cpm'],
    'visitors' => (int)($o['visitors'] ?? 0),
    'js_unique' => (int)($o['js_unique'] ?? 0),
    'js_pct' => (float)($o['js_pct'] ?? 0.0),
    'our_cost' => !empty($o['cost_known']) ? ($o['our_cost'] ?? null) : null,
    'our_rev' => !empty($o['revenue_known']) ? ($o['our_revenue'] ?? null) : null,
    'deep' => $vmDepth, 'w10' => (int)($o['watch10_unique'] ?? 0),
    'views_user' => $o['views_user'] ?? null,
  ];
  $row['why'] = PublisherFilter::fails($row, $crit);
  if (!empty($crit['hide_failing']) && $row['why']) continue;
  $rows[] = $row;
}
?>
<div class="d-flex flex-wrap align-items-center gap-2 mb-2">
  <h4 class="m-0">🎯 Паблишеры · <?= pf_h($domain['domain']) ?></h4>
  <a class="btn btn-sm btn-outline-secondary" href="menu.php?page=finance">← Finance</a>
  <a class="btn btn-sm btn-outline-secondary" href="menu.php?page=finance_geo&domain_id=<?= $domainId ?>">← GEO</a>
  <a class="btn btn-sm btn-outline-primary" href="menu.php?page=finance_publishers&domain_id=<?= $domainId ?>&fresh=1">⟳ Обновить</a>
  <span class="small text-secondary">РК <?= $cid ?> · UTC <?= gmdate('H:i:s') ?> · всего <?= count($rows) ?></span>
</div>
<form id="pfForm" class="card shadow-sm mb-3">
  <div class="card-body p-2">
    <div class="d-flex flex-wrap align-items-end gap-2 small">
      <div><label class="mb-0">Мин. кликов Kadam</label><input name="min_clicks" type="number" min="0" class="form-control form-control-sm" style="width:110px" value="<?= (int)$crit['min_clicks'] ?>"></div>
      <div><label class="mb-0">Макс. ROI %</label><input name="max_roi_pct" type="number" step="0.1" class="form-control form-control-sm" style="width:100px" value="<?= $crit['max_roi_pct'] === null ? '' : pf_h($crit['max_roi_pct']) ?>"></div>
      <div><label class="mb-0">Мин. JS %</label><input name="min_js_pct" type="number" step="0.1" class="form-control form-control-sm" style="width:95px" value="<?= $crit['min_js_pct'] === null ? '' : pf_h($crit['min_js_pct']) ?>"></div>
      <div><label class="mb-0">Мин. 10s+</label><input name="min_watch10" type="number" min="0" class="form-control form-control-sm" style="width:95px" value="<?= $crit['min_watch10'] === null ? '' : pf_h($crit['min_watch10']) ?>"></div>
      <div><label class="mb-0">Мин. views/user</label><input name="min_views_user" type="number" step="0.1" class="form-control form-control-sm" style="width:110px" value="<?= $crit['min_views_user'] === null ? '' : pf_h($crit['min_views_user']) ?>"></div>
      <div class="form-check"><input class="form-check-input" type="checkbox" name="blacklist_only" value="1" <?= !empty($crit['blacklist_only']) ? 'checked' : '' ?>><label class="form-check-label">только BL</label></div>
      <div class="form-check"><input class="form-check-input" type="checkbox" name="hide_failing" value="1" <?= !empty($crit['hide_failing']) ? 'checked' : '' ?>><label class="form-check-label">скрывать провалившие</label></div>
      <button type="button" class="btn btn-sm btn-primary" onclick="pfSave()">💾 Сохранить критерии</button>
      <span id="pfMsg" class="small"></span>
    </div>
  </div>
</form>
<div class="table-responsive">
  <table class="table table-sm table-striped table-hover align-middle">
    <thead class="table-light"><tr>
      <th>macrosId</th><th>BL</th><th class="text-end">Клики Kadam</th>
      <th class="text-end" title="COUNT DISTINCT click_id из таблицы clicks, сгруппировано по c1=macrosId">Уник. посетители</th>
      <th class="text-end" title="Уникальные click_id со значением js=1">Уник. JS</th>
      <th class="text-end">Показы Kadam</th>
      <th class="text-end">Расход</th><th class="text-end">ROI</th><th class="text-end">CPM</th>
      <th class="text-end" title="уникальные JS click_id / все уникальные click_id">JS %</th><th class="text-end">Наш расход</th>
      <th class="text-end">Наш доход</th><th class="text-end" title="VibeMetrics по домену, не по macrosId">Глубина сайта</th><th class="text-end">10s+ (click_id)</th>
      <th class="text-end">Views/user</th><th>Качество</th>
    </tr></thead>
    <tbody>
    <?php if (!$rows): ?><tr><td colspan="16" class="text-center text-secondary">нет паблишеров по критериям</td></tr><?php endif; ?>
    <?php foreach ($rows as $r): ?>
      <tr<?= $r['why'] ? ' class="table-danger"' : '' ?>>
        <td><code><?= pf_h($r['zone']) ?></code></td>
        <td><?= $r['bl'] ? '<span class="badge text-bg-danger">BL</span>' : '—' ?></td>
        <td class="text-end"><?= pf_num($r['k_clicks'], 0) ?></td>
        <td class="text-end"><?= (int)$r['visitors'] ?></td>
        <td class="text-end"><?= (int)$r['js_unique'] ?></td>
        <td class="text-end"><?= pf_num($r['views'], 0) ?></td>
        <td class="text-end">$<?= pf_num($r['spend'], 4) ?></td>
        <td class="text-end" style="color:<?= $r['roi'] < 0 ? '#b00' : '#080' ?>"><?= pf_num($r['roi'], 1) ?>%</td>
        <td class="text-end">$<?= pf_num($r['cpm'], 4) ?></td>
        <td class="text-end" style="color:<?= $r['js_pct'] == 0 ? '#b00' : '#080' ?>"><?= pf_num($r['js_pct'], 1) ?>%</td>
        <td class="text-end"><?= $r['our_cost'] !== null ? '$' . pf_num($r['our_cost'], 4) : 'н/д' ?></td>
        <td class="text-end" title="Только прямой revenue из clicks по click_id"><?= $r['our_rev'] !== null ? '$' . pf_num($r['our_rev'], 4) : 'н/д' ?></td>
        <td class="text-end"><?= $r['deep'] !== null ? (int)$r['deep'] . '%' : 'н/д' ?></td>
        <td class="text-end"><?= (int)$r['w10'] ?></td>
        <td class="text-end"><?= $r['views_user'] !== null ? pf_num($r['views_user'], 1) : 'н/д' ?></td>
        <td><?= $r['why'] ? '<span class="badge text-bg-warning">' . pf_h(implode('; ', $r['why'])) . '</span>' : '<span class="badge text-bg-success">ок</span>' ?></td>
      </tr>
    <?php endforeach; ?>
    </tbody>
  </table>
</div>
<div class="small text-secondary px-2 pb-3">
  Kadam — clicks, impressions, spend, ROI, CPM. Наши посетители, JS, 10s+, Views/user и прямые деньги считаются из одной таблицы <code><?= pf_h($clone) ?>.clicks</code>, по одному уникальному <code>click_id</code> в группе <code>c1 = macrosId</code>. JS % = уник. JS / уник. посетители. «Наш доход» — только прямой revenue из строки клика; без атрибуции показано <code>н/д</code>, распределения общего дохода по паблишерам нет. Глубина — VibeMetrics всего домена, не разбивка по macrosId.
</div>
<script>
const PF_CSRF = <?= json_encode(csrf_token()) ?>;
async function pfSave() {
  const form = document.getElementById('pfForm');
  const fd = new FormData(form);
  fd.set('action', 'publisher_filter_save');
  fd.set('domain_id', '<?= (int)$domainId ?>');
  fd.set('_csrf', PF_CSRF);
  try {
    const r = await fetch('api_buy_console.php', {method:'POST', body:fd}).then(x => x.json());
    document.getElementById('pfMsg').textContent = r.success ? 'критерии сохранены' : (r.error || 'ошибка');
    if (r.success) setTimeout(() => location.reload(), 500);
  } catch (e) { document.getElementById('pfMsg').textContent = e.message; }
}
</script>
