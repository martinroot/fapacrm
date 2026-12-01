<?php
declare(strict_types=1);
/** api_buy_console.php — JSON-бэкенд единой страницы закупа (Kadam v1 + CRM). */
require_once __DIR__ . '/config.php';
require_once __DIR__ . '/lib/BuyControl.php';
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
function bc_domain(mysqli $db, int $did): array {
  $q = $db->query('SELECT d.id, d.domain, c.campaign_id FROM crm_domains d '
                . 'JOIN crm_buy_campaigns c ON c.domain_id=d.id AND c.is_enabled=1 '
                . 'WHERE d.id=' . (int)$did . ' LIMIT 1');
  if (!$q || !($x = $q->fetch_assoc())) bc_out(['success' => false, 'error' => 'домен/РК не найдены'], 404);
  return ['id' => (int)$x['id'], 'domain' => (string)$x['domain'], 'cid' => (int)$x['campaign_id']];
}
function cc_map(mysqli $db): array {
  $m = [];
  $q = $db->query("SELECT kadam_id, cc, title FROM fapacrm.kadam_geolist WHERE kadam_id>0 AND cc<>''");
  if ($q) while ($x = $q->fetch_assoc()) $m[(int)$x['kadam_id']] = ['cc' => (string)$x['cc'], 'title' => (string)$x['title']];
  return $m;
}
function bc_countries(string $token, int $cid, array $ccMap, array $camp): array {
  $day = gmdate('Y-m-d');
  $r = bc_req('POST', '/stats/extended', $token, [
    'campaignIds' => [$cid], 'perPage' => 500, 'pathIds' => [130],
    'filters' => ['dateFrom' => $day, 'dateTo' => $day, 'timezone' => 0],
  ]);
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
// list/log работают без domain_id — не требуем здесь конкретный домен.
if (!in_array($action, ['list', 'log'], true)) {
  $domain = bc_domain($db, $did);
  $cid = $domain['cid'];
  $token = bc_token($db, $cid);
  $camp = bc_campaign($token, $cid);
}

if ($action === 'status') {
  $cc = cc_map($db);
  $rev = 0.0;
  $q = $db->query("SELECT ROUND(SUM(amount),6) FROM crm_finance_daily WHERE domain_id=" . $did . " AND kind='revenue' AND d=CURDATE()");
  if ($q && ($x = $q->fetch_row())) $rev = (float)$x[0];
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
    'countries' => bc_countries($token, $cid, $cc, $camp),
    'sites' => bc_sites($token, $cid),
    'guard' => $state,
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

if ($action === 'test_on' || $action === 'test_off') {
  $hours = min(168, max(1, req_int('hours', 24)));
  $before = $ctl = (new BuyControl($db, $token))->testRow($cid);
  if ($action === 'test_on') {
    $st = $db->prepare('INSERT INTO crm_buy_test_mode (campaign_id,domain_id,reason,expires_at,created_by)
                        VALUES (?,?,?,DATE_ADD(NOW(), INTERVAL ? HOUR),?)
                        ON DUPLICATE KEY UPDATE expires_at=VALUES(expires_at),reason=VALUES(reason)');
    $reason = req_str('reason', 'ручной тест из finance');
    $who = 'crm:' . (string)($_SERVER['REMOTE_USER'] ?? 'basic-auth');
    $st->bind_param('iisis', $cid, $did, $reason, $hours, $who);
  } else {
    $st = $db->prepare('DELETE FROM crm_buy_test_mode WHERE campaign_id=?');
    $st->bind_param('i', $cid);
  }
  $ok = $st->execute();
  bc_audit($db, $action, $did, $cid, (string)$cid, (array)$before,
           ['test_active' => $action === 'test_on', 'hours' => $hours], $ok, $st->error ?: null);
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

if ($action === 'set_bid' || $action === 'only_us' || $action === 'disable_countries') {
  if ($action === 'only_us') $nations = [34]; // US из fapacrm.kadam_geolist
  if (!$nations) bc_out(['success' => false, 'error' => 'не выбраны страны'], 400);
  $newBid = $action === 'only_us' ? 0.0001 : (float)$bidRaw;
  if ($action !== 'disable_countries' && ($newBid < 0.0001 || $newBid > 1)) bc_out(['success' => false, 'error' => 'ставка вне диапазона 0.0001..1'], 400);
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
  if ($action === 'only_us' || $action === 'disable_countries') {
    $res = bc_full_update($token, $cid, $camp, $bids);   // MERGE не умеет удалять страны
  } else {
    $res = bc_set_bids($token, $cid, $bids);             // точечная смена ставки — merge
  }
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
