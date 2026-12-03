<?php
declare(strict_types=1);
/** api_buy_console.php — JSON-бэкенд единой страницы закупа (Kadam v1 + CRM). */
require_once __DIR__ . '/config.php';
require_once __DIR__ . '/lib/BuyControl.php';
require_once __DIR__ . '/lib/BuySuggest.php';
require_once __DIR__ . '/lib/PublisherFilter.php';
require_once __DIR__ . '/lib/BuyDataSnapshot.php';
require_once __DIR__ . '/lib/BuyClickMetrics.php';
require_once __DIR__ . '/lib/BuySnapshotBuilder.php';
require_once __DIR__ . '/lib/BuyCampaignSettings.php';
require_once __DIR__ . '/lib/BuyCampaignBidPolicy.php';
header('Content-Type: application/json; charset=utf-8');

csrf_check();

const BC_API = 'https://partners.kadam.net/api/v1';
const BC_LOG = __DIR__ . '/var/buy-console.log';
const BC_BACKUP_DIR = __DIR__ . '/var/buy-console-backups';

function bc_out(array $d, int $code = 200): never {
  http_response_code($code);
  echo json_encode($d, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
  exit;
}
function bc_num($v): float { return (float)str_replace([' ', '$', '%'], '', (string)$v); }
function bc_log(string $s): void { @file_put_contents(BC_LOG, '[' . gmdate('Y-m-d H:i:s') . " UTC] " . $s . "\n", FILE_APPEND | LOCK_EX); }
function bc_save_algorithm(mysqli $db, int $cid, int $did, array $v): bool
{
  $minSpend = max(0.01, min(10.0, (float)($v['min_spend'] ?? 0.20)));
  $maxLoss  = min(1.0, max(-100.0, (float)($v['max_loss_pct'] ?? 0)));
  $topN = max(1, min(50, (int)($v['top_countries_limit'] ?? 10)));
  $cpc = max(0.01, min(1.0, (float)($v['coef_cpc'] ?? 0.5)));
  $epmK = max(0.01, min(10.0, (float)($v['coef_epm'] ?? 1)));
  $ads = max(1, min(10000, (int)($v['max_ads_per_user'] ?? 20)));
  $retest = (int)($v['retest_enabled'] ?? 1) === 1 ? 1 : 0;
  $read = $db->prepare('SELECT max_loss_usd,max_bid_override FROM crm_buy_algorithm_settings WHERE campaign_id=? AND domain_id=? LIMIT 1');
  if (!$read) return false;
  $read->bind_param('ii', $cid, $did);
  if (!$read->execute()) return false;
  $existing = $read->get_result()->fetch_assoc() ?: [];
  $read->close();
  try { $caps = BuyCampaignSettings::normalizeOverrides($v, $existing); }
  catch (InvalidArgumentException $e) { return false; }
  $maxLossUsd = $caps['max_loss_usd'] === null ? null : (string)$caps['max_loss_usd'];
  $maxBidOverride = $caps['max_bid_override'] === null ? null : (string)$caps['max_bid_override'];
  $st = $db->prepare('INSERT INTO crm_buy_algorithm_settings
      (campaign_id,domain_id,min_spend,max_loss_pct,retest_enabled,top_countries_limit,coef_cpc,coef_epm,max_ads_per_user,max_loss_usd,max_bid_override,updated_by)
      VALUES (?,?,?,?,?,?,?,?,?,?,?,?)
      ON DUPLICATE KEY UPDATE min_spend=VALUES(min_spend),max_loss_pct=VALUES(max_loss_pct),
        retest_enabled=VALUES(retest_enabled),top_countries_limit=VALUES(top_countries_limit),
        coef_cpc=VALUES(coef_cpc),coef_epm=VALUES(coef_epm),max_ads_per_user=VALUES(max_ads_per_user),
        max_loss_usd=VALUES(max_loss_usd),max_bid_override=VALUES(max_bid_override),
        updated_at=NOW(),updated_by=VALUES(updated_by)');
  if (!$st) return false;
  $who = 'crm:' . (string)($_SERVER['REMOTE_USER'] ?? 'basic-auth');
  $st->bind_param('iiddiiddisss', $cid, $did, $minSpend, $maxLoss, $retest, $topN, $cpc, $epmK, $ads, $maxLossUsd, $maxBidOverride, $who);
  return $st->execute();
}

function bc_audit(mysqli $db, string $action, int $did, int $cid, string $target, array $before, array $after, bool $ok, ?string $error = null): void
{
  $st = $db->prepare('INSERT INTO crm_buy_actions (actor,domain_id,campaign_id,action,target,before_json,after_json,result,error)
                      VALUES (?,?,?,?,?,?,?,?,?)');
  if (!$st) { bc_log(sprintf('AUDIT-FALLBACK %s cid=%d ok=%d', $action, $cid, (int)$ok)); return; }
  $actor = 'crm:' . (string)($_SERVER['REMOTE_USER'] ?? 'basic-auth');
  $b = json_encode($before, JSON_UNESCAPED_UNICODE);
  $a = json_encode($after, JSON_UNESCAPED_UNICODE);
  $res = $ok ? 'ok' : 'fail';
  $st->bind_param('siissssss', $actor, $did, $cid, $action, $target, $b, $a, $res, $error);
  $st->execute();
}

function bc_req(string $method, string $path, string $token, ?array $body = null): array {
  $ch = curl_init(BC_API . $path);
  $headers = ['Authorization: Bearer ' . $token, 'Accept: application/json', 'User-Agent: curl/8.5.0'];
  $opt = [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 60, CURLOPT_CONNECTTIMEOUT => 10,
          CURLOPT_ENCODING => '', CURLOPT_HTTPHEADER => $headers];
  if ($body !== null) {
    $headers[] = 'Content-Type: application/json';
    $opt[CURLOPT_HTTPHEADER] = $headers;
    $opt[CURLOPT_CUSTOMREQUEST] = $method;
    $opt[CURLOPT_POSTFIELDS] = json_encode($body, JSON_UNESCAPED_SLASHES);
  }
  curl_setopt_array($ch, $opt);
  $raw = curl_exec($ch);
  $http = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
  curl_close($ch);
  $j = json_decode((string)$raw, true);
  return ['http' => $http, 'json' => is_array($j) ? $j : [], 'raw' => (string)$raw];
}
function bc_bid_override(mysqli $db, int $cid): ?float
{
  $st = $db->prepare('SELECT max_bid_override FROM crm_buy_algorithm_settings WHERE campaign_id=? LIMIT 1');
  if (!$st) return null;
  $st->bind_param('i', $cid);
  if (!$st->execute()) { $st->close(); return null; }
  $row = $st->get_result()->fetch_assoc();
  $st->close();
  $value = $row['max_bid_override'] ?? null;
  return is_numeric($value) && (float)$value > 0 ? (float)$value : null;
}

function bc_max_bid(mysqli $db, string $token, int $cid): float
{
  $r = bc_req('GET', '/stats/extended/campaign-restrictions/' . $cid, $token);
  $raw = $r['json']['data']['maxBid'] ?? ($r['json']['data']['max_bid'] ?? null);
  $v = (float)str_replace(['$', ' '], '', (string)$raw);
  if ($v <= 0) $v = 0.0215;
  $override = bc_bid_override($db, $cid);
  if ($override !== null) $v = min($v, $override);
  return min($v, 10.0);
}

function bc_pilot_bid_cap(mysqli $db, string $token, int $cid): ?float
{
  if (bc_bid_override($db, $cid) === null) return null;
  return min(0.0002, bc_max_bid($db, $token, $cid));
}

function bc_any_token(mysqli $db): string
{
  $probe = 0;
  $q0 = $db->query('SELECT campaign_id FROM crm_buy_campaigns WHERE is_enabled=1 ORDER BY domain_id LIMIT 1');
  if ($q0 && ($x0 = $q0->fetch_row())) $probe = (int)$x0[0];
  $first = '';
  $q = $db->query("SELECT params_json FROM crm_cron_jobs WHERE connector='kadam_cost_v1' AND is_enabled=1 ORDER BY updated_at DESC LIMIT 20");
  while ($q && ($x = $q->fetch_row())) {
    $p = json_decode((string)$x[0], true);
    $t = (string)($p['bearer'] ?? ($p['api_key'] ?? ''));
    if ($t === '') continue;
    if ($first === '') $first = $t;
    if ($probe > 0) {
      $r = bc_req('GET', '/campaigns/' . $probe, $t);
      if (!empty($r['json']['success']) && (int)($r['json']['data']['id'] ?? 0) === $probe) return $t;
    }
  }
  if ($first !== '') return $first;
  bc_out(['success' => false, 'error' => 'нет рабочего bearer Kadam'], 500);
}

function bc_token(mysqli $db, int $cid, bool $validate = true): string {
  $q = $db->query("SELECT params_json FROM crm_cron_jobs WHERE connector='kadam_cost_v1' AND is_enabled=1 ORDER BY updated_at DESC LIMIT 20");
  while ($q && ($x = $q->fetch_row())) {
    $p = json_decode((string)$x[0], true);
    $t = (string)($p['bearer'] ?? ($p['api_key'] ?? ''));
    if ($t === '') continue;
    if (!$validate) return $t;
    $r = bc_req('GET', '/campaigns/' . $cid, $t);
    if (!empty($r['json']['success']) && (int)($r['json']['data']['id'] ?? 0) === $cid) return $t;
  }
  bc_out(['success' => false, 'error' => 'нет рабочего bearer Kadam'], 500);
}
function bc_campaign(string $token, int $cid): array {
  $r = bc_req('GET', '/campaigns/' . $cid, $token);
  if (empty($r['json']['success'])) bc_out(['success' => false, 'error' => 'Kadam: campaign read failed', 'raw' => mb_substr($r['raw'], 0, 300)], 502);
  return $r['json']['data'];
}
function bc_live_domain(mysqli $db, int $did): array {
  if ($did <= 0) bc_out(['success'=>false,'error'=>'domain_id required'],400);
  $q = $db->query('SELECT id,domain,db_name FROM crm_domains WHERE id=' . (int)$did . " AND status='live' LIMIT 1");
  if (!$q || !($x = $q->fetch_assoc())) bc_out(['success'=>false,'error'=>'live domain not found'],404);
  return ['id'=>(int)$x['id'],'domain'=>(string)$x['domain'],'db_name'=>(string)$x['db_name']];
}
function bc_campaign_context(mysqli $db, int $did, int $cid): array
{
  $registry = db_all($db, "SELECT d.id AS domain_id,c.campaign_id
                           FROM crm_domains d JOIN crm_buy_campaigns c ON c.domain_id=d.id
                           WHERE d.status='live' AND c.is_enabled=1");
  try { $scope = BuyDataSnapshot::resolveCampaignScope($did, $cid, $registry); }
  catch (InvalidArgumentException $e) { bc_out(['success'=>false,'error'=>$e->getMessage()], 400); }
  $q = $db->query('SELECT id,domain,db_name FROM crm_domains WHERE id=' . (int)$scope['domain_id'] . " AND status='live' LIMIT 1");
  if (!$q || !($domain = $q->fetch_assoc())) bc_out(['success'=>false,'error'=>'домен не найден'],404);
  $campaignCount = count(array_filter($registry, static fn($row) => (int)$row['domain_id'] === (int)$scope['domain_id']));
  return ['scope'=>$scope,'domain'=>$domain,'campaign_count'=>$campaignCount];
}
function bc_clicks_by_country(mysqli $db, string $dbName, int $cid, array $window, ?array &$meta = null): array
{
  $meta = ['status'=>'unknown','fetched_at'=>null,'coverage'=>null];
  if (!preg_match('/^[A-Za-z0-9_]+$/', $dbName)) { $meta['status']='error'; $meta['error_code']='BAD_DB_NAME'; return []; }
  $bounds = BuyDataSnapshot::epochWindow($window);
  try {
    $q = $db->query("SELECT UPPER(COALESCE(NULLIF(country,''),NULLIF(c3,''))) cc,
                            click_id,js,page_views,watch10,watch_sec,cost,revenue
                       FROM `$dbName`.clicks
                      WHERE ts>=FROM_UNIXTIME(" . (int)$bounds['from'] . ")
                        AND ts<FROM_UNIXTIME(" . (int)$bounds['to_exclusive'] . ")
                        AND campaign_id='" . (int)$cid . "'");
    if ($q === false) { $meta['status']='error'; $meta['error_code']='CLICK_QUERY_FAILED'; return []; }
    $rows = [];
    while ($row = $q->fetch_assoc()) $rows[] = $row;
    $out = BuyClickMetrics::byCountry($rows);
    $meta['status']='ok'; $meta['fetched_at']=gmdate(DATE_ATOM); $meta['coverage']=1.0;
    return $out;
  } catch (Throwable $e) { $meta['status']='error'; $meta['error_code']='CLICK_QUERY_FAILED'; return []; }
}
function cc_map(mysqli $db): array {
  $m = [];
  $q = $db->query("SELECT kadam_id, cc, title FROM fapacrm.kadam_geolist WHERE kadam_id>0 AND cc<>''");
  if ($q) while ($x = $q->fetch_assoc()) $m[(int)$x['kadam_id']] = ['cc' => (string)$x['cc'], 'title' => (string)$x['title']];
  return $m;
}
function bc_countries(string $token, int $cid, array $ccMap, array $camp, array $window, ?array &$meta = null): array {
  $meta = ['status'=>'unknown','fetched_at'=>null,'coverage'=>null];
  $toInclusive = BuyDataSnapshot::providerInclusiveEnd($window);
  $timezone = BuyDataSnapshot::timezoneOffsetHours((string)$window['timezone']);
  $r = bc_req('POST', '/stats/extended', $token, [
    'campaignIds' => [$cid], 'perPage' => 500, 'pathIds' => [130],
    'filters' => ['dateFrom' => $window['from'], 'dateTo' => $toInclusive, 'timezone' => $timezone],
  ]);
  if (!empty($r['json']['success'])) { $meta['status']='ok'; $meta['fetched_at']=gmdate(DATE_ATOM); $meta['coverage']=1.0; }
  else { $meta['status']='error'; $meta['error_code']='KADAM_STATS_FAILED'; }
  $bidBy = [];
  foreach ((array)($camp['bids'] ?? []) as $b)
    foreach ((array)($b['countries'] ?? []) as $kid) $bidBy[(int)$kid] = ['bid' => (float)($b['bid'] ?? 0), 'lead' => (float)($b['leadCost'] ?? 0)];
  $out = [];
  foreach ((array)($r['json']['data']['rows'] ?? []) as $row) {
    $n = (array)($row['name'] ?? []);
    if (($n['type'] ?? '') !== 'slice_value') continue;
    $kid = (int)($n['id'] ?? 0);
    $cc = $ccMap[$kid]['cc'] ?? '';
    $out[] = [
      'kid' => $kid, 'cc' => $cc !== '' ? $cc : ('K' . $kid),
      'title' => (string)($n['title'] ?? ($ccMap[$kid]['title'] ?? '')),
      'views' => bc_num($row['views'] ?? 0), 'clicks' => bc_num($row['clicks'] ?? 0),
      'spend' => bc_num($row['spending'] ?? 0), 'roi' => bc_num($row['ROI'] ?? 0),
      'bid' => $bidBy[$kid]['bid'] ?? null, 'lead' => $bidBy[$kid]['lead'] ?? null,
    ];
  }
  usort($out, static fn($a, $b) => ($b['clicks'] <=> $a['clicks']) ?: ($b['spend'] <=> $a['spend']));
  return $out;
}
function bc_sites(string $token, int $cid): array {
  $r = bc_req('POST', '/stats/sites', $token, [
    'page' => 1, 'perPage' => 100, 'filters' => ['campaignIds' => [$cid], 'view' => 'all'],
  ]);
  $out = [];
  foreach ((array)($r['json']['data']['rows'] ?? []) as $row) {
    $out[] = [
      'zone' => (string)($row['macrosId'] ?? ''), 'bl' => !empty($row['isInBlackList']),
      'views' => bc_num($row['views'] ?? 0), 'clicks' => bc_num($row['clicks'] ?? 0),
      'spend' => bc_num($row['spending'] ?? 0), 'roi' => bc_num($row['ROI'] ?? 0),
      'bid' => $row['bid'] ?? null, 'cpm' => bc_num($row['CPM'] ?? 0),
    ];
  }
  usort($out, static fn($a, $b) => $b['clicks'] <=> $a['clicks']);
  return ['rows' => $out, 'total' => (int)($r['json']['data']['totalRows'] ?? count($out))];
}
function bc_backup(int $cid, array $camp): string {
  if (!is_dir(BC_BACKUP_DIR)) @mkdir(BC_BACKUP_DIR, 0700, true);
  $f = BC_BACKUP_DIR . '/' . $cid . '-' . gmdate('Ymd-His') . '.json';
  file_put_contents($f, json_encode(['campaignId' => $cid, 'bids' => $camp['bids'] ?? [], 'status' => $camp['status'] ?? null], JSON_UNESCAPED_UNICODE));
  chmod($f, 0600);
  return basename($f);
}
function bc_full_update(string $token, int $cid, array $camp, array $bids): array {
  $allowed = array_flip(explode(' ', 'type folderId cpType url name bids cities isps postConversion connectionType conversion platformVersions devices browsers languages categories audiences maxCpm autorules macrosGroups ssps sites ips disableProxy subAges commonMoneyLimit dayMoneyLimit isEvenDistribution materialViews campaignView dayClickLimit minBlockViews maxBlockViews dayConversionsLimit totalLossLimit startDate stopDate timezone time'));
  $payload = [];
  foreach ($camp as $k => $v) if (isset($allowed[$k])) $payload[$k] = $v;
  $payload['bids'] = array_values($bids);
  $v = bc_req('POST', '/campaigns/validate', $token, $payload);
  if (empty($v['json']['success'])) return ['ok' => false, 'msg' => 'validate: ' . mb_substr(json_encode($v['json']['msg'] ?? [], JSON_UNESCAPED_UNICODE), 0, 220), 'readback' => null];
  $r = bc_req('PUT', '/campaigns/' . $cid . '/update', $token, $payload);
  $ok = !empty($r['json']['success']);
  $msg = $ok ? 'ok' : mb_substr($r['raw'], 0, 220);
  if ($ok) {
    bc_req('POST', '/campaigns/activate', $token, ['campaignIds' => [$cid]]);
    sleep(2);
  }
  $rb = $ok ? bc_campaign($token, $cid) : null;
  return ['ok' => $ok, 'msg' => $msg, 'readback' => $rb ? ($rb['bids'] ?? []) : null, 'status' => $rb['status'] ?? null];
}
function bc_set_bids(string $token, int $cid, array $bids): array {
  $r = bc_req('PUT', '/campaigns/' . $cid . '/bid', $token, ['bids' => array_values($bids)]);
  $j = $r['json'];
  $ok = !empty($j['success']);
  $msg = $ok ? 'ok' : (json_encode($j['msg'] ?? [], JSON_UNESCAPED_UNICODE) ?: mb_substr($r['raw'], 0, 220));
  $rb = $ok ? bc_campaign($token, $cid) : null;
  return ['ok' => $ok, 'msg' => $msg, 'readback' => $rb ? ($rb['bids'] ?? []) : null];
}

$db = db_connect();
$action = req_str('action', 'status');
$did = req_int('domain_id', 0);
$domainOnlyActions = ['list','log','account_geo','mcp_report','publisher_filter_get','publisher_filter_save'];
$customScopeActions = ['apply_manual_bids','top_countries'];
if (in_array($action, $domainOnlyActions, true)) {
  if (in_array($action, ['publisher_filter_get','publisher_filter_save'], true)) $domain = bc_live_domain($db, $did);
} elseif (!in_array($action, $customScopeActions, true)) {
  $requestedCid = req_int('campaign_id', 0);
  $context = bc_campaign_context($db, $did, $requestedCid);
  $domain = $context['domain'];
  $did = (int)$context['scope']['domain_id'];
  $cid = (int)$context['scope']['campaign_id'];
  $noKadamRead = in_array($action, ['test_on', 'test_off', 'save_algorithm'], true);
  $token = bc_token($db, $cid, !$noKadamRead);
  if (!$noKadamRead) $camp = bc_campaign($token, $cid);
}

if ($action === 'status') {
  $window = BuyDataSnapshot::windowForDays(1, 'UTC+03:00');
  $cc = cc_map($db);
  $rev = 0.0;
  $q = $db->query("SELECT ROUND(SUM(amount),6) FROM crm_finance_daily WHERE domain_id=" . $did . " AND kind='revenue' AND d='" . $db->real_escape_string($window['from']) . "'");
  if ($q && ($x = $q->fetch_row())) $rev = (float)$x[0];
  $kadamMeta = [];
  $countryRows = bc_countries($token, $cid, $cc, $camp, $window, $kadamMeta);
  $snapshot = BuyDataSnapshot::build(
    ['type'=>'campaign','domain_id'=>$did,'campaign_id'=>$cid],
    $window,
    ['kadam'=>$kadamMeta,'crm_finance_daily'=>['status'=>'partial','fetched_at'=>gmdate(DATE_ATOM),'coverage'=>null]],
    ['domain_revenue'=>$rev]
  );
  $state = [];
  $raw = @file_get_contents('/var/lib/kadam-buy-guard-v1.json');
  if ($raw !== false) { $j = json_decode($raw, true); if (is_array($j)) $state = $j[(string)$cid] ?? []; }
  bc_out(['success' => true, 'data' => [
    'domain' => $domain, 'campaign' => [
      'id' => $cid, 'status' => (int)($camp['status'] ?? -1), 'name' => (string)($camp['name'] ?? ''),
      'dayMoneyLimit' => $camp['dayMoneyLimit'] ?? null, 'commonMoneyLimit' => $camp['commonMoneyLimit'] ?? null,
      'bids' => $camp['bids'] ?? [],
    ],
    'crm_revenue_today' => $rev,
    'countries' => $countryRows,
    'sites' => bc_sites($token, $cid),
    'guard' => $state,
    'snapshot' => $snapshot,
    'csrf' => csrf_token(),
  ]]);
}

if ($action === 'list') {
  $q = $db->query("SELECT d.id AS domain_id, d.domain, c.campaign_id
                   FROM crm_domains d JOIN crm_buy_campaigns c
                     ON c.domain_id=d.id AND c.is_enabled=1
                   ORDER BY d.domain");
  $registry = [];
  while ($q && ($x = $q->fetch_assoc())) $registry[] = $x;
  $token = $registry ? bc_token($db, (int)$registry[0]['campaign_id'], false) : '';
  $ctl = new BuyControl($db, $token);
  $all = $ctl->campaigns(); // один запрос POST /campaigns на все кампании
  $listCalls = $ctl->apiCalls();
  $guard = [];
  $raw = @file_get_contents('/var/lib/kadam-buy-guard-v1.json');
  if ($raw !== false) { $g = json_decode($raw, true); if (is_array($g)) $guard = $g; }
  $rows = [];
  foreach ($registry as $x) {
    $cid = (int)$x['campaign_id'];
    $live = $all[$cid] ?? $ctl->campaign($cid);
    $status = (int)($live['status'] ?? -1);
    $statusLabel = !empty($live['status_label']) ? (string)$live['status_label'] : BuyControl::statusLabel($status);
    $ctl->statusCache($cid, (int)$x['domain_id'], $status,
      isset($live['dayMoneyLimit']) ? (float)$live['dayMoneyLimit'] : null,
      $live ? null : 'Kadam API unavailable');
    $test = $ctl->testRow($cid);
    $rev = 0.0; $spend = 0.0; $clicks = 0.0;
    $f = $db->query("SELECT kind, SUM(amount) a, SUM(CAST(JSON_EXTRACT(meta_json,'$.clicks') AS DECIMAL(14,2))) k
                     FROM crm_finance_daily
                     WHERE domain_id=" . (int)$x['domain_id'] . " AND d=CURDATE()
                       AND kind IN ('revenue','cost') GROUP BY kind");
    while ($f && ($y = $f->fetch_assoc())) {
      if ($y['kind'] === 'revenue') $rev = (float)$y['a'];
      if ($y['kind'] === 'cost') { $spend = (float)$y['a']; $clicks = (float)$y['k']; }
    }
    $rows[] = [
      'domain_id' => (int)$x['domain_id'], 'domain' => (string)$x['domain'], 'cid' => $cid,
      'status' => $status, 'status_label' => $statusLabel,
      'day_limit' => $live['dayMoneyLimit'] ?? null,
      'spend' => $spend, 'revenue' => $rev, 'clicks' => $clicks,
      'roi' => $spend > 0 ? (($rev - $spend) / $spend * 100) : null,
      'test_active' => BuyControl::testModeActive($test),
      'test_expires_at' => $test['expires_at'] ?? null,
      'guard' => $guard[(string)$cid] ?? [],
      'api_ok' => (bool)$live,
    ];
  }
  bc_out(['success' => true, 'data' => $rows, 'count' => count($rows),
          'api_calls' => $listCalls,
          'fetched_at' => gmdate('Y-m-d H:i:s'), 'csrf' => csrf_token()]);
}

if ($action === 'log') {
  $limit = min(200, max(1, req_int('limit', 100)));
  $q = $db->query("SELECT ts,actor,domain_id,campaign_id,action,target,result,error,
                          LEFT(before_json,300) before_json, LEFT(after_json,300) after_json
                   FROM crm_buy_actions ORDER BY ts DESC LIMIT " . $limit);
  $items = [];
  while ($q && ($x = $q->fetch_assoc())) $items[] = $x;
  bc_out(['success' => true, 'data' => $items]);
}

if ($action === 'account_geo') {
  require_once __DIR__ . '/lib/connectors/MyBidMcp.php';
  $days = min(30, max(1, req_int('days', 7)));
  try { $window = BuyDataSnapshot::requestedWindow(req_str('from',''), req_str('to',''), $days, 'UTC+03:00'); }
  catch (InvalidArgumentException $e) { bc_out(['success'=>false,'error'=>'invalid reporting window'], 400); }
  $days = (int)(new DateTimeImmutable($window['from'], new DateTimeZone('UTC')))->diff(new DateTimeImmutable($window['to_exclusive'], new DateTimeZone('UTC')))->days;
  $from = $window['from']; $to = BuyDataSnapshot::providerInclusiveEnd($window);
  $fresh = req_int('fresh', 0) === 1;

  $tok = bc_any_token($db);
  $ctl = new BuyControl($db, $tok);
  $all = $ctl->campaigns();
  $ids = array_keys($all);
  if (!$ids) bc_out(['success' => false, 'error' => 'нет кампаний в аккаунте'], 502);

  $kd = [];
  $ccMap = cc_map($db);
  $parts = array_chunk($ids, 200);
  foreach ($parts as $part) {
    $r = ['json'=>[], 'raw'=>''];
    for ($attempt = 0; $attempt < 3; $attempt++) {
      $r = bc_req('POST', '/stats/extended', $tok, [
        'campaignIds' => array_values($part), 'perPage' => 500, 'pathIds' => [130],
        'filters' => ['dateFrom' => $from, 'dateTo' => $to, 'timezone' => BuyDataSnapshot::timezoneOffsetHours($window['timezone'])],
      ]);
      if (!empty($r['json']['success'])) break;
      usleep(700000);
    }
    if (empty($r['json']['success'])) bc_out(['success' => false, 'error' => 'Kadam stats failed', 'raw' => mb_substr((string)$r['raw'], 0, 200)], 502);
    foreach ((array)($r['json']['data']['rows'] ?? []) as $row) {
      $n = (array)($row['name'] ?? []);
      if (($n['type'] ?? '') !== 'slice_value') continue;
      $kid = (int)($n['id'] ?? 0);
      $code = $ccMap[$kid]['cc'] ?? '';
      $key = $code !== '' ? $code : ('K' . $kid);
      if (!isset($kd[$key])) $kd[$key] = ['cc' => $key, 'title' => (string)($n['title'] ?? ''),
        'views' => 0.0, 'clicks' => 0.0, 'spend' => 0.0];
      $kd[$key]['views'] += bc_num($row['views'] ?? 0);
      $kd[$key]['clicks'] += bc_num($row['clicks'] ?? 0);
      $kd[$key]['spend'] += bc_num($row['spending'] ?? 0);
    }
  }
  $kadam = array_values($kd);
  usort($kadam, static fn($a, $b) => ($b['clicks'] <=> $a['clicks']) ?: ($b['spend'] <=> $a['spend']));

  $mb = ['rows'=>[],'totals'=>null,'truncated'=>false,'cached'=>false,'fetched_at'=>null];
  $mybidMeta = ['status'=>'missing','fetched_at'=>null,'coverage'=>0.0];
  if (MyBidMcp::available()) {
    try {
      $mb = MyBidMcp::accountRange($from, $to, ['date', 'country'], $fresh);
      $mybidMeta = ['status'=>!empty($mb['truncated'])?'partial':'ok','fetched_at'=>$mb['fetched_at']??null,'coverage'=>empty($mb['truncated'])?1.0:null];
    } catch (Throwable $e) { $mybidMeta = ['status'=>'error','fetched_at'=>null,'coverage'=>null,'error_code'=>'MYBID_REPORT_FAILED']; }
  } else { $mybidMeta['status']='error'; $mybidMeta['error_code']='MYBID_UNAVAILABLE'; }
  $rows = [];
  foreach ((array)$mb['rows'] as $r) {
    $money = (float)($r['money'] ?? 0);
    $impr = (float)($r['impressions'] ?? 0);
    $clicks = (float)($r['clicks'] ?? 0);
    $rows[] = [
      'date' => (string)($r['date'] ?? ''), 'cc' => strtoupper((string)($r['country'] ?? '')),
      'money' => round($money, 6), 'impressions' => (int)$impr, 'clicks' => (int)$clicks,
      'cpm' => $impr > 0 ? round($money / $impr * 1000, 6) : 0.0,
      'epc' => $clicks > 0 ? round($money / $clicks, 6) : 0.0,
    ];
  }
  $minEpm = max(0.0, min(100000.0, (float)req_str('min_epm', '0')));
  $rows = BuySuggest::accountRows($rows, $minEpm);
  $snapshot = BuyDataSnapshot::build(['type'=>'account'], $window, [
    'kadam'=>['status'=>'ok','fetched_at'=>gmdate(DATE_ATOM),'coverage'=>1.0],
    'mybid'=>$mybidMeta,
  ], ['campaign_count'=>count($ids),'kadam_countries'=>$kadam,'account_country_rows'=>$rows]);

  bc_out(['success' => true, 'from' => $from, 'to' => $to, 'window'=>$window, 'snapshot'=>$snapshot, 'days' => $days,
          'min_epm' => $minEpm, 'csrf' => csrf_token(),
          'campaigns' => count($ids), 'kadam' => $kadam, 'rows' => $rows,
          'countries' => BuySuggest::countryRows($rows),
          'daily' => BuySuggest::dailyRows($rows),
          'totals' => $mb['totals'], 'truncated' => (bool)$mb['truncated'],
          'cached' => (bool)$mb['cached']]);
}

if ($action === 'publisher_filter_get') {
  $did = req_int('domain_id', 0);
  $q = $db->query('SELECT * FROM crm_publisher_filter WHERE domain_id=' . $did . ' LIMIT 1');
  $data = ($q && ($x = $q->fetch_assoc())) ? $x : PublisherFilter::defaults();
  bc_out(['success' => true, 'data' => $data, 'csrf' => csrf_token()]);
}

if ($action === 'algorithm') {
  $q = $db->query('SELECT * FROM crm_buy_algorithm_settings WHERE campaign_id=' . (int)$cid . ' LIMIT 1');
  $data = ($q && ($x = $q->fetch_assoc())) ? $x : [];
  bc_out(['success' => true, 'data' => $data, 'csrf' => csrf_token()]);
}

if ($action === 'mcp_report') {
  require_once __DIR__ . '/lib/connectors/MyBidMcp.php';
  $days = min(30, max(1, req_int('days', 7)));
  try { $window = BuyDataSnapshot::requestedWindow(req_str('from',''), req_str('to',''), $days, 'UTC+03:00'); }
  catch (InvalidArgumentException $e) { bc_out(['success'=>false,'error'=>'invalid reporting window'], 400); }
  $days = (int)(new DateTimeImmutable($window['from'], new DateTimeZone('UTC')))->diff(new DateTimeImmutable($window['to_exclusive'], new DateTimeZone('UTC')))->days;
  if (!MyBidMcp::available()) bc_out(['success' => false, 'error' => 'MyBid MCP token недоступен'], 503);
  $domain = bc_live_domain($db, req_int('domain_id', 0));
  $tag = MyBidMcp::tagId(strtolower((string)$domain['domain']));
  if (!$tag) bc_out(['success' => false, 'error' => 'тег MyBid для домена не найден'], 404);
  $to = BuyDataSnapshot::providerInclusiveEnd($window);
  $rep = MyBidMcp::reportRange($tag, $window['from'], $to, ['country'], req_int('fresh', 0) === 1);
  bc_out(['success' => true, 'tag_id' => $tag, 'from' => $window['from'], 'to' => $to,
          'window'=>$window, 'days' => $days, 'rows' => $rep['rows'], 'totals' => $rep['totals'],
          'cached' => (bool)$rep['cached'], 'fetched_at'=>$rep['fetched_at']??null, 'truncated' => (bool)$rep['truncated']]);
}

if ($action === 'top_countries') {
  require_once __DIR__ . '/lib/connectors/MyBidMcp.php';
  $days = min(30, max(1, req_int('days', 7)));
  try { $window = BuyDataSnapshot::requestedWindow(req_str('from',''), req_str('to',''), $days, 'UTC+03:00'); }
  catch (InvalidArgumentException $e) { bc_out(['success'=>false,'error'=>'invalid reporting window'], 400); }
  $days = (int)(new DateTimeImmutable($window['from'], new DateTimeZone('UTC')))->diff(new DateTimeImmutable($window['to_exclusive'], new DateTimeZone('UTC')))->days;
  $ctx = bc_campaign_context($db, req_int('domain_id', 0), req_int('campaign_id', 0));
  $scope = $ctx['scope']; $domain = $ctx['domain']; $did = (int)$scope['domain_id']; $cid = (int)$scope['campaign_id'];
  $to = BuyDataSnapshot::providerInclusiveEnd($window);
  $tok = bc_token($db, $cid, false);
  $cfgRow = [];
  $q = $db->query('SELECT * FROM crm_buy_algorithm_settings WHERE campaign_id=' . $cid . ' LIMIT 1');
  if ($q && ($x = $q->fetch_assoc())) $cfgRow = $x;
  $cfg = [
    'coef_cpc' => (float)($cfgRow['coef_cpc'] ?? 0.5),
    'coef_epm' => (float)($cfgRow['coef_epm'] ?? 1.0),
    'max_ads_per_user' => (int)($cfgRow['max_ads_per_user'] ?? 20),
    'max_bid_override' => is_numeric($cfgRow['max_bid_override'] ?? null) ? (float)$cfgRow['max_bid_override'] : null,
    'max_loss_usd' => is_numeric($cfgRow['max_loss_usd'] ?? null) ? (float)$cfgRow['max_loss_usd'] : null,
    'max_bid' => bc_max_bid($db, $tok, $cid),
  ];
  $camp = bc_campaign($tok, $cid);
  $kadamMeta = [];
  $kadam = bc_countries($tok, $cid, cc_map($db), $camp, $window, $kadamMeta);

  $moneyByCc = []; $mybidMeta = ['status'=>'missing','fetched_at'=>null,'coverage'=>0.0];
  if ($ctx['campaign_count'] > 1) {
    $mybidMeta['status'] = 'partial';
    $mybidMeta['error_code'] = 'DOMAIN_HAS_MULTIPLE_CAMPAIGNS';
  } elseif (MyBidMcp::available()) {
    $tag = MyBidMcp::tagId(strtolower((string)$domain['domain']));
    if ($tag !== null) {
      try {
        $rep = MyBidMcp::reportRange($tag, $window['from'], $to, ['country'], req_int('fresh', 0) === 1);
        foreach ((array)$rep['rows'] as $row) {
          $cc = strtoupper((string)($row['country'] ?? ''));
          if ($cc === '') continue;
          $moneyByCc[$cc] = [
            'money'=>(float)($row['money'] ?? 0),
            'impressions'=>(float)($row['impressions'] ?? 0),
            'clicks'=>(float)($row['clicks'] ?? 0),
          ];
        }
        $mybidMeta['status'] = !empty($rep['truncated']) ? 'partial' : 'ok';
        $mybidMeta['coverage'] = empty($rep['truncated']) ? 1.0 : null;
        $mybidMeta['fetched_at'] = $rep['fetched_at'] ?? null;
      } catch (Throwable $e) {
        $mybidMeta['status'] = 'error'; $mybidMeta['error_code'] = 'MYBID_REPORT_FAILED';
      }
    } else {
      $mybidMeta['error_code'] = 'DOMAIN_TAG_MISSING';
    }
  } else {
    $mybidMeta['error_code'] = 'MYBID_UNAVAILABLE';
  }

  $clickMeta = [];
  $clicksByCc = bc_clicks_by_country($db, (string)$domain['db_name'], $cid, $window, $clickMeta);
  if ($ctx['campaign_count'] > 1 && $mybidMeta['status'] === 'ok') {
    $mybidMeta['status'] = 'partial'; $mybidMeta['coverage'] = null;
    $mybidMeta['error_code'] = 'DOMAIN_REVENUE_NOT_CAMPAIGN_ATTRIBUTED';
  }
  $rows = BuySnapshotBuilder::campaignCountries($kadam, $moneyByCc, $clicksByCc, $cfg);
  uasort($rows, static fn($a,$b) => ($b['kadam_clicks'] <=> $a['kadam_clicks']) ?: (($b['money'] ?? 0) <=> ($a['money'] ?? 0)));
  $kClicks = array_sum(array_column($rows, 'kadam_clicks'));
  $kSpend = array_sum(array_column($rows, 'kadam_spend'));
  $kViews = array_sum(array_column($rows, 'kadam_views'));
  $visitors = array_sum(array_column($rows, 'js_unique'));
  $jsMeta = ['status'=>'ok','fetched_at'=>gmdate(DATE_ATOM),'coverage'=>$clickMeta['coverage'] ?? null];
  $snapshot = BuyDataSnapshot::build($scope, $window,
    ['kadam'=>$kadamMeta,'mybid'=>$mybidMeta,'clicks'=>$clickMeta],
    ['kadam_clicks'=>$kClicks,'kadam_spend'=>$kSpend,'kadam_views'=>$kViews,
     'click_visitors'=>$visitors,'countries'=>array_values($rows)]);
  require_once __DIR__ . '/lib/BuyDecisionLedger.php';
  $decisions = [];
  foreach (array_values($rows) as $row) {
    $cc = strtoupper(trim((string)($row['cc'] ?? '')));
    if (!preg_match('/^[A-Z]{2}$/', $cc)) continue;
    $row['cc'] = $cc;
    if (is_numeric($cfgRow['max_bid_override'] ?? null) && ($row['recommendation_status'] ?? '') === 'shadow_candidate') {
      $sourcesComplete = true;
      foreach (['kadam','mybid','clicks'] as $sourceName) {
        $source = $snapshot['sources'][$sourceName] ?? [];
        if (($source['status'] ?? '') !== 'ok' || !isset($source['coverage']) || (float)$source['coverage'] < 1.0) {
          $sourcesComplete = false; break;
        }
      }
      $policy = BuyCampaignBidPolicy::decision((float)($row['suggested_bid'] ?? 0), $sourcesComplete, (float)$cfg['max_bid'],
        is_numeric($row['max_profitable_cpc'] ?? null) ? (float)$row['max_profitable_cpc'] : null);
      if (!$policy['eligible']) {
        $row['recommendation_status'] = 'hold';
        $row['hold_reason'] = $policy['reason'];
        $row['suggested_bid'] = null;
      }
    }
    $decisions[] = BuyDecisionLedger::buildDecision($snapshot, $row);
  }
  bc_out(['success'=>true,'scope'=>$scope,'window'=>$window,'snapshot'=>$snapshot,
          'from'=>$window['from'],'to'=>$to,'days'=>$days,'rows'=>array_values($rows),
          'decisions'=>$decisions,'visitors'=>$visitors,'cfg'=>$cfg,'csrf'=>csrf_token()]);
}

if ($action === 'test_on' || $action === 'test_off') {
  $hours = min(168, max(1, req_int('hours', 24)));
  $before = (new BuyControl($db, $token))->testRow($cid);
  $criteria = [];
  if ($action === 'test_on') {
    $criteria = [
      'max_spend' => max(0.01, (float)req_str('max_spend', '0.50')),
      'min_clicks' => max(1, req_int('min_clicks', 100)),
    ];
    $st = $db->prepare('INSERT INTO crm_buy_test_mode (campaign_id,domain_id,reason,criteria_json,expires_at,created_by)
                        VALUES (?,?,?,?,DATE_ADD(NOW(), INTERVAL ? HOUR),?)
                        ON DUPLICATE KEY UPDATE expires_at=VALUES(expires_at),criteria_json=VALUES(criteria_json),reason=VALUES(reason)');
    $reason = req_str('reason', 'тест из GEO');
    $who = 'crm:' . (string)($_SERVER['REMOTE_USER'] ?? 'basic-auth');
    $criteriaJson = json_encode($criteria, JSON_UNESCAPED_UNICODE);
    $st->bind_param('iissis', $cid, $did, $reason, $criteriaJson, $hours, $who);
  } else {
    $st = $db->prepare('DELETE FROM crm_buy_test_mode WHERE campaign_id=?');
    $st->bind_param('i', $cid);
  }
  $ok = $st->execute();
  bc_audit($db, $action, $did, $cid, (string)$cid, (array)$before,
           ['test_active' => $action === 'test_on', 'hours' => $hours, 'criteria' => $criteria], $ok, $st->error ?: null);
  bc_out(['success' => $ok, 'test_active' => $action === 'test_on',
          'error' => $ok ? null : $st->error]);
}

if ($action === 'bid_preview') {
  $preview = (new BuyControl($db, $token))->forecast($cid, $nations ?: [34]);
  bc_out(['success' => $preview['ok'],
          'preview' => $preview['json']['data'] ?? null,
          'error' => $preview['ok'] ? null : mb_substr($preview['raw'], 0, 220)]);
}

// ---- все ниже — WRITE с бэкапом и аудитом ----
if ($_SERVER['REQUEST_METHOD'] !== 'POST') bc_out(['success' => false, 'error' => 'POST required'], 405);

$nations = [];
foreach ((array)(req_str('countries', '') !== '' ? explode(',', req_str('countries', '')) : []) as $v) {
  if (preg_match('/^\d+$/', (string)$v)) $nations[] = (int)$v;
}
$zones = [];
foreach ((array)(req_str('zones', '') !== '' ? explode(',', req_str('zones', '')) : []) as $v) {
  if (preg_match('/^\d+$/', (string)$v)) $zones[] = (int)$v;
}
$bidRaw = req_str('bid', '');
$lead = 0.01;
foreach ((array)($camp['bids'] ?? []) as $b) { if (($b['leadCost'] ?? 0) > 0) { $lead = (float)$b['leadCost']; break; } }

if ($action === 'publisher_filter_save') {
  $numOrNull = static function ($v) {
    $s = trim((string)$v);
    return $s === '' ? null : (float)$s;
  };
  $minClicks = max(0, req_int('min_clicks', 0));
  $maxRoi = $numOrNull(req_str('max_roi_pct', ''));
  $minJs = $numOrNull(req_str('min_js_pct', ''));
  $minW10 = $numOrNull(req_str('min_watch10', ''));
  $minVU = $numOrNull(req_str('min_views_user', ''));
  $maxVU = $numOrNull(req_str('max_views_user', ''));
  if ($minVU !== null && $maxVU !== null && $minVU > $maxVU)
    bc_out(['success'=>false,'error'=>'минимум views/user выше максимума'],400);
  $bl = req_int('blacklist_only', 0) === 1 ? 1 : 0;
  $hide = req_int('hide_failing', 0) === 1 ? 1 : 0;
  $st = $db->prepare('INSERT INTO crm_publisher_filter
      (domain_id,min_clicks,max_roi_pct,min_js_pct,min_watch10,min_views_user,max_views_user,blacklist_only,hide_failing,updated_by)
      VALUES (?,?,?,?,?,?,?,?,?,?)
      ON DUPLICATE KEY UPDATE min_clicks=VALUES(min_clicks),max_roi_pct=VALUES(max_roi_pct),
        min_js_pct=VALUES(min_js_pct),min_watch10=VALUES(min_watch10),min_views_user=VALUES(min_views_user),
        max_views_user=VALUES(max_views_user),blacklist_only=VALUES(blacklist_only),hide_failing=VALUES(hide_failing),
        updated_at=NOW(),updated_by=VALUES(updated_by)');
  if (!$st) bc_out(['success'=>false,'error'=>'prepare failed'],500);
  $who = 'crm:' . (string)($_SERVER['REMOTE_USER'] ?? 'basic-auth');
  $mr = $maxRoi === null ? null : (string)$maxRoi;
  $mj = $minJs === null ? null : (string)$minJs;
  $mw = $minW10 === null ? null : (string)$minW10;
  $mv = $minVU === null ? null : (string)$minVU;
  $mxv = $maxVU === null ? null : (string)$maxVU;
  $st->bind_param('iisssssiis', $did, $minClicks, $mr, $mj, $mw, $mv, $mxv, $bl, $hide, $who);
  $ok = $st->execute();
  bc_audit($db, 'publisher_filter_save', $did, $did, (string)$did, [],
    ['min_clicks'=>$minClicks,'max_roi_pct'=>$maxRoi,'min_js_pct'=>$minJs,
     'min_watch10'=>$minW10,'min_views_user'=>$minVU,'max_views_user'=>$maxVU,'blacklist_only'=>$bl,'hide_failing'=>$hide], $ok);
  bc_out(['success'=>$ok, 'error'=>$ok?null:$st->error]);
}

if ($action === 'save_algorithm') {
  $targetCid = req_int('campaign_id', $cid);
  try { $targetScope = bc_campaign_context($db, $did, $targetCid)['scope']; }
  catch (InvalidArgumentException $e) { bc_out(['success'=>false,'error'=>'РК не принадлежит выбранному live-домену/реестру'],400); }
  $targetCid = (int)$targetScope['campaign_id'];
  $targetDid = (int)$targetScope['domain_id'];
  $vals = [
    'min_spend' => req_str('min_spend', '0.20'), 'max_loss_pct' => req_str('max_loss_pct', '0'),
    'max_loss_usd' => req_str('max_loss_usd', ''), 'max_bid_override' => req_str('max_bid_override', ''),
    'top_countries_limit' => req_int('top_countries_limit', 10),
    'coef_cpc' => req_str('coef_cpc', '0.5'), 'coef_epm' => req_str('coef_epm', '1'),
    'max_ads_per_user' => req_int('max_ads_per_user', 20), 'retest_enabled' => req_int('retest_enabled', 1),
  ];
  $ok = bc_save_algorithm($db, $targetCid, $targetDid, $vals);
  bc_audit($db, 'save_algorithm', $targetDid, $targetCid, (string)$targetCid, [], $vals, $ok);
  bc_out(['success'=>$ok, 'error'=>$ok?null:'не удалось сохранить настройки']);
}

if ($action === 'apply_manual_bids') {
  $targetCid = req_int('campaign_id', 0);
  $geosIn = json_decode(req_str('geos', ''), true);
  if ($targetCid <= 0 || !is_array($geosIn) || !$geosIn) bc_out(['success'=>false,'error'=>'нужна РК и список гео'],400);
  $registry = []; $target = null;
  $q = $db->query("SELECT d.id did, d.domain, c.campaign_id cid FROM crm_domains d
                   JOIN crm_buy_campaigns c ON c.domain_id=d.id AND c.is_enabled=1
                   WHERE d.status='live'");
  while ($q && ($x = $q->fetch_assoc())) {
    $registry[] = ['domain_id'=>(int)$x['did'], 'campaign_id'=>(int)$x['cid']];
    if ((int)$x['cid'] === $targetCid) $target = $x;
  }
  try {
    $targetScope = BuyDataSnapshot::resolveCampaignScope($did, $targetCid, $registry);
  } catch (InvalidArgumentException $e) {
    bc_out(['success'=>false,'error'=>'РК не принадлежит выбранному live-домену/реестру'],400);
  }
  if (!$target) bc_out(['success'=>false,'error'=>'РК не найдена в live-реестре'],404);
  $targetDid = (int)$targetScope['domain_id'];
  $tok = bc_token($db, $targetCid);
  $camp = bc_campaign($tok, $targetCid);
  $lead = 0.01;
  foreach ((array)($camp['bids'] ?? []) as $b) if (($b['leadCost'] ?? 0)>0) { $lead=(float)$b['leadCost']; break; }

  $pilotMax = bc_pilot_bid_cap($db, $tok, $targetCid);
  $maxBid = $pilotMax ?? bc_max_bid($db, $tok, $targetCid);
  if ($pilotMax !== null) {
    foreach ($geosIn as $g) {
      if (!is_array($g)) bc_out(['success'=>false,'error'=>'некорректная страна/CPC'],400);
      $rawCpc = $g['cpc'] ?? null;
      if (!is_numeric($rawCpc)) bc_out(['success'=>false,'error'=>'CPC должен быть числом'],400);
      $rawCpc = (float)$rawCpc;
      if ($rawCpc === 0.0) continue;
      if (!BuyCampaignBidPolicy::isAllowed($rawCpc, 0.0001, $pilotMax))
        bc_out(['success'=>false,'error'=>'CPC вне разрешённого пилотного коридора'],400);
    }
  }
  $manual = BuySuggest::manualBidGroups($geosIn, $maxBid);
  if (!$manual['groups']) bc_out(['success'=>false,'error'=>'нет CPC > 0 — ничего не сохранено','skipped'=>$manual['skipped']],400);

  $ccs = [];
  foreach ($manual['groups'] as $kids) foreach ($kids as $cc) $ccs[$cc] = true;
  $in = implode(',', array_map(static function($c) use ($db){ return "'" . $db->real_escape_string($c) . "'"; }, array_keys($ccs)));
  $ccToId = [];
  $q = $db->query("SELECT kadam_id, cc FROM fapacrm.kadam_geolist WHERE cc IN ($in) AND kadam_id>0");
  while ($q && ($x = $q->fetch_assoc())) $ccToId[strtoupper((string)$x['cc'])] = (int)$x['kadam_id'];
  $unknown = [];
  $newBids = [];
  foreach ($manual['groups'] as $bidVal => $ccList) {
    $ids = [];
    foreach ($ccList as $cc) {
      if (!isset($ccToId[$cc])) { $unknown[] = $cc; continue; }
      $ids[] = $ccToId[$cc];
    }
    if ($ids) $newBids[] = ['bid'=>(float)$bidVal,'leadCost'=>$lead,'countries'=>array_values(array_unique($ids))];
  }
  if (!$newBids) bc_out(['success'=>false,'error'=>'ни одного гео с kadam_id','unknown'=>$unknown],400);

  $bak = bc_backup($targetCid, $camp);
  $res = bc_full_update($tok, $targetCid, $camp, $newBids);
  bc_audit($db, 'apply_manual_bids', $targetDid, $targetCid, implode(',', array_keys($ccs)),
    ['bids'=>$camp['bids'] ?? []], ['bids'=>$newBids,'backup'=>$bak,'skipped'=>$manual['skipped']],
    $res['ok'], $res['msg'] ?? null);
  bc_out(['success'=>$res['ok'], 'domain'=>(string)$target['domain'], 'campaign_id'=>$targetCid,
          'geos'=>count($newBids), 'skipped'=>$manual['skipped'], 'unknown'=>$unknown,
          'backup'=>$bak, 'status'=>$res['status']??null,
          'error'=>$res['ok']?null:($res['msg']??null)], $res['ok']?200:422);
}

if ($action === 'apply_bids') {
  $bidsIn = json_decode(req_str('bids', ''), true);
  if (!is_array($bidsIn) || !$bidsIn) bc_out(['success'=>false,'error'=>'пустой список ставок'],400);
  $lead = 0.01;
  foreach ((array)($camp['bids'] ?? []) as $b) if (($b['leadCost'] ?? 0)>0) { $lead=(float)$b['leadCost']; break; }
  $byKid=[]; $pilotMax=bc_pilot_bid_cap($db,$token,$cid);
  foreach ($bidsIn as $b) {
    $kid=(int)($b['kid'] ?? 0); $bid=(float)($b['bid'] ?? 0);
    if ($kid<=0 || $bid < 0.0001 || $bid > 0.0215) bc_out(['success'=>false,'error'=>'некорректная ставка/страна'],400);
    if ($pilotMax !== null && !BuyCampaignBidPolicy::isAllowed($bid,0.0001,$pilotMax))
      bc_out(['success'=>false,'error'=>'CPC вне разрешённого пилотного коридора'],400);
    $byKid[$kid]=$bid;
  }
  $newBids=[]; $seen=[];
  foreach ((array)($camp['bids'] ?? []) as $b) {
    $keep=[]; $pickByBid=[];
    foreach ((array)($b['countries'] ?? []) as $kid0) {
      $kid0=(int)$kid0; $seen[$kid0]=true;
      if (isset($byKid[$kid0])) $pickByBid[(string)$byKid[$kid0]][] = $kid0;
      else $keep[]=$kid0;
    }
    if ($keep) $newBids[]=['bid'=>(float)($b['bid'] ?? 0),'leadCost'=>(float)($b['leadCost'] ?? $lead),'countries'=>$keep];
    foreach ($pickByBid as $bidVal=>$kids)
      $newBids[]=['bid'=>(float)$bidVal,'leadCost'=>(float)($b['leadCost'] ?? $lead),'countries'=>array_values($kids)];
  }
  $extra=[];
  foreach ($byKid as $kid=>$bid) if (!isset($seen[$kid])) $extra[(string)$bid][] = $kid;
  foreach ($extra as $bidVal=>$kids)
    $newBids[]=['bid'=>(float)$bidVal,'leadCost'=>$lead,'countries'=>array_values($kids)];
  if (!$newBids) bc_out(['success'=>false,'error'=>'не удалось собрать bids'],400);

  $bak = bc_backup($cid, $camp);
  $res = bc_full_update($token, $cid, $camp, $newBids);
  bc_audit($db, 'apply_bids', $did, $cid, implode(',', array_keys($byKid)),
    ['bids'=>$camp['bids'] ?? []], ['bids'=>$newBids,'backup'=>$bak],
    $res['ok'], $res['msg'] ?? null);
  bc_out(['success'=>$res['ok'],'error'=>$res['ok']?null:($res['msg']??null),
          'backup'=>$bak,'status'=>$res['status']??null,'readback'=>$res['readback']??null],
          $res['ok']?200:422);
}

if ($action === 'set_bid' || $action === 'only_us' || $action === 'disable_countries') {
  if ($action === 'only_us') $nations = [34]; // US из fapacrm.kadam_geolist
  if (!$nations) bc_out(['success' => false, 'error' => 'не выбраны страны'], 400);
  $newBid = $action === 'only_us' ? 0.0001 : (float)$bidRaw;
  if ($action !== 'disable_countries' && ($newBid < 0.0001 || $newBid > 1)) bc_out(['success' => false, 'error' => 'ставка вне диапазона 0.0001..1'], 400);
  $pilotMax = bc_pilot_bid_cap($db, $token, $cid);
  if ($action !== 'disable_countries' && $pilotMax !== null && !BuyCampaignBidPolicy::isAllowed($newBid, 0.0001, $pilotMax))
    bc_out(['success'=>false,'error'=>'CPC вне разрешённого пилотного коридора'],400);
  $bids = [];
  if ($action === 'only_us') {
    // Полная замена: только US по минимальной ставке, без старых групп $0.00004.
    $bids = [['bid' => 0.0001, 'leadCost' => $lead, 'countries' => [34]]];
  } else {
    foreach ((array)($camp['bids'] ?? []) as $b) {
      $cs = [];
      foreach ((array)($b['countries'] ?? []) as $kid) if (!in_array((int)$kid, $nations, true)) $cs[] = (int)$kid;
      if ($cs) $bids[] = ['bid' => (float)($b['bid'] ?? 0), 'leadCost' => (float)($b['leadCost'] ?? $lead), 'countries' => $cs];
    }
    if ($action !== 'disable_countries') {
      $bids[] = ['bid' => $newBid, 'leadCost' => $lead, 'countries' => $nations];
    }
  }
  if (!$bids) bc_out(['success' => false, 'error' => 'нельзя убрать все страны сразу'], 400);
  $bak = bc_backup($cid, $camp);
  // PUT /bid делает MERGE и оставляет старую группу — всегда полная замена.
  $res = bc_full_update($token, $cid, $camp, $bids);
  bc_log(sprintf('%s domain=%s cid=%d action=%s countries=%s bid=%s backup=%s result=%s',
    $res['ok'] ? 'WRITE' : 'FAIL', $domain['domain'], $cid, $action, implode(',', $nations),
    $action === 'disable_countries' ? '-' : (string)$newBid, $bak, mb_substr($res['msg'], 0, 160)));
  bc_audit($db, $action, $did, $cid, implode(',', $nations), [],
           ['countries' => $nations, 'bid' => $newBid, 'backup' => $bak], $res['ok'], $res['msg'] ?? null);
  bc_out(['success' => $res['ok'], 'error' => $res['ok'] ? null : $res['msg'], 'backup' => $bak, 'readback' => $res['readback']], $res['ok'] ? 200 : 422);
}

if ($action === 'site_block' || $action === 'site_unblock') {
  if (!$zones) bc_out(['success' => false, 'error' => 'не выбраны зоны'], 400);
  $path = $action === 'site_block' ? '/stats/sites/block' : '/stats/sites/unblock';
  $r = bc_req('POST', $path, $token, ['campaignIds' => [$cid], 'zones' => $zones]);
  $ok = !empty($r['json']['success']);
  $confirmed = 0;
  if ($ok) {
    for ($page = 1; $page <= 20; $page++) {
      $chk = bc_req('POST', '/stats/sites', $token, [
        'page' => $page, 'perPage' => 100,
        'filters' => ['campaignIds' => [$cid], 'view' => 'blacklist'],
      ]);
      $rows = (array)($chk['json']['data']['rows'] ?? []);
      foreach ($rows as $row) if (in_array((string)($row['macrosId'] ?? ''), array_map('strval', $zones), true)) {
        if (($action === 'site_block') === !empty($row['isInBlackList'])) $confirmed++;
      }
      if (!$rows) break;
    }
  }
  bc_log(sprintf('%s domain=%s cid=%d action=%s zones=%d readback=%d',
    $ok && $confirmed === count($zones) ? 'WRITE' : 'FAIL', $domain['domain'], $cid, $action, count($zones), $confirmed));
  bc_audit($db, $action, $did, $cid, implode(',', $zones), [],
           ['zones' => $zones, 'confirmed' => $confirmed], $ok && $confirmed === count($zones));
  bc_out(['success' => $ok, 'error' => $ok ? null : mb_substr($r['raw'], 0, 220), 'confirmed' => $confirmed], $ok ? 200 : 422);
}

if ($action === 'site_bid') {
  if (!$zones || $bidRaw === '') bc_out(['success' => false, 'error' => 'нужны zones и bid'], 400);
  $siteBid = (float)$bidRaw;
  $pilotMax = bc_pilot_bid_cap($db, $token, $cid);
  if ($pilotMax !== null && !BuyCampaignBidPolicy::isAllowed($siteBid, 0.0001, $pilotMax))
    bc_out(['success'=>false,'error'=>'CPC вне разрешённого пилотного коридора'],400);
  $r = bc_req('PUT', '/stats/sites/bids', $token, [
    'campaignIds' => [$cid], 'bids' => [['zones' => $zones, 'bid' => (string)$bidRaw]],
  ]);
  $ok = !empty($r['json']['success']);
  bc_log(sprintf('%s domain=%s cid=%d action=site_bid zones=%d bid=%s', $ok ? 'WRITE' : 'FAIL', $domain['domain'], $cid, count($zones), $bidRaw));
  bc_audit($db, $action, $did, $cid, implode(',', $zones), [], ['zones' => $zones, 'bid' => $bidRaw], $ok);
  bc_out(['success' => $ok, 'error' => $ok ? null : mb_substr($r['raw'], 0, 220)], $ok ? 200 : 422);
}

if ($action === 'campaign_pause' || $action === 'campaign_activate') {
  $path = $action === 'campaign_pause' ? '/campaigns/pause' : '/campaigns/activate';
  $r = bc_req('POST', $path, $token, ['campaignIds' => [$cid]]);
  sleep(2);
  $rb = bc_campaign($token, $cid);
  bc_log(sprintf('WRITE domain=%s cid=%d action=%s status_after=%s', $domain['domain'], $cid, $action, $rb['status'] ?? '?'));
  bc_audit($db, $action, $did, $cid, (string)$cid, ['status' => $camp['status'] ?? null],
           ['status' => $rb['status'] ?? null], !empty($r['json']['success']));
  bc_out(['success' => !empty($r['json']['success']), 'status' => (int)($rb['status'] ?? -1), 'error' => empty($r['json']['success']) ? mb_substr($r['raw'], 0, 220) : null]);
}

bc_out(['success' => false, 'error' => 'unknown action: ' . $action], 400);
