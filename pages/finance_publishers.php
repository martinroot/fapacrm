<?php
declare(strict_types=1);
/** pages/finance_publishers.php — независимый контроль качества паблишеров по домену. */
csrf_check();
require_once __DIR__ . '/../lib/PublisherFilter.php';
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
$pubOur = []; $land = [];
if (preg_match('/^[A-Za-z0-9_]+$/', $clone)) {
  try {
    $r = $db->query("SELECT c1, COUNT(*) n, SUM(js>0) js_ok,
                            COUNT(DISTINCT CASE WHEN js>0 THEN click_id END) js_unique,
                            ROUND(SUM(cost),6) cost, ROUND(SUM(revenue),6) rev
                     FROM `$clone`.clicks WHERE ts>=UTC_DATE() AND campaign_id='" . $db->real_escape_string((string)$cid) . "'
                       AND c1<>'' GROUP BY c1");
    while ($r && ($x = $r->fetch_assoc())) $pubOur[(string)$x['c1']] = $x;
  } catch (Throwable $e) { /* нет таблицы */ }
  try {
    $r = $db->query("SELECT site_ref, SUM(event_type='video_watch10') w10, COUNT(DISTINCT uiq) users,
                            SUM(CASE WHEN event_type='page_view' THEN views ELSE 0 END) views
                     FROM `$clone`.landing_events WHERE ts>=UTC_DATE() GROUP BY site_ref");
    while ($r && ($x = $r->fetch_assoc())) $land[(string)$x['site_ref']] = $x;
  } catch (Throwable $e) { /* нет таблицы */ }
}
$vmDepth = null;
$r = $db->query("SELECT meta_json FROM crm_finance_ticks WHERE domain_id=" . $domainId
              . " AND kind='metric' AND connector='vibemetrics_today' ORDER BY ts DESC LIMIT 1");
if ($r && ($x = $r->fetch_row())) { $m = json_decode((string)$x[0], true); $vmDepth = is_array($m) ? ($m['depth'] ?? null) : null; }
$domainRev = 0.0;
$r = $db->query("SELECT ROUND(SUM(amount),6) FROM crm_finance_daily WHERE domain_id=" . $domainId
              . " AND kind='revenue' AND d=CURDATE()");
if ($r && ($x = $r->fetch_row())) $domainRev = (float)$x[0];

$q = $db->query('SELECT * FROM crm_publisher_filter WHERE domain_id=' . $domainId . ' LIMIT 1');
$crit = ($q && ($x = $q->fetch_assoc())) ? $x : PublisherFilter::defaults();
$pubVisitorTotal = max(1, array_sum(array_column($pubOur, 'js_unique')));

$rows = [];
foreach ($siteRows as $s) {
  $o = $pubOur[$s['zone']] ?? null;
  $l = $land[$s['zone']] ?? null;
  $rev = ($o && (float)($o['rev'] ?? 0) > 0) ? (float)$o['rev'] : ($o ? $domainRev * (int)($o['js_unique'] ?? 0) / $pubVisitorTotal : 0.0);
  $row = [
    'zone' => $s['zone'], 'bl' => $s['bl'], 'views' => $s['views'], 'k_clicks' => $s['clicks'],
    'spend' => $s['spend'], 'roi' => $s['roi'], 'cpm' => $s['cpm'], 'bid' => $s['bid'],
    'visitors' => $o ? (int)($o['js_unique'] ?? 0) : 0,
    'js_pct' => $s['clicks'] > 0 ? round((int)($o['js_unique'] ?? 0) / $s['clicks'] * 100, 1) : 0.0,
    'our_cost' => $o ? (float)$o['cost'] : 0.0,
    'our_rev' => $rev, 'rev_est' => !($o && (float)($o['rev'] ?? 0) > 0),
    'deep' => $vmDepth, 'w10' => $l ? (int)$l['w10'] : 0,
    'views_user' => ($l && (int)$l['users'] > 0) ? round((float)$l['views'] / (int)$l['users'], 1) : null,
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
      <th class="text-end" title="уникальный click_id с js=1 — уникальный посетитель">Уник. JS</th>
      <th class="text-end">Показы</th>
      <th class="text-end">Расход</th><th class="text-end">ROI</th><th class="text-end">CPM</th>
      <th class="text-end" title="уникальные JS-посетители / клики Kadam">JS %</th><th class="text-end">Наш расход</th>
      <th class="text-end">Наш доход</th><th class="text-end">Глубина</th><th class="text-end">10s+</th>
      <th class="text-end">Views/user</th><th>Качество</th>
    </tr></thead>
    <tbody>
    <?php if (!$rows): ?><tr><td colspan="15" class="text-center text-secondary">нет паблишеров по критериям</td></tr><?php endif; ?>
    <?php foreach ($rows as $r): ?>
      <tr<?= $r['why'] ? ' class="table-danger"' : '' ?>>
        <td><code><?= pf_h($r['zone']) ?></code></td>
        <td><?= $r['bl'] ? '<span class="badge text-bg-danger">BL</span>' : '—' ?></td>
        <td class="text-end"><?= pf_num($r['k_clicks'], 0) ?></td>
        <td class="text-end"><?= (int)$r['visitors'] ?></td>
        <td class="text-end"><?= pf_num($r['views'], 0) ?></td>
        <td class="text-end">$<?= pf_num($r['spend'], 4) ?></td>
        <td class="text-end" style="color:<?= $r['roi'] < 0 ? '#b00' : '#080' ?>"><?= pf_num($r['roi'], 1) ?>%</td>
        <td class="text-end">$<?= pf_num($r['cpm'], 4) ?></td>
        <td class="text-end" style="color:<?= $r['js_pct'] == 0 ? '#b00' : '#080' ?>"><?= pf_num($r['js_pct'], 1) ?>%</td>
        <td class="text-end">$<?= pf_num($r['our_cost'], 4) ?></td>
        <td class="text-end" title="<?= $r['rev_est'] ? 'оценка по доле кликов' : 'доход из кликов' ?>"><?= $r['our_rev'] > 0 ? ($r['rev_est'] ? '~' : '') . '$' . pf_num($r['our_rev'], 4) : '—' ?></td>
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
  Kadam — клики/показы/расход/ROI/CPM. «Уник. JS» — уникальный <code>click_id</code> с <code>js=1</code>, то есть уникальный посетитель; JS % = уник. JS / клики Kadam. «Наш доход» без пер-паблишер атрибуции показан оценкой <code>~</code>. Наши метрики — из <code><?= pf_h($clone) ?>.clicks</code> (<code>c1 = site_id</code>) и <code>landing_events</code>.
  Глубина — VibeMetrics по дому, «Наш доход» без пер-паблишер атрибуции показан оценкой <code>~</code>.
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
