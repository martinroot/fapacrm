<?php
// /cmd/pages/countries.php
declare(strict_types=1);

require_once __DIR__ . '/../config.php';
global $DB_NAME;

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


/* ---------- Kadam GEO workaround: all countries except IN + off inactive ---------- */
const CG_SLICE_COUNTRY = 130;
const CG_EXCLUDE_CC = 'IN';

function cg_bearer(mysqli $conn): string {
  $q = $conn->query('SELECT bearer FROM fapacrm.v_babe_kadam_bearer LIMIT 1');
  $r = $q ? $q->fetch_assoc() : null;
  return trim((string)($r['bearer'] ?? ''));
}
function cg_campaign_id(mysqli $conn): int {
  $q = $conn->query("SELECT setting_value FROM site_buy_settings WHERE setting_key='kadam_campaign_id' LIMIT 1");
  $r = $q ? $q->fetch_assoc() : null;
  return (int)($r['setting_value'] ?? 948645);
}
function cg_http(string $path, string $method, ?array $body, string $token): array {
  $h = ['Authorization: Bearer '.$token, 'Content-Type: application/json', 'Accept: application/json'];
  $c = curl_init('https://partners.kadam.net/api/v1'.$path);
  $opt = [CURLOPT_CUSTOMREQUEST=>$method, CURLOPT_RETURNTRANSFER=>1, CURLOPT_TIMEOUT=>90,
          CURLOPT_CONNECTTIMEOUT=>10, CURLOPT_HTTPHEADER=>$h, CURLOPT_ENCODING=>''];
  if ($body !== null) $opt[CURLOPT_POSTFIELDS] = json_encode($body, JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES);
  curl_setopt_array($c, $opt);
  $raw = curl_exec($c); $http = (int)curl_getinfo($c, CURLINFO_HTTP_CODE); curl_close($c);
  return ['http'=>$http, 'raw'=>$raw===false?'':(string)$raw, 'json'=>json_decode((string)$raw,true)];
}
function cg_num($v): float {
  $s = strtolower(trim((string)$v));
  if ($s === '') return 0.0;
  $mul = 1.0;
  if (substr($s,-1) === 'k') { $mul = 1000.0; $s = substr($s,0,-1); }
  elseif (substr($s,-1) === 'm') { $mul = 1000000.0; $s = substr($s,0,-1); }
  return (float)$s * $mul;
}
function cg_all_country_ids(mysqli $conn): array {
  $out = [];
  $q = $conn->query("SELECT kadam_id FROM fapacrm.v_babe_kadam_geolist WHERE kadam_id>0 AND cc<>'' AND cc<>'".CG_EXCLUDE_CC."' ORDER BY kadam_id");
  if ($q) while ($r = $q->fetch_assoc()) $out[] = (int)$r['kadam_id'];
  return $out;
}
function cg_active_country_ids(string $token, int $cid, string $from, string $to): array {
  $body = ['campaignIds'=>[$cid], 'perPage'=>500, 'pathIds'=>[CG_SLICE_COUNTRY],
           'filters'=>['dateFrom'=>$from,'dateTo'=>$to,'timezone'=>3]];
  $r = cg_http('/stats/extended','POST',$body,$token);
  $ids = [];
  if ($r['http'] !== 200 || !is_array($r['json']) || empty($r['json']['success'])) return $ids;
  foreach ((array)($r['json']['data']['rows'] ?? []) as $row) {
    if (!is_array($row)) continue;
    $name = $row['name'] ?? [];
    if (!is_array($name) || ($name['type'] ?? '') !== 'slice_value') continue;
    $id = (int)($name['id'] ?? 0);
    if ($id <= 0) continue;
    if (cg_num($row['clicks'] ?? 0) > 0 || cg_num($row['spending'] ?? 0) > 0) $ids[] = $id;
  }
  return array_values(array_unique($ids));
}
function cg_campaign_summary(string $token, int $cid): array
{
  $c = cg_http('/campaigns/'.$cid,'GET',null,$token);
  if ($c['http'] !== 200 || empty($c['json']['success'])) {
    throw new RuntimeException('Не удалось прочитать campaign: HTTP '.$c['http']);
  }
  $campaign = (array)($c['json']['data'] ?? []);
  $day = (new DateTime('now', new DateTimeZone('+03:00')))->format('Y-m-d');
  $st = cg_http('/stats/extended','POST',['campaignIds'=>[$cid],'perPage'=>50,
    'filters'=>['dateFrom'=>$day,'dateTo'=>$day,'timezone'=>3]],$token);
  $spend = 0.0; $clicks = 0.0; $cpc = 0.0;
  foreach ((array)(($st['json']['data']['rows'] ?? [])) as $row) {
    if (!is_array($row)) continue;
    $name = $row['name'] ?? [];
    if (is_array($name) && ($name['type'] ?? '') === 'slice') {
      $spend = cg_num($row['spending'] ?? 0);
      $clicks = cg_num($row['clicks'] ?? 0);
      $cpc = (float)($row['CPC'] ?? ($clicks > 0 ? $spend / $clicks : 0));
      break;
    }
  }
  $active = cg_active_country_ids($token, $cid, $day, $day);
  $bids = (array)($campaign['bids'] ?? []);
  $geo = 0;
  foreach ($bids as $grp) if (is_array($grp)) $geo += count((array)($grp['countries'] ?? []));
  return ['campaign'=>$campaign, 'status'=>(int)($campaign['status'] ?? -1),
          'spend'=>$spend, 'clicks'=>$clicks, 'cpc'=>$cpc,
          'active_geos'=>count($active), 'geo_in_kadam'=>$geo, 'day'=>$day];
}
function cg_set_status(string $token, int $cid, string $desired): array
{
  if (!in_array($desired, ['start','stop'], true)) throw new RuntimeException('Неизвестное действие статуса');
  $path = $desired === 'start' ? '/campaigns/activate' : '/campaigns/pause';
  $r = cg_http($path,'POST',['campaignIds'=>[$cid]],$token);
  if ($r['http'] !== 200 || empty($r['json']['success'])) {
    throw new RuntimeException('Kadam отклонил '.($desired === 'start' ? 'start' : 'stop').': '.substr($r['raw'],0,300));
  }
  $rb = cg_http('/campaigns/'.$cid,'GET',null,$token);
  return ['ok'=>true, 'status'=>(int)(($rb['json']['data'] ?? [])['status'] ?? -1)];
}
function pbuy_defaults(): array {
  return [
    'kadam_campaign_id'=>948645, 'mybid_tag_id'=>451024, 'freq'=>2.5,
    'bid_min'=>0.0001, 'bid_max'=>0.0002, 'bid_step'=>0.00001,
    'roi_target'=>100.0, 'roi_stop'=>-80.0, 'min_spend_off'=>0.20,
    'safe_pad'=>0.90, 'max_loss_usd'=>0.50, 'window_days'=>14,
  ];
}
function pbuy_settings(mysqli $conn): array {
  $out = pbuy_defaults();
  $q = $conn->query('SELECT setting_key,setting_value FROM site_buy_settings');
  if ($q) while ($r = $q->fetch_assoc()) {
    $k = (string)($r['setting_key'] ?? '');
    if (array_key_exists($k, $out)) $out[$k] = (string)($r['setting_value'] ?? $out[$k]);
  }
  return $out;
}
function pbuy_save_settings(mysqli $conn, array $post): int {
  $saved = 0;
  foreach (array_keys(pbuy_defaults()) as $k) {
    if (!array_key_exists($k, $post)) continue;
    $v = trim((string)$post[$k]);
    if ($v === '') continue;
    if (!is_numeric($v)) throw new RuntimeException($k.' должно быть числом');
    $st = $conn->prepare('INSERT INTO site_buy_settings(setting_key,setting_value) VALUES(?,?) ON DUPLICATE KEY UPDATE setting_value=VALUES(setting_value)');
    $st->bind_param('ss', $k, $v); $st->execute(); $st->close();
    $saved++;
  }
  return $saved;
}

function cg_apply(mysqli $conn, int $cid, string $from, string $to): array {
  $token = cg_bearer($conn);
  if ($token === '') throw new RuntimeException('Нет Kadam bearer');
  $before = cg_http('/campaigns/'.$cid,'GET',null,$token);
  if ($before['http'] !== 200 || empty($before['json']['success'])) {
    throw new RuntimeException('Не удалось прочитать кампанию: HTTP '.$before['http']);
  }
  $campaign = (array)($before['json']['data'] ?? []);
  $backupDir = dirname(__DIR__, 2).'/site-tools/cache';
  if (!is_dir($backupDir)) @mkdir($backupDir, 0770, true);
  $backupFile = $backupDir.'/kadam-geo-backup-'.$cid.'-'.date('Ymd_His').'.json';
  @file_put_contents($backupFile, json_encode(['campaign'=>$campaign,'from'=>$from,'to'=>$to], JSON_UNESCAPED_UNICODE), LOCK_EX);
  @chmod($backupFile, 0600);

  $allIds = cg_all_country_ids($conn);
  $activeIds = cg_active_country_ids($token, $cid, $from, $to);
  $offIds = array_values(array_diff($allIds, $activeIds));

  // PUT /campaigns/{id}/update: добавляем все страны, кроме исключённой.
  $payload = $campaign;
  $payload['countries'] = $allIds;
  $bids = (array)($payload['bids'] ?? []);
  if (!$bids) $bids = [['bid'=>0.0001,'leadCost'=>0.01,'countries'=>[]]];
  $bids[0]['countries'] = $allIds;
  $payload['bids'] = $bids;
  $validate = cg_http('/campaigns/validate','POST',$payload,$token);
  if ($validate['http'] !== 200 || empty($validate['json']['success'])) {
    throw new RuntimeException('Кампания не прошла validate: '.substr($validate['raw'],0,300));
  }
  $update = cg_http('/campaigns/'.$cid.'/update','PUT',$payload,$token);
  if ($update['http'] !== 200 || empty($update['json']['success'])) {
    throw new RuntimeException('Не удалось обновить страны: HTTP '.$update['http'].' '.substr($update['raw'],0,300));
  }

  // Обход без перемодерации: PUT /stats/extended/bids, pathIds = [срез country, id страны].
  $sent = 0;
  foreach (array_chunk($offIds, 40) as $chunk) {
    $bids = [];
    foreach ($chunk as $id) $bids[] = ['pathIds'=>[CG_SLICE_COUNTRY, (int)$id], 'action'=>'off'];
    $r = cg_http('/stats/extended/bids','PUT',['campaignIds'=>[$cid],'bids'=>$bids],$token);
    if ($r['http'] < 200 || $r['http'] >= 300) {
      throw new RuntimeException('stats/extended/bids off failed: HTTP '.$r['http'].' '.substr($r['raw'],0,300));
    }
    $sent += count($chunk);
  }

  $after = cg_http('/campaigns/'.$cid,'GET',null,$token);
  $afterCampaign = !empty($after['json']['success']) ? (array)($after['json']['data'] ?? []) : [];
  $rb = cg_http('/stats/extended/bids?campaignIds%5B%5D='.$cid.'&perPage=500','GET',null,$token);
  $rbBids = (array)(($rb['json']['data']['bids'] ?? [])[(string)$cid] ?? []);

  $detail = ['campaign_id'=>$cid, 'all'=>count($allIds), 'active'=>count($activeIds),
             'off_sent'=>$sent, 'off_readback'=>count($rbBids), 'excluded_cc'=>CG_EXCLUDE_CC,
             'status_before'=>$campaign['status'] ?? null, 'status_after'=>$afterCampaign['status'] ?? null,
             'backup'=>$backupFile];
  $d = json_encode($detail, JSON_UNESCAPED_UNICODE);
  $st = $conn->prepare("INSERT INTO site_buy_log(created_at,actor,action,algorithm,source_status,countries,detail,ok,error) VALUES(NOW(6),?,?,?,?,?,?,?,?)");
  $actor = (string)($_SERVER['PHP_AUTH_USER'] ?? 'admin');
  $actionName = 'geo_workaround';
  $algo = 'kadam_geo_workaround_v1';
  $src = json_encode(['kadam'=>'ok'], JSON_UNESCAPED_UNICODE);
  $cnt = count($allIds); $ok = 1; $err = null;
  $st->bind_param('ssssisis', $actor, $actionName, $algo, $src, $cnt, $d, $ok, $err);
  $st->execute(); $st->close();

  return $detail;
}
// ---------- defaults ----------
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

$campaignId = cg_campaign_id($conn);
$buySettings = pbuy_settings($conn);
$panelMsg = null; $panelErr = null; $buyPanel = null; $limits = null;
$token = cg_bearer($conn);
if ($_SERVER['REQUEST_METHOD'] ?? 'GET' === 'POST') {
  $act = (string)req_param('action','');
  try {
    if ($act === 'campaign_status') {
      $res = cg_set_status($token, $campaignId, (string)req_param('campaign_action',''));
      $panelMsg = 'Статус РК обновлён, readback='.$res['status'].'.';
    } elseif ($act === 'save_buy_settings') {
      $saved = pbuy_save_settings($conn, $_POST);
      $buySettings = pbuy_settings($conn);
      $panelMsg = 'Параметры закупа сохранены: '.$saved.'.';
    }
  } catch (Throwable $e) {
    $panelErr = $e->getMessage();
  }
}
try {
  if ($token !== '') $buyPanel = cg_campaign_summary($token, $campaignId);
} catch (Throwable $e) {
  $panelErr = ($panelErr ? $panelErr.'; ' : '').'Сводка Kadam: '.$e->getMessage();
}

$geoMsg = null; $geoErr = null; $geoResult = null;
if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST' && (string)req_param('action','') === 'apply_geo_workaround') {
  try {
    $geoResult = cg_apply($conn, (int)req_param('campaign_id', cg_campaign_id($conn)), $from, $to);
    $geoMsg = 'GEO-обход применён: всего '.$geoResult['all'].', активных '.$geoResult['active']
      .', отключено '.$geoResult['off_sent'].', readback '.$geoResult['off_readback'].'.';
  } catch (Throwable $e) {
    $geoErr = $e->getMessage();
  }
}

// ---------- rates subquery (COLLATION FIX) ----------
$ratesSub = "
  (
    SELECT
      CONVERT(UPPER(TRIM(geo)) USING utf8mb4) COLLATE utf8mb4_unicode_ci AS geo,
      MAX(rate2) AS rate2
    FROM rates
    GROUP BY geo
  ) r
";

// revenue lead2 only: click.revenue first, else fallback rate2
$revExpr = "SUM(CASE WHEN c.lead2>0 THEN COALESCE(c.revenue, r.rate2, 0) ELSE 0 END)";

// ---------- DIAG ----------
$diag = ['cnt'=>0,'cost'=>0.0,'l2'=>0];
$diagErr = null;

$sqlDiag = "
  SELECT
    COUNT(*) AS cnt,
    COALESCE(SUM(cost),0) AS cost,
    SUM(lead2>0) AS l2
  FROM clicks
  WHERE ts BETWEEN '{$fromSql}' AND '{$toSql}'
";
$resDiag = $conn->query($sqlDiag);
if ($resDiag) {
  $r = $resDiag->fetch_assoc();
  $diag['cnt']  = (int)($r['cnt'] ?? 0);
  $diag['cost'] = (float)($r['cost'] ?? 0);
  $diag['l2']   = (int)($r['l2'] ?? 0);
  $resDiag->free();
} else {
  $diagErr = $conn->error;
}

// ---------- SUMMARY ----------
$summary = ['clicks'=>0,'cost'=>0.0,'rev'=>0.0,'profit'=>0.0,'roi'=>0.0,'lead2'=>0];
$sumErr = null;

$sqlSummary = "
  SELECT
    COUNT(*) AS clicks,
    COALESCE(SUM(c.cost),0) AS cost,
    {$revExpr} AS revenue,
    SUM(c.lead2 > 0) AS lead2_cnt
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
  $resSum->free();
} else {
  $sumErr = $conn->error;
}

// ---------- HOUR ----------
$hour = ['clicks'=>0,'cost'=>0.0,'rev'=>0.0,'profit'=>0.0,'roi'=>0.0,'lead2'=>0];
$hourErr = null;

$sqlHour = "
  SELECT
    COUNT(*) AS clicks,
    COALESCE(SUM(c.cost),0) AS cost,
    {$revExpr} AS revenue,
    SUM(c.lead2 > 0) AS lead2_cnt
  FROM clicks c
  LEFT JOIN {$ratesSub}
    ON (CONVERT(UPPER(TRIM(c.country)) USING utf8mb4) COLLATE utf8mb4_unicode_ci) = r.geo
  WHERE c.ts BETWEEN DATE_SUB(NOW(), INTERVAL 1 HOUR) AND NOW()
";
if ($resH = $conn->query($sqlHour)) {
  $row = $resH->fetch_assoc();
  $hour['clicks'] = (int)($row['clicks'] ?? 0);
  $hour['cost']   = (float)($row['cost'] ?? 0);
  $hour['rev']    = (float)($row['revenue'] ?? 0);
  $hour['lead2']  = (int)($row['lead2_cnt'] ?? 0);

  $hour['profit'] = $hour['rev'] - $hour['cost'];
  $hour['roi']    = ($hour['cost'] > 0) ? ($hour['profit'] / $hour['cost'] * 100.0) : 0.0;
  $resH->free();
} else {
  $hourErr = $conn->error;
}

// ---------- LIST ----------
$listErr = null;
$sql = "
  SELECT
    COALESCE(NULLIF(UPPER(TRIM(c.country)),''),'ZZ') AS geo,
    COUNT(*) AS clicks,
    COALESCE(SUM(c.cost),0) AS cost,
    SUM(c.lead2 > 0) AS lead2_cnt,
    {$revExpr} AS revenue,
    SUM(COALESCE(c.page_views,0)) AS views,
    SUM(CASE WHEN c.js>0 THEN 1 ELSE 0 END) AS js_cnt,
    ROUND(AVG(c.scroll_max),0) AS scroll_avg,
    ROUND(AVG(c.active_sec),0) AS active_avg,
    ROUND(AVG(c.liveness_score),0) AS liveness_avg
  FROM clicks c
  LEFT JOIN {$ratesSub}
    ON (CONVERT(UPPER(TRIM(c.country)) USING utf8mb4) COLLATE utf8mb4_unicode_ci) = r.geo
  WHERE c.ts BETWEEN '{$fromSql}' AND '{$toSql}'
  GROUP BY COALESCE(NULLIF(UPPER(TRIM(c.country)),''),'ZZ')
  ORDER BY clicks DESC
";
$res = $conn->query($sql);

$rows = [];
if ($res) {
  while ($r = $res->fetch_assoc()) {
    $clicks = (int)($r['clicks'] ?? 0);
    if ($clicks <= 0) continue;

    $cost  = (float)($r['cost'] ?? 0);
    $rev   = (float)($r['revenue'] ?? 0);
    $lead2 = (int)($r['lead2_cnt'] ?? 0);

    $profit = $rev - $cost;
    $roi    = ($cost > 0) ? ($profit / $cost * 100.0) : 0.0;
    $cpa2   = ($lead2 > 0) ? ($cost / $lead2) : 0.0;

    $rows[] = [
      'geo'     => (string)($r['geo'] ?? 'ZZ'),
      'clicks'  => $clicks,
      'cost'    => $cost,
      'revenue' => $rev,
      'profit'  => $profit,
      'roi'     => $roi,
      'lead2'   => $lead2,
      'cpa2'    => $cpa2,
      'views'   => (int)($r['views'] ?? 0),
      'js_pct'  => $clicks > 0 ? round((int)($r['js_cnt'] ?? 0) / $clicks * 100, 1) : 0.0,
      'scroll'  => (int)($r['scroll_avg'] ?? 0),
      'active'  => (int)($r['active_avg'] ?? 0),
      'liveness'=> (int)($r['liveness_avg'] ?? 0),
    ];
  }
  $res->free();
} else {
  $listErr = $conn->error;
}

$totalCountries = count($rows);
?>

<?php
$statusLabels = [0=>'Paused', 1=>'Active', 10=>'Active', 120=>'No funds', 140=>'Blocked', 200=>'Moderation'];
$campaignForLimits = $buyPanel['campaign'] ?? [];
?>
<?php if ($panelMsg !== null): ?><div class="alert alert-success"><?=h($panelMsg)?></div><?php endif; ?>
<?php if ($panelErr !== null): ?><div class="alert alert-danger"><?=h($panelErr)?></div><?php endif; ?>

<div class="card mb-3">
  <div class="card-header d-flex justify-content-between align-items-center">
    <span>Управление РК (Kadam v1)</span>
    <span class="badge text-bg-secondary">Campaign <?=(int)$campaignId?></span>
  </div>
  <div class="card-body">
    <div class="row g-2 mb-3">
      <div class="col-6 col-md-2"><div class="card"><div class="card-body py-2"><div class="small text-muted">status РК</div><div class="h6 mb-0"><?=h($statusLabels[(int)($buyPanel['status'] ?? -1)] ?? ('status '.($buyPanel['status'] ?? 'n/a')))?></div></div></div></div>
      <div class="col-6 col-md-2"><div class="card"><div class="card-body py-2"><div class="small text-muted">Гео в Kadam</div><div class="h6 mb-0"><?=number_format((int)($buyPanel['geo_in_kadam'] ?? 0))?></div></div></div></div>
      <div class="col-6 col-md-2"><div class="card"><div class="card-body py-2"><div class="small text-muted">Спенд сегодня</div><div class="h6 mb-0"><?=number_format((float)($buyPanel['spend'] ?? 0), 2)?></div></div></div></div>
      <div class="col-6 col-md-2"><div class="card"><div class="card-body py-2"><div class="small text-muted">Активных гео</div><div class="h6 mb-0"><?=number_format((int)($buyPanel['active_geos'] ?? 0))?></div></div></div></div>
      <div class="col-6 col-md-2"><div class="card"><div class="card-body py-2"><div class="small text-muted">CPC средний</div><div class="h6 mb-0"><?=number_format((float)($buyPanel['cpc'] ?? 0), 6)?></div></div></div></div>
      <div class="col-6 col-md-2"><div class="card"><div class="card-body py-2"><div class="small text-muted">Клики сегодня</div><div class="h6 mb-0"><?=number_format((int)($buyPanel['clicks'] ?? 0))?></div></div></div></div>
    </div>

    <div class="d-flex flex-wrap gap-2 align-items-center mb-3">
      <form method="post" onsubmit="return confirm('Изменить статус РК?');">
        <input type="hidden" name="action" value="campaign_status">
        <button class="btn btn-sm btn-success" name="campaign_action" value="start" type="submit">START</button>
        <button class="btn btn-sm btn-warning" name="campaign_action" value="stop" type="submit">STOP</button>
      </form>
      <span class="small text-muted">Метрики за <?=h((string)($buyPanel['day'] ?? ''))?> (UTC+3).</span>
    </div>

    <hr>
    <form method="post" class="row g-2 align-items-end">
      <input type="hidden" name="action" value="save_buy_settings">
      <div class="col-12 small fw-semibold">Глобальные лимиты по РК — параметры, которые реально использует алгоритм закупа</div>
      <?php
      $buyLabels = [
        'kadam_campaign_id'=>'Kadam campaign', 'mybid_tag_id'=>'MyBid tag', 'freq'=>'Freq',
        'bid_min'=>'Bid min', 'bid_max'=>'Bid max', 'bid_step'=>'Bid step',
        'roi_target'=>'ROI target %', 'roi_stop'=>'ROI stop %', 'min_spend_off'=>'Мин. расход OFF $',
        'safe_pad'=>'Safe pad', 'max_loss_usd'=>'Лимит убытка $', 'window_days'=>'Окно, дней',
      ];
      foreach ($buyLabels as $k=>$label): ?>
        <div class="col-6 col-md-2">
          <label class="form-label small mb-0"><?=h($label)?></label>
          <input class="form-control form-control-sm" type="number" step="any" name="<?=h($k)?>" value="<?=h((string)($buySettings[$k] ?? ''))?>">
        </div>
      <?php endforeach; ?>
      <div class="col-12 col-md-2"><button class="btn btn-sm btn-outline-primary w-100" type="submit">Сохранить параметры закупа</button></div>
      <div class="col-12 small text-muted">Эти же значения используются движком закупа на странице «Настройки закупа». Сохранение не отправляет РК на модерацию.</div>
    </form>
  </div>
</div>

<h2 class="mb-4">Countries (GEO) — lead2 only</h2>

<?php if ($diagErr): ?>
  <div class="alert alert-danger">DIAG SQL ERROR: <?=h($diagErr)?></div>
<?php else: ?>
  <div class="alert alert-secondary">
    DIAG (period clicks): clicks=<b><?=number_format($diag['cnt'])?></b>,
    cost=<b><?=number_format($diag['cost'],2)?></b>,
    lead2=<b><?=number_format($diag['l2'])?></b>
  </div>
<?php endif; ?>

<?php if ($sumErr): ?><div class="alert alert-danger">SUMMARY SQL ERROR: <?=h($sumErr)?></div><?php endif; ?>
<?php if ($hourErr): ?><div class="alert alert-danger">HOUR SQL ERROR: <?=h($hourErr)?></div><?php endif; ?>
<?php if ($listErr): ?><div class="alert alert-danger">LIST SQL ERROR: <?=h($listErr)?></div><?php endif; ?>

<div class="card mb-3">
  <div class="card-body">
    <form class="row g-2 align-items-end" method="get" action="menu.php">
      <input type="hidden" name="page" value="countries">

      <div class="col-12 col-md-2">
        <label class="form-label">Дата с</label>
        <input type="date" name="from" value="<?=h($from)?>" class="form-control">
      </div>
      <div class="col-12 col-md-2">
        <label class="form-label">Дата по</label>
        <input type="date" name="to" value="<?=h($to)?>" class="form-control">
      </div>

      <div class="col-12 col-md-2">
        <button type="submit" class="btn btn-primary w-100">Применить</button>
      </div>

      <div class="col-12 col-md-6 text-muted small">
        JOIN fix: <code>CONVERT(... USING utf8mb4) COLLATE utf8mb4_unicode_ci</code>
      </div>
    </form>


    <?php if ($geoMsg !== null): ?><div class="alert alert-success"><?=h($geoMsg)?></div><?php endif; ?>
    <?php if ($geoErr !== null): ?><div class="alert alert-danger"><?=h($geoErr)?></div><?php endif; ?>
    <form method="post" class="row g-2 align-items-end mb-3" onsubmit="return confirm('Применить GEO-обход к Kadam? Все страны кроме IN, неактивные — off.');">
      <input type="hidden" name="action" value="apply_geo_workaround">
      <input type="hidden" name="from" value="<?=h($from)?>">
      <input type="hidden" name="to" value="<?=h($to)?>">
      <input type="hidden" name="campaign_id" value="<?=h((string)cg_campaign_id($conn))?>">
      <div class="col-12">
        <button class="btn btn-sm btn-warning" type="submit">GEO-обход: все страны кроме IN + off неактивных</button>
        <span class="small text-muted ms-2">Неактивные = без кликов и расхода в Kadam за выбранный период. off ставится через <code>/stats/extended/bids</code> без снятия с модерации.</span>
      </div>
    </form>

    <hr class="mt-3 mb-2">

    <div class="row mb-3">
      <div class="col-12 col-md-6">
        <table class="table table-sm table-bordered mb-0">
          <thead class="table-light">
            <tr>
              <th>Период</th>
              <th class="text-end">Clicks</th>
              <th class="text-end">Cost</th>
              <th class="text-end">Revenue</th>
              <th class="text-end">Profit</th>
              <th class="text-end">ROI%</th>
              <th class="text-end">Lead2</th>
            </tr>
          </thead>
          <tbody>
            <tr>
              <td><?=h($from . ' … ' . $to)?></td>
              <td class="text-end"><?=number_format($summary['clicks'])?></td>
              <td class="text-end"><?=number_format($summary['cost'], 2)?></td>
              <td class="text-end"><?=number_format($summary['rev'], 2)?></td>
              <td class="text-end"><?=number_format($summary['profit'], 2)?></td>
              <td class="text-end"><?=number_format($summary['roi'], 2)?>%</td>
              <td class="text-end"><?=number_format($summary['lead2'])?></td>
            </tr>
          </tbody>
        </table>
      </div>

      <div class="col-12 col-md-6">
        <table class="table table-sm table-bordered mb-0">
          <thead class="table-light">
            <tr>
              <th>Последний час</th>
              <th class="text-end">Clicks</th>
              <th class="text-end">Cost</th>
              <th class="text-end">Revenue</th>
              <th class="text-end">Profit</th>
              <th class="text-end">ROI%</th>
              <th class="text-end">Lead2</th>
            </tr>
          </thead>
          <tbody>
            <tr>
              <td>NOW()-1h … NOW()</td>
              <td class="text-end"><?=number_format($hour['clicks'])?></td>
              <td class="text-end"><?=number_format($hour['cost'], 2)?></td>
              <td class="text-end"><?=number_format($hour['rev'], 2)?></td>
              <td class="text-end"><?=number_format($hour['profit'], 2)?></td>
              <td class="text-end"><?=number_format($hour['roi'], 2)?>%</td>
              <td class="text-end"><?=number_format($hour['lead2'])?></td>
            </tr>
          </tbody>
        </table>
      </div>
    </div>

    <p class="mb-0">GEO rows: <b><?=$totalCountries?></b></p>
  </div>
</div>

<div class="card">
  <div class="card-body table-responsive">
    <table class="table table-sm table-striped table-hover align-middle">
      <thead class="table-light">
        <tr>
          <th>GEO</th>
          <th class="text-end">Clicks</th>
          <th class="text-end">Cost</th>
          <th class="text-end">Revenue</th>
          <th class="text-end">Profit</th>
          <th class="text-end">ROI%</th>
          <th class="text-end">Lead2</th>
          <th class="text-end">CPA(L2)</th>
          <th class="text-end">Views</th>
          <th class="text-end">JS%</th>
          <th class="text-end">Scroll%</th>
          <th class="text-end">Active s</th>
          <th class="text-end">Liveness</th>
        </tr>
      </thead>
      <tbody>
        <?php if (!$rows): ?>
          <tr><td colspan="13" class="text-center text-muted">Нет данных.</td></tr>
        <?php else: ?>
          <?php foreach ($rows as $r): ?>
            <?php
              $rowClass = '';
              if ($r['roi'] > 0) $rowClass = 'table-success';
              elseif ($r['cost'] > 1.0 && $r['lead2'] === 0) $rowClass = 'table-danger';
            ?>
            <tr class="<?=$rowClass?>">
              <td><span class="badge text-bg-secondary"><?=h($r['geo'])?></span></td>
              <td class="text-end"><?=number_format($r['clicks'])?></td>
              <td class="text-end"><?=number_format($r['cost'], 2)?></td>
              <td class="text-end"><?=number_format($r['revenue'], 2)?></td>
              <td class="text-end"><?=number_format($r['profit'], 2)?></td>
              <td class="text-end"><?=number_format($r['roi'], 2)?>%</td>
              <td class="text-end fw-semibold"><?=number_format($r['lead2'])?></td>
              <td class="text-end"><?=number_format($r['cpa2'], 4)?></td>
              <td class="text-end"><?=number_format($r['views'])?></td>
              <td class="text-end"><?=number_format($r['js_pct'], 1)?>%</td>
              <td class="text-end"><?=number_format($r['scroll'])?>%</td>
              <td class="text-end"><?=number_format($r['active'])?></td>
              <td class="text-end"><?=number_format($r['liveness'])?></td>
            </tr>
          <?php endforeach; ?>
        <?php endif; ?>
      </tbody>
    </table>
  </div>
</div>

<?php $conn->close(); ?>
