<?php
// /cmd/pages/publishers.php
declare(strict_types=1);

require_once __DIR__ . '/../config.php';
require_once __DIR__ . '/../site-tools/kadam-write-lock.php';
require_once __DIR__ . '/../site-tools/publisher-mode.php';
global $DB_NAME, $CFG;

$conn = db_connect($DB_NAME);
$conn->set_charset('utf8mb4');

error_reporting(E_ALL);
ini_set('display_errors', '1');

if (!function_exists('h')) {
  function h($s): string { return htmlspecialchars((string)$s, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'); }
}
if (!function_exists('req_param')) {
  function req_param(string $key, $default = null) { return $_REQUEST[$key] ?? $default; }
}

$isCron = ((string)req_param('cron', '') === '1');

/** --- cron safety: optional key --- */
if ($isCron) {
  // чтобы JSON не ломался варнингами/нотисами
  ini_set('display_errors', '0');

  $cronErrors = [];
  set_error_handler(function($errno, $errstr, $errfile, $errline) use (&$cronErrors) {
    $cronErrors[] = [
      'errno' => $errno,
      'err'   => $errstr,
      'file'  => basename((string)$errfile),
      'line'  => (int)$errline,
    ];
    return true; // suppress output
  });

  register_shutdown_function(function() use (&$cronErrors) {
    $e = error_get_last();
    if ($e && in_array($e['type'], [E_ERROR, E_PARSE, E_CORE_ERROR, E_COMPILE_ERROR], true)) {
      if (!headers_sent()) {
        http_response_code(500);
        header('Content-Type: application/json; charset=utf-8');
      }
      echo json_encode([
        'ok' => false,
        'fatal' => [
          'type' => $e['type'],
          'message' => $e['message'],
          'file' => basename((string)$e['file']),
          'line' => (int)$e['line'],
        ],
        'php_errors' => $cronErrors,
      ], JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT);
    }
  });

  $cronKey = (string)($CFG['CRON_KEY'] ?? '');
  if ($cronKey !== '') {
    $reqKey = (string)req_param('key', '');
    if (!hash_equals($cronKey, $reqKey)) {
      http_response_code(403);
      header('Content-Type: application/json; charset=utf-8');
      echo json_encode(['ok'=>false,'error'=>'CRON_KEY invalid'], JSON_UNESCAPED_UNICODE|JSON_PRETTY_PRINT);
      $conn->close();
      exit;
    }
  }
}

function col_exists(mysqli $conn, string $table, string $col): bool {
  $t = $conn->real_escape_string($table);
  $c = $conn->real_escape_string($col);
  $res = $conn->query("SHOW COLUMNS FROM `{$t}` LIKE '{$c}'");
  $ok = ($res && $res->num_rows > 0);
  if ($res) $res->free();
  return $ok;
}

function table_exists(mysqli $conn, string $table): bool {
  $t = $conn->real_escape_string($table);
  $res = $conn->query("SHOW TABLES LIKE '{$t}'");
  $ok = ($res && $res->num_rows > 0);
  if ($res) $res->free();
  return $ok;
}

/* ---------- Kadam v1 publisher blacklist ---------- */
const PB_API = 'https://partners.kadam.net/api/v1';

function pb_bearer(mysqli $conn): string {
  $q = $conn->query('SELECT bearer FROM fapacrm.v_babe_kadam_bearer LIMIT 1');
  $r = $q ? $q->fetch_assoc() : null;
  return trim((string)($r['bearer'] ?? ''));
}
function pb_campaign_id(mysqli $conn): int {
  $q = $conn->query("SELECT setting_value FROM site_buy_settings WHERE setting_key='kadam_campaign_id' LIMIT 1");
  $r = $q ? $q->fetch_assoc() : null;
  return (int)($r['setting_value'] ?? 948645);
}
function pb_http(string $path, string $method = 'GET', ?array $body = null, string $token = ''): array {
  if ($token === '') $token = (string)($GLOBALS['pb_token'] ?? '');
  $ch = curl_init(PB_API.$path);
  $headers = ['Authorization: Bearer '.$token, 'Content-Type: application/json', 'Accept: application/json', 'User-Agent: curl/8.5.0'];
  $opt = [CURLOPT_CUSTOMREQUEST=>$method, CURLOPT_RETURNTRANSFER=>true, CURLOPT_TIMEOUT=>60,
          CURLOPT_CONNECTTIMEOUT=>10, CURLOPT_HTTPHEADER=>$headers, CURLOPT_ENCODING=>''];
  if ($body !== null) $opt[CURLOPT_POSTFIELDS] = json_encode($body, JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES);
  curl_setopt_array($ch, $opt);
  $raw = curl_exec($ch); $http = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE); curl_close($ch);
  return ['http'=>$http, 'raw'=>$raw===false?'':(string)$raw, 'json'=>json_decode((string)$raw,true)];
}
function pb_zones(array $ids): array {
  $out = [];
  foreach ($ids as $id) {
    $id = trim((string)$id);
    if ($id === '' || $id === '[empty]' || !preg_match('/^\d{6,32}$/', $id)) continue;
    $out[$id] = $id;
  }
  return array_values($out);
}
function pb_readback(string $token, int $campaignId, string $from, string $to, array $zones): array {
  $want = array_fill_keys($zones, true); $found = []; $page = 1;
  do {
    $body = ['page'=>$page, 'perPage'=>500, 'filters'=>[
      'dateFrom'=>$from, 'dateTo'=>$to, 'timezone'=>3,
      'campaignIds'=>[$campaignId], 'view'=>'blacklist']];
    $r = pb_http('/stats/sites','POST',$body,$token);
    if ($r['http'] !== 200 || empty($r['json']['success'])) break;
    $rows = (array)($r['json']['data']['rows'] ?? []);
    foreach ($rows as $row) {
      if (!is_array($row)) continue;
      $id = (string)($row['macrosId'] ?? '');
      if (isset($want[$id]) && !empty($row['isInBlackList'])) $found[$id] = true;
    }
    $hasNext = !empty($r['json']['data']['isHasNextPage']);
    $page++;
  } while ($hasNext && $page < 50);
  return ['confirmed'=>array_values($found), 'count'=>count($found), 'missing'=>array_values(array_diff($zones, array_keys($found)))];
}
function pb_wl_campaign_update(string $token, int $campaignId, array $zones, string $op): array
{
  $g = pb_http('/campaigns/' . $campaignId, 'GET', null, $token);
  if ($g['http'] !== 200 || empty($g['json']['success'])) {
    return ['ok'=>false, 'error'=>'get_campaign_failed_' . $g['http']];
  }
  $campaign = (array)($g['json']['data'] ?? []);
  $current = (array)($campaign['sites'] ?? []);
  $oldMode = (int)($current['mode'] ?? 0);
  $oldList = [];
  foreach ((array)($current['list'] ?? []) as $id) $oldList[(string)(int)$id] = (string)(int)$id;

  foreach ($zones as $z) $oldList[(string)$z] = (string)$z;
  if ($op === 'remove') {
    foreach ($zones as $z) unset($oldList[(string)$z]);
    $newMode = $oldMode === 1 && $oldList ? 1 : 0;
  } else {
    $newMode = 1;
  }
  $newList = array_values($oldList); sort($newList);

  $payload = $campaign;
  $payload['sites'] = ['mode'=>$newMode, 'list'=>array_map('intval', $newList)];
  $v = pb_http('/campaigns/validate', 'POST', $payload, $token);
  $vj = is_array($v['json'] ?? null) ? $v['json'] : [];
  if ($v['http'] !== 200 || empty($vj['success'])) {
    return ['ok'=>false, 'error'=>'validate_failed_' . $v['http'], 'validate_raw'=>substr($v['raw'],0,300)];
  }
  $u = pb_http('/campaigns/' . $campaignId . '/update', 'PUT', $payload, $token);
  if ($u['http'] < 200 || $u['http'] >= 300) {
    return ['ok'=>false, 'error'=>'update_failed_' . $u['http'], 'update_raw'=>substr($u['raw'],0,300)];
  }
  $rb = pb_http('/campaigns/' . $campaignId, 'GET', null, $token);
  $rbj = is_array($rb['json'] ?? null) ? $rb['json'] : [];
  $after = (array)(($rbj['data'] ?? [])['sites'] ?? []);
  $afterMode = (int)($after['mode'] ?? -1);
  $afterList = [];
  foreach ((array)($after['list'] ?? []) as $id) $afterList[] = (string)(int)$id;
  sort($afterList);
  $ok = $afterMode === $newMode && $afterList === $newList;
  return ['ok'=>$ok, 'op'=>$op, 'mode'=>$newMode, 'list'=>$newList,
          'before_mode'=>$oldMode, 'readback_mode'=>$afterMode, 'readback_list'=>$afterList,
          'validate_http'=>$v['http'], 'update_http'=>$u['http'],
          'error'=>$ok ? null : 'readback_mismatch', 'raw'=>substr($u['raw'],0,300)];
}
function pb_blacklist_ids(string $token, int $campaignId, string $from, string $to): array
{
  $ids = []; $page = 1;
  do {
    $body = ['page'=>$page, 'perPage'=>500, 'filters'=>[
      'dateFrom'=>$from, 'dateTo'=>$to, 'timezone'=>3,
      'campaignIds'=>[$campaignId], 'view'=>'blacklist']];
    $r = pb_http('/stats/sites','POST',$body,$token);
    if ($r['http'] !== 200 || empty($r['json']['success'])) break;
    foreach ((array)($r['json']['data']['rows'] ?? []) as $row) {
      if (!is_array($row)) continue;
      if (empty($row['isInBlackList'])) continue;
      $id = (string)($row['macrosId'] ?? '');
      if ($id !== '') $ids[$id] = true;
    }
    $hasNext = !empty($r['json']['data']['isHasNextPage']);
    $page++;
  } while ($hasNext && $page < 50);
  return array_keys($ids);
}
/* ---------- defaults / period ---------- */
$today   = (new DateTime('today'))->format('Y-m-d');
$weekAgo = (new DateTime('-7 days'))->format('Y-m-d');

$from = (string)req_param('from', $weekAgo);
$to   = (string)req_param('to',   $today);

try {
  $fromDt = new DateTime($from . ' 00:00:00');
  $toDt   = new DateTime($to   . ' 23:59:59');
} catch (Throwable $e) {
  $fromDt = new DateTime($weekAgo . ' 00:00:00');
  $toDt   = new DateTime($today   . ' 23:59:59');
}

$fromSql = $conn->real_escape_string($fromDt->format('Y-m-d H:i:s'));
$toSql   = $conn->real_escape_string($toDt->format('Y-m-d H:i:s'));

/* ---------- publisher column (site_id обычно в c1) ---------- */
$pubCol = 'c1';
if (!col_exists($conn, 'clicks', $pubCol)) {
  $pubCol = col_exists($conn, 'clicks', 'publisher') ? 'publisher' : (col_exists($conn, 'clicks', 'ref') ? 'ref' : 'c2');
}

/* ---------- rates compatibility (geo/rate2 OR cc/rate) ---------- */
$ratesOk = table_exists($conn, 'rates');
$ratesHasGeo   = $ratesOk && col_exists($conn, 'rates', 'geo');
$ratesHasRate2 = $ratesOk && col_exists($conn, 'rates', 'rate2');
$ratesHasCc    = $ratesOk && col_exists($conn, 'rates', 'cc');
$ratesHasRate  = $ratesOk && col_exists($conn, 'rates', 'rate');

$ratesSub = "(SELECT 'ZZ' AS geo, 0 AS rate_val) r";
if ($ratesHasGeo && $ratesHasRate2) {
  $ratesSub = "
    (
      SELECT
        CONVERT(UPPER(TRIM(geo)) USING utf8mb4) COLLATE utf8mb4_unicode_ci AS geo,
        MAX(rate2) AS rate_val
      FROM rates
      GROUP BY geo
    ) r
  ";
} elseif ($ratesHasCc && $ratesHasRate) {
  $ratesSub = "
    (
      SELECT
        CONVERT(UPPER(TRIM(cc)) USING utf8mb4) COLLATE utf8mb4_unicode_ci AS geo,
        MAX(rate) AS rate_val
      FROM rates
      GROUP BY cc
    ) r
  ";
}

/* ---------- rules: lead2-based BL ---------- */
$minClicksBL = (int)req_param('min_clicks_bl', pp_rule_value($conn, 'publisher_min_clicks', '20'));
$minClicksBL = max(1, $minClicksBL);

$maxCrPctBL  = (float)req_param('max_cr_pct_bl', pp_rule_value($conn, 'publisher_cr_pct', '15.00'));
$maxCrPctBL  = max(0.0, $maxCrPctBL);
$maxCrFrac   = $maxCrPctBL / 100.0;

$onlyBad = ((string)req_param('only_bad', '') === '1');

/* ---------- BL / WL mode ---------- */
$mode = pp_mode($conn);
if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST' && (string)req_param('action', '') === 'set_publisher_mode') {
  $mode = pp_save_mode($conn, (string)req_param('publisher_mode', 'BL'));
  pm_log($conn, $mode, 0, true, 'mode switched');
}
$labels = pp_labels($mode);
$rulesMsg = '';

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST' && (string)req_param('action', '') === 'save_publisher_rules') {
  pp_save_rules($conn, (int)req_param('min_clicks_bl', $minClicksBL), (float)req_param('max_cr_pct_bl', $maxCrPctBL));
  $minClicksBL = (int)pp_rule_value($conn, 'publisher_min_clicks', '20');
  $maxCrPctBL = (float)pp_rule_value($conn, 'publisher_cr_pct', '15.00');
  $maxCrFrac = $maxCrPctBL / 100.0;
  $rulesMsg = 'Правила сохранены: clicks ≥ ' . $minClicksBL . ', CR2 ≥ ' . number_format($maxCrPctBL, 2) . '%.';
  pm_log($conn, $mode, 0, true, $rulesMsg);
}

/* revenue lead2 only: click.revenue first, else rates fallback */
$revExpr   = "SUM(CASE WHEN c.lead2>0 THEN COALESCE(c.revenue, r.rate_val, 0) ELSE 0 END)";
$lead2Expr = "SUM(c.lead2 > 0)";

/* ---------- SUMMARY ---------- */
$summary = ['clicks'=>0,'uniq_clicks'=>0,'js_clicks'=>0,'page_views'=>0,'cost'=>0.0,'rev'=>0.0,'profit'=>0.0,'roi'=>0.0,'lead2'=>0,'cr2'=>0.0,'js_pct'=>0.0,'js_depth'=>0.0];
$sumErr = null;

$sqlSummary = "
  SELECT
    COUNT(*) AS clicks,
    COUNT(DISTINCT c.click_id) AS uniq_clicks,
    COUNT(DISTINCT CASE WHEN c.js>0 THEN c.click_id END) AS js_clicks,
    SUM(COALESCE(c.page_views,0)) AS page_views,
    COALESCE(SUM(c.cost),0) AS cost,
    {$revExpr} AS revenue,
    {$lead2Expr} AS lead2_cnt
  FROM clicks c
  LEFT JOIN {$ratesSub}
    ON (CONVERT(UPPER(TRIM(c.country)) USING utf8mb4) COLLATE utf8mb4_unicode_ci) = r.geo
  WHERE c.ts BETWEEN '{$fromSql}' AND '{$toSql}'
";
if ($resSum = $conn->query($sqlSummary)) {
  $row = $resSum->fetch_assoc();
  $summary['clicks'] = (int)($row['clicks'] ?? 0);
  $summary['cost']   = (float)($row['cost'] ?? 0);
  $summary['rev']    = (float)($row['revenue'] ?? 0);
  $summary['lead2']  = (int)($row['lead2_cnt'] ?? 0);
  $summary['profit'] = $summary['rev'] - $summary['cost'];
  $summary['roi']    = ($summary['cost'] > 0) ? ($summary['profit'] / $summary['cost'] * 100.0) : 0.0;
  $summary['cr2']    = ($summary['clicks'] > 0) ? ($summary['lead2'] / $summary['clicks'] * 100.0) : 0.0;
  $summary['uniq_clicks'] = (int)($row['uniq_clicks'] ?? 0);
  $summary['js_clicks']   = (int)($row['js_clicks'] ?? 0);
  $summary['page_views']  = (int)($row['page_views'] ?? 0);
  $summary['js_pct']      = ($summary['uniq_clicks'] > 0) ? ($summary['js_clicks'] / $summary['uniq_clicks'] * 100.0) : 0.0;
  $summary['js_depth']    = ($summary['js_clicks'] > 0) ? ($summary['page_views'] / $summary['js_clicks']) : 0.0;
  $resSum->free();
} else {
  $sumErr = $conn->error;
}

/* ---------- LIST by publisher ---------- */
$listErr = null;

$sql = "
  SELECT
    COALESCE(NULLIF(c.{$pubCol},''),'[empty]') AS publisher,
    COUNT(*) AS clicks,
    COUNT(DISTINCT c.click_id) AS uniq_clicks,
    COUNT(DISTINCT CASE WHEN c.js>0 THEN c.click_id END) AS js_clicks,
    SUM(COALESCE(c.page_views,0)) AS page_views,
    COALESCE(SUM(c.cost),0) AS cost,
    {$lead2Expr} AS lead2_cnt,
    {$revExpr} AS revenue
  FROM clicks c
  LEFT JOIN {$ratesSub}
    ON (CONVERT(UPPER(TRIM(c.country)) USING utf8mb4) COLLATE utf8mb4_unicode_ci) = r.geo
  WHERE c.ts BETWEEN '{$fromSql}' AND '{$toSql}'
  GROUP BY publisher
  ORDER BY clicks DESC
";

$res = $conn->query($sql);

$rows = [];
if ($res) {
  while ($r = $res->fetch_assoc()) {
    $pub    = (string)($r['publisher'] ?? '[empty]');
    $clicks = (int)($r['clicks'] ?? 0);
    if ($clicks <= 0) continue;

    $cost  = (float)($r['cost'] ?? 0);
    $rev   = (float)($r['revenue'] ?? 0);
    $lead2 = (int)($r['lead2_cnt'] ?? 0);

    $profit = $rev - $cost;
    $roi    = ($cost > 0) ? ($profit / $cost * 100.0) : 0.0;
    $cpa2   = ($lead2 > 0) ? ($cost / $lead2) : 0.0;
    $cr2    = ($clicks > 0) ? ($lead2 / $clicks) : 0.0;
    $uniqClicks = (int)($r['uniq_clicks'] ?? 0);
    $jsClicks   = (int)($r['js_clicks'] ?? 0);
    $pageViews  = (int)($r['page_views'] ?? 0);
    $jsPct      = ($uniqClicks > 0) ? ($jsClicks / $uniqClicks * 100.0) : 0.0;
    $jsDepth    = ($jsClicks > 0) ? ($pageViews / $jsClicks) : 0.0;

    $isCandidate = pp_is_candidate(
      ['publisher'=>$pub, 'clicks'=>$clicks, 'cr2'=>$cr2],
      $mode, $minClicksBL, $maxCrPctBL
    );

    if ($onlyBad && !$isCandidate) continue;

    $rows[] = [
      'publisher'=>$pub,
      'clicks'=>$clicks,
      'cost'=>$cost,
      'revenue'=>$rev,
      'profit'=>$profit,
      'roi'=>$roi,
      'lead2'=>$lead2,
      'cpa2'=>$cpa2,
      'cr2'=>$cr2,
      'uniq_clicks'=>$uniqClicks,
      'js_clicks'=>$jsClicks,
      'page_views'=>$pageViews,
      'js_pct'=>$jsPct,
      'js_depth'=>$jsDepth,
      'is_bad'=>$isCandidate,
      'is_candidate'=>$isCandidate,
    ];
  }
  $res->free();
} else {
  $listErr = $conn->error;
}

$total = count($rows);
$bad = 0;
foreach ($rows as $rr) if ($rr['is_bad']) $bad++;

/* ---------- Kadam v1 config ---------- */
$kadam_campaign_id = (int)req_param('kadam_campaign_id', pb_campaign_id($conn));

$action = (string)req_param('action', '');


$kadamResult = null;
$blackIds = [];

/* ---------- action: whitelist via Kadam API, selected zones only ---------- */
if ($action === 'publisher_wl_apply' && !kadam_api_write_locked()) {
  $selected = req_param('pub', null);
  $blackIds = is_array($selected) ? pb_zones($selected) : [];
  if (!$blackIds) { foreach ($rows as $rr) if (!empty($rr['is_candidate'])) $blackIds[] = (string)$rr['publisher']; $blackIds = pb_zones($blackIds); }
  $op = (string)req_param('wl_op', 'add') === 'remove' ? 'remove' : 'add';
  $token = pb_bearer($conn);
  if ($kadam_campaign_id <= 0 || $token === '' || !$blackIds) {
    $kadamResult = ['ok'=>false, 'op'=>$op, 'error'=>'Нет campaign_id/bearer или не выбраны паблишеры', 'sent'=>count($blackIds)];
  } else {
    $kadamResult = pb_wl_campaign_update($token, $kadam_campaign_id, $blackIds, $op);
    $kadamResult['sent'] = count($blackIds);
  }
  pm_log($conn, $mode, count($blackIds), !empty($kadamResult['ok']),
    'action=publisher_wl_apply op=' . $op, $from, $to);
}

/* ---------- WL/BL update log: last 50 ---------- */
$publishersLog = [];
$qLog = $conn->query("SELECT created_at,action,countries,ok,detail FROM site_buy_log WHERE action='publisher_list_update' ORDER BY id DESC LIMIT 50");
if ($qLog) { while ($rLog = $qLog->fetch_assoc()) $publishersLog[] = $rLog; $qLog->free(); }

/* ---------- actual Kadam blacklist state + last request/response ---------- */
$lastRequest = null;
$lastResponse = $kadamResult;
if ($action === 'publisher_wl_apply') {
  $lastRequest = [
    'action' => $action,
    'op' => (string)req_param('wl_op', 'add'),
    'mode' => $mode,
    'campaignIds' => [$kadam_campaign_id],
    'sites' => ['mode' => (string)req_param('wl_op', 'add') === 'remove' ? 'remove-from-list' : 'include', 'list' => $blackIds],
    'window' => ['from' => $from, 'to' => $to, 'timezone' => 3],
  ];
}
$blacklistIds = [];
$token = pb_bearer($conn);
if ($token !== '' && $kadam_campaign_id > 0) {
  $blacklistIds = array_fill_keys(pb_blacklist_ids($token, $kadam_campaign_id, $from, $to), true);
}
foreach ($rows as &$rr) $rr['in_kadam_bl'] = isset($blacklistIds[(string)$rr['publisher']]);
unset($rr);

/* ---------- CRON OUTPUT (JSON) ---------- */
if ($isCron) {
  $okUpdate = !empty($kadamResult['ok']) && ($kadamResult['readback']['count'] ?? 0) === ($kadamResult['sent'] ?? 0);
  $pingHttp = null;
  $updHttp = $kadamResult['block']['calls'][0]['http'] ?? null;

  $out = [
    'ok' => $okUpdate && !$sumErr && !$listErr,
    'ts' => date('c'),
    'mode' => 'cron',
    'period' => [
      'from' => $fromDt->format('Y-m-d'),
      'to'   => $toDt->format('Y-m-d'),
    ],
    'rules' => [
      'min_clicks_bl' => $minClicksBL,
      'max_cr_pct_bl' => $maxCrPctBL,
    ],
    'meta' => [
      'pub_col' => $pubCol,
      'rates' => ($ratesHasGeo && $ratesHasRate2) ? 'rates.geo/rate2' : (($ratesHasCc && $ratesHasRate) ? 'rates.cc/rate' : 'no rates (only clicks.revenue)'),
    ],
    'summary' => $summary,
    'publishers' => [
      'total' => $total,
      'bad'   => $bad,
      'sent'  => count($blackIds),
    ],
    'kadam' => [
      'api' => 'v1',
      'campaign_id' => $kadam_campaign_id,
      'block_http' => $updHttp,
      'sent' => $kadamResult['sent'] ?? count($blackIds),
      'confirmed' => $kadamResult['readback']['count'] ?? null,
      'missing' => $kadamResult['readback']['missing'] ?? [],
      'error' => $kadamResult['error'] ?? null,
    ],
    'sql_errors' => [
      'summary' => $sumErr,
      'list' => $listErr,
    ],
  ];

  // если нужно увидеть список в кроне: ?cron=1&debug=1
  if ((string)req_param('debug', '') === '1') {
    $out['black_list'] = $blackIds;
  }

  header('Content-Type: application/json; charset=utf-8');
  echo json_encode($out, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT);
  $conn->close();
  exit;
}
?>

<h2 class="mb-4">Publishers — режим <?=h($mode === 'WL' ? 'WhiteList' : 'BlackList')?>: clicks ≥ <?=h((string)$minClicksBL)?> &amp; CR2 <?=h($labels['cr_op'])?> <?=h((string)$maxCrPctBL)?>%</h2>

<?php if ($sumErr): ?><div class="alert alert-danger">SUMMARY SQL ERROR: <?=h($sumErr)?></div><?php endif; ?>
<?php if ($listErr): ?><div class="alert alert-danger">LIST SQL ERROR: <?=h($listErr)?></div><?php endif; ?>

<form method="post" action="menu.php?page=publishers" class="card mb-3">
  <div class="card-body d-flex flex-wrap align-items-end gap-2">
    <input type="hidden" name="action" value="set_publisher_mode">
    <div>
      <label class="form-label small mb-0">Режим списка</label>
      <select class="form-select form-select-sm" name="publisher_mode">
        <option value="BL" <?=($mode === 'BL' ? 'selected' : '')?>>BlackList — отсекать плохие</option>
        <option value="WL" <?=($mode === 'WL' ? 'selected' : '')?>>WhiteList — допускать хорошие</option>
      </select>
    </div>
    <button class="btn btn-sm btn-outline-primary" type="submit">Сменить режим</button>
    <span class="small text-muted">Сейчас: <b><?=h($mode)?></b>. Правило и подписи в таблице меняются вместе с режимом.</span>
  </div>
</form>

<?php if ($rulesMsg !== ''): ?><div class="alert alert-success py-2 small"><?=h($rulesMsg)?></div><?php endif; ?>
<form method="post" action="menu.php?page=publishers" class="card mb-3">
  <div class="card-body d-flex flex-wrap align-items-end gap-2">
    <input type="hidden" name="action" value="save_publisher_rules">
    <div>
      <label class="form-label small mb-0">Сохранить правила</label>
      <div class="input-group input-group-sm">
        <span class="input-group-text">Clicks ≥</span>
        <input class="form-control" style="width:80px" type="number" min="1" name="min_clicks_bl" value="<?=h((string)$minClicksBL)?>">
        <span class="input-group-text">CR2 ≥ %</span>
        <input class="form-control" style="width:90px" type="number" step="0.1" min="0" max="100" name="max_cr_pct_bl" value="<?=h((string)$maxCrPctBL)?>">
      </div>
    </div>
    <button class="btn btn-sm btn-outline-success" type="submit">Сохранить правила</button>
    <span class="small text-muted">Значения по умолчанию хранятся в <code>site_buy_settings</code>.</span>
  </div>
</form>

<div class="card mb-3">
  <div class="card-body">
    <form class="row g-2 align-items-end" method="get" action="menu.php">
      <input type="hidden" name="page" value="publishers">

      <div class="col-12 col-md-2">
        <label class="form-label">Дата с</label>
        <input type="date" name="from" value="<?=h($from)?>" class="form-control">
      </div>
      <div class="col-12 col-md-2">
        <label class="form-label">Дата по</label>
        <input type="date" name="to" value="<?=h($to)?>" class="form-control">
      </div>

      <div class="col-6 col-md-2">
        <label class="form-label">Clicks ≥</label>
        <input type="number" name="min_clicks_bl" value="<?=h((string)$minClicksBL)?>" class="form-control">
      </div>

      <div class="col-6 col-md-2">
        <label class="form-label">CR2 <?=h($labels['cr_op'])?> %</label>
        <input type="number" step="0.1" name="max_cr_pct_bl" value="<?=h((string)$maxCrPctBL)?>" class="form-control">
      </div>

      <div class="col-12 col-md-2 form-check mt-4 ms-2">
        <input class="form-check-input" type="checkbox" id="only_bad" name="only_bad" value="1" <?=$onlyBad?'checked':''?>>
        <label class="form-check-label" for="only_bad">Только кандидаты <?=h($labels['candidate'])?></label>
      </div>

      <div class="col-12 col-md-2 mt-4">
        <button type="submit" class="btn btn-primary w-100">Применить</button>
      </div>

      <div class="col-12 col-md-6 text-muted small">
        Publisher column: <b><?=h($pubCol)?></b>.
        Rates: <b><?=h(($ratesHasGeo && $ratesHasRate2) ? 'rates.geo/rate2' : (($ratesHasCc && $ratesHasRate) ? 'rates.cc/rate' : 'no rates (only clicks.revenue)'))?></b>.
      </div>
    </form>

    <hr class="mt-3 mb-2">

    <div class="row">
      <div class="col-12 col-md-8">
        <table class="table table-sm table-bordered mb-0">
          <thead class="table-light">
            <tr>
              <th>Период</th>
              <th class="text-end">Clicks</th>
              <th class="text-end">Cost</th>
              <th class="text-end">Revenue</th>
              <th class="text-end">Profit</th>
              <th class="text-end">ROI%</th>
              <th class="text-end">JS%</th>
              <th class="text-end">JS клики</th>
              <th class="text-end">Просмотры</th>
              <th class="text-end">Глубина</th>
              <th class="text-end">Lead2</th>
              <th class="text-end">CR2%</th>
            </tr>
          </thead>
          <tbody>
            <tr>
              <td><?=h($from.' … '.$to)?></td>
              <td class="text-end"><?=number_format($summary['clicks'])?></td>
              <td class="text-end"><?=number_format($summary['cost'], 2)?></td>
              <td class="text-end"><?=number_format($summary['rev'], 2)?></td>
              <td class="text-end"><?=number_format($summary['profit'], 2)?></td>
              <td class="text-end"><?=number_format($summary['roi'], 2)?>%</td>
              <td class="text-end"><?=number_format($summary['js_pct'], 1)?>%</td>
              <td class="text-end"><?=number_format($summary['js_clicks'])?></td>
              <td class="text-end"><?=number_format($summary['page_views'])?></td>
              <td class="text-end"><?=number_format($summary['js_depth'], 2)?></td>
              <td class="text-end"><?=number_format($summary['lead2'])?></td>
              <td class="text-end"><?=number_format($summary['cr2'], 2)?>%</td>
            </tr>
          </tbody>
        </table>
      </div>
      <div class="col-12 col-md-4">
        <div class="alert alert-secondary mb-0">
          Всего пабов: <b><?=$total?></b><br>
          Кандидатов <?=h($labels['candidate'])?>: <b><?=$bad?></b>
        </div>
      </div>
    </div>
  </div>
</div>

<form method="post" action="menu.php?page=publishers" class="card mb-3">
  <div class="card-body">
    <input type="hidden" name="from" value="<?=h($from)?>">
    <input type="hidden" name="to" value="<?=h($to)?>">
    <input type="hidden" name="min_clicks_bl" value="<?=h((string)$minClicksBL)?>">
    <input type="hidden" name="max_cr_pct_bl" value="<?=h((string)$maxCrPctBL)?>">
    <input type="hidden" name="only_bad" value="<?=h($onlyBad ? '1' : '')?>">

    <div class="row g-2 align-items-end">
      <div class="col-12 col-md-3">
        <label class="form-label">Kadam campaign_id</label>
        <input type="number" name="kadam_campaign_id" value="<?=h((string)$kadam_campaign_id)?>" class="form-control">
      </div>
      <div class="col-6 col-md-3 mt-2">
        <button name="action" value="build_bl" class="btn btn-outline-secondary w-100">Сформировать WL</button>
      </div>
      <input type="hidden" name="wl_op" id="wl_op" value="add">
      <div class="col-6 col-md-3 mt-2">
        <button name="action" value="publisher_wl_apply" class="btn btn-success w-100" onclick="document.getElementById('wl_op').value='add'; return confirm('Включить выбранные сайты в WhiteList (sites.mode=1)?');">Включить в WL</button>
      </div>
      <div class="col-6 col-md-3 mt-2">
        <button name="action" value="publisher_wl_apply" class="btn btn-outline-danger w-100" onclick="document.getElementById('wl_op').value='remove'; return confirm('Убрать выбранные сайты из WhiteList (sites.list)?');">Исключить из WL</button>
      </div>
      <div class="col-12 mt-2 text-muted small">
        Кнопки меняют поле <code>sites.mode/list</code> через <code>/campaigns/{id}/update</code>. Перед записью идёт validate, после — readback; ответ API — внизу страницы.
      </div>
    </div>
    <hr>

    <div class="table-responsive">
      <table class="table table-sm table-striped table-hover align-middle mb-0">
        <thead class="table-light">
          <tr>
            <th style="width:36px;">
              <input type="checkbox" id="chk_all" onclick="document.querySelectorAll('input.pubchk').forEach(x=>x.checked=this.checked);">
            </th>
            <th>Publisher (<?=h($pubCol)?>)</th>
            <th class="text-end">Clicks</th>
            <th class="text-end">JS%</th>
            <th class="text-end">JS клики</th>
            <th class="text-end">Просмотры</th>
            <th class="text-end">Глубина</th>
            <th class="text-end">Lead2</th>
            <th class="text-end">CR2%</th>
            <th class="text-end">Cost</th>
            <th class="text-end">Revenue</th>
            <th class="text-end">Profit</th>
            <th class="text-end">ROI%</th>
            <th class="text-end">CPA(L2)</th>
            <th class="text-center"><?=h($labels['badge'])?></th>
            <th class="text-center">Kadam BL</th>
          </tr>
        </thead>
        <tbody>
          <?php if (!$rows): ?>
            <tr><td colspan="16" class="text-center text-muted">Нет данных.</td></tr>
          <?php else: ?>
            <?php foreach ($rows as $r): ?>
              <?php
                $rowClass = '';
                if (!empty($r['is_candidate'])) $rowClass = ($mode === 'WL' ? 'table-success' : 'table-danger');
                elseif ($r['roi'] > 0) $rowClass = 'table-success';
                $cr2pct = $r['cr2'] * 100.0;
              ?>
              <tr class="<?=$rowClass?>">
                <td>
                  <input class="form-check-input pubchk" type="checkbox" name="pub[]" value="<?=h($r['publisher'])?>" <?=!empty($r['is_candidate']) ? 'checked' : ''?>>
                </td>
                <td class="fw-semibold"><?=h($r['publisher'])?></td>
                <td class="text-end"><?=number_format($r['clicks'])?></td>
                <td class="text-end"><?=number_format((float)($r['js_pct'] ?? 0), 1)?>%</td>
                <td class="text-end"><?=number_format((int)($r['js_clicks'] ?? 0))?></td>
                <td class="text-end"><?=number_format((int)($r['page_views'] ?? 0))?></td>
                <td class="text-end"><?=number_format((float)($r['js_depth'] ?? 0), 2)?></td>
                <td class="text-end fw-semibold"><?=number_format($r['lead2'])?></td>
                <td class="text-end"><?=number_format($cr2pct, 2)?>%</td>
                <td class="text-end"><?=number_format($r['cost'], 2)?></td>
                <td class="text-end"><?=number_format($r['revenue'], 2)?></td>
                <td class="text-end"><?=number_format($r['profit'], 2)?></td>
                <td class="text-end"><?=number_format($r['roi'], 2)?>%</td>
                <td class="text-end"><?=number_format($r['cpa2'], 4)?></td>
                <td class="text-center">
                  <?php if (!empty($r['is_candidate'])): ?>
                    <span class="badge <?=($mode === 'WL' ? 'bg-success' : 'bg-danger')?>"><?=h($labels['badge'])?></span>
                  <?php else: ?>
                    <span class="badge bg-secondary">—</span>
                  <?php endif; ?>
                </td>
                <td class="text-center">
                  <?php if (!empty($r['in_kadam_bl'])): ?>
                    <span class="badge bg-dark">BL</span>
                  <?php else: ?>
                    <span class="badge bg-light text-dark">—</span>
                  <?php endif; ?>
                </td>
              </tr>
            <?php endforeach; ?>
          <?php endif; ?>
        </tbody>
      </table>
    </div>

    <div class="text-muted small mt-2">
      Правило <?=h($labels['candidate'])?>: <b>clicks ≥ <?=h((string)$minClicksBL)?></b> и <b>CR2 <?=h($labels['cr_op'])?> <?=h((string)$maxCrPctBL)?>%</b>.
    </div>
  </div>
</form>

<?php if ($action === 'publisher_wl_apply'): ?>
  <div class="card mb-3">
    <div class="card-body">
      <h5 class="mb-2">black_list (к отправке)</h5>

      <?php if (!$blackIds): ?>
        <div class="alert alert-warning mb-0">Список пуст.</div>
      <?php else: ?>
        <div class="alert alert-secondary">IDs: <b><?=count($blackIds)?></b></div>
        <pre class="mb-0" style="max-height:260px; overflow:auto; background:#111; color:#e9ecef; padding:12px; border-radius:8px;"><?=h(json_encode($blackIds, JSON_UNESCAPED_UNICODE|JSON_PRETTY_PRINT))?></pre>
      <?php endif; ?>

      <?php if ($kadamResult !== null): ?>
        <hr>
        <h5 class="mb-2">Kadam response</h5>
        <pre class="mb-0" style="max-height:360px; overflow:auto; background:#111; color:#e9ecef; padding:12px; border-radius:8px;"><?=h(json_encode($kadamResult, JSON_UNESCAPED_UNICODE|JSON_PRETTY_PRINT))?></pre>
      <?php endif; ?>
    </div>
  </div>
<?php endif; ?>

<div class="card mt-3">
  <div class="card-header">Лог обновлений WL / BL (последние 50)</div>
  <div class="table-responsive">
    <table class="table table-sm table-striped mb-0">
      <thead><tr><th>Время</th><th>Действие</th><th>Количество</th><th>Статус</th><th>Строка лога</th></tr></thead>
      <tbody>
      <?php if (!$publishersLog): ?><tr><td colspan="5" class="text-center text-muted">Обновлений пока нет.</td></tr><?php endif; ?>
      <?php foreach ($publishersLog as $l): ?>
        <?php
          $d = json_decode((string)($l['detail'] ?? ''), true);
          $line = is_array($d) ? (string)($d['summary'] ?? json_encode($d, JSON_UNESCAPED_UNICODE)) : (string)($l['detail'] ?? '');
        ?>
        <tr>
          <td><?=h((string)$l['created_at'])?></td>
          <td><?=h((string)$l['action'])?></td>
          <td class="text-end"><?=(int)$l['countries']?></td>
          <td><?=((int)$l['ok'] === 1 ? '✅' : '❌')?></td>
          <td class="small"><code><?=h($line)?></code></td>
        </tr>
      <?php endforeach; ?>
      </tbody>
    </table>
  </div>
</div>

<?php if ($lastRequest !== null || $lastResponse !== null): ?>
<div class="card mt-3">
  <div class="card-header">Последний запрос Kadam — ответ</div>
  <div class="card-body">
    <?php if ($lastRequest !== null): ?>
      <h6 class="small">Запрос</h6>
      <pre class="mb-3" style="max-height:220px;overflow:auto;background:#111;color:#eee;padding:12px;border-radius:6px;"><?=h(json_encode($lastRequest, JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES|JSON_PRETTY_PRINT))?></pre>
    <?php endif; ?>
    <h6 class="small">Ответ</h6>
    <pre class="mb-0" style="max-height:360px;overflow:auto;background:#111;color:#eee;padding:12px;border-radius:6px;"><?=h(json_encode($lastResponse, JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES|JSON_PRETTY_PRINT))?></pre>
  </div>
</div>
<?php endif; ?>

<div class="card mt-3">
  <div class="card-header">Справочник</div>
  <div class="card-body small">
    <div><b>lead2</b> — это не продажа и не регистрация, а сайтовая конверсия «второе действие». Триггер: посетитель, пришедший с рекламы, кликает по внутренним ссылкам — категории, карточки видео, навигация. JS вызывает <code>/update_click_lead2.php</code> и передаёт внутренний <code>cid</code> (= <code>clicks.id</code>), а также <code>video_id</code>/<code>category_id</code>; отправка ограничена троттлингом 700 мс.</div>
    <div class="mt-1">Хендлер ставит <code>clicks.lead2=1</code> и <code>lead2_ts=NOW()</code>. Если у клика есть <code>external_id</code> (<code>cnv_id</code> сети) и <code>external_postback=0</code>, он отправляет конверсионный постбэк на <code>justliketool.ru/rtb/postback.php</code> с <code>payout</code> из <code>rates.rate2</code> (точный период → последняя запись по гео → fallback <code>ZZ</code> → дефолт <code>0.0001</code>). После успешного ответа ставится <code>external_postback=1</code>, чтобы не слать дубли.</div>
    <div class="mt-1">В этой таблице: <b>Lead2</b> = <code>SUM(c.lead2 &gt; 0)</code>, <b>Revenue</b> = <code>clicks.revenue</code>, при отсутствии — рейт по стране, <b>CR2%</b> = Lead2 / Clicks, <b>CPA(L2)</b> = Cost / Lead2.</div>
    <div class="mt-1"><b>JS%</b> = уникальные <code>click_id</code> с <code>js&gt;0</code> / все уникальные <code>click_id</code> паблишера.</div>
    <div><b>JS клики</b> — уникальные <code>click_id</code> у которых сработал JS-детектор.</div>
    <div><b>Просмотры</b> — сумма инкрементов <code>clicks.page_views</code> от JS-событий <code>page_view</code>.</div>
    <div><b>Глубина</b> = Просмотры страниц / JS уник. клики. Каждый клик может дать несколько просмотров страниц.</div>
  </div>
</div>
<?php $conn->close(); ?>
