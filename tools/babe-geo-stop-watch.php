<?php
declare(strict_types=1);
/** Minute watch: stop geo in Kadam when today clicks > 50 and profit < 0. Dry-run by default. */
require_once __DIR__ . '/../config.php';
$mybid = __DIR__ . '/../site-tools/MyBidMcpSite.php';
if (!file_exists($mybid)) $mybid = __DIR__ . '/../../site-tools/MyBidMcpSite.php';
require_once $mybid;
$geoControl = __DIR__ . '/../site-tools/kadam-geo-control.php';
if (!file_exists($geoControl)) $geoControl = __DIR__ . '/kadam-geo-control.php';
require_once $geoControl;
$bidPayload = __DIR__ . '/../site-tools/kadam-bid-payload.php';
if (!file_exists($bidPayload)) $bidPayload = __DIR__ . '/kadam-bid-payload.php';
require_once $bidPayload;

const BSW_API = 'https://partners.kadam.net/api/v1';

function bsw_apply(): bool
{
  $args = $_SERVER['argv'] ?? $GLOBALS['argv'] ?? [];
  return in_array('--apply', $args, true);
}
function bsw_should_stop(int $clicks, float $spend, float $revenue): bool
{
  return $clicks > 50 && ($revenue - $spend) < 0;
}
function bsw_http(string $path, string $method, ?array $body, string $token): array
{
  $h = ['Authorization: Bearer ' . $token, 'Content-Type: application/json', 'Accept: application/json', 'User-Agent: curl/8.5.0'];
  $ch = curl_init(BSW_API . $path);
  $opt = [CURLOPT_CUSTOMREQUEST=>$method, CURLOPT_RETURNTRANSFER=>true, CURLOPT_TIMEOUT=>60,
          CURLOPT_CONNECTTIMEOUT=>10, CURLOPT_HTTPHEADER=>$h, CURLOPT_ENCODING=>''];
  if ($body !== null) $opt[CURLOPT_POSTFIELDS] = json_encode($body, JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES);
  curl_setopt_array($ch, $opt);
  $raw = curl_exec($ch); $http = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE); curl_close($ch);
  return ['http'=>$http, 'raw'=>$raw === false ? '' : (string)$raw, 'json'=>json_decode((string)$raw, true)];
}
function bsw_log(mysqli $db, string $summary, bool $ok): void
{
  $detail = kgc_log_detail($summary);
  $st = $db->prepare("INSERT INTO site_buy_log(created_at,actor,action,algorithm,source_status,countries,detail,ok,error) VALUES(NOW(6),'cron','geo_stop','geo_stop_watch_v1',JSON_OBJECT('kadam','ok'),0,?,?,NULL)");
  $okInt = $ok ? 1 : 0;
  $st->bind_param('si', $detail, $okInt); $st->execute(); $st->close();
}

$db = db_connect();
$db->set_charset('utf8mb4');
$apply = bsw_apply();
$day = gmdate('Y-m-d', time() + 3 * 3600);
$campaignId = 948645; $tagId = 451024;
$q = $db->query("SELECT setting_key,setting_value FROM site_buy_settings WHERE setting_key IN ('kadam_campaign_id','mybid_tag_id')");
if ($q) while ($r = $q->fetch_assoc()) {
  if ($r['setting_key'] === 'kadam_campaign_id') $campaignId = (int)$r['setting_value'];
  if ($r['setting_key'] === 'mybid_tag_id') $tagId = (int)$r['setting_value'];
}
$bearerQ = $db->query('SELECT bearer FROM fapacrm.v_babe_kadam_bearer LIMIT 1');
$bearerRow = $bearerQ ? $bearerQ->fetch_assoc() : null;
$token = trim((string)($bearerRow['bearer'] ?? ''));
if ($token === '') { echo json_encode(['ok'=>false,'error'=>'bearer_missing']); exit(1); }

$name2rid = []; $rid2cc = [];
$q = $db->query('SELECT kadam_id,cc,title FROM fapacrm.v_babe_kadam_geolist');
if ($q) while ($r = $q->fetch_assoc()) {
  $rid = (int)$r['kadam_id']; $cc = strtoupper(trim((string)$r['cc']));
  if ($rid <= 0 || $cc === '') continue;
  $rid2cc[$rid] = $cc; $name2rid[strtolower(trim((string)$r['title']))] = $rid;
}
$spendByCc = [];
$extResp = bsw_http('/stats/extended/bids?campaignIds%5B%5D=' . $campaignId . '&perPage=500', 'GET', null, $token);
if ($extResp['http'] !== 200 || empty($extResp['json']['success'])) {
  echo json_encode(['ok'=>false,'error'=>'extended_read_failed','http'=>$extResp['http']]); exit(1);
}
$activeRids = b2_extended_active((array)(($extResp['json']['data']['bids'] ?? [])), $campaignId);

// run under flock from cron; this process performs at most one write batch per tick.
$report = bsw_http('/custom-reports/data', 'POST', ['page'=>1,'perPage'=>500,'groups'=>['traffic_region'],'metrics'=>['traffic_clicks','finance_moneyOut'],
  'filters'=>['dateFrom'=>$day,'dateTo'=>$day,'timezone'=>3,'filters'=>[['id'=>'advertiser_campaign','type'=>'list','include'=>[$campaignId]]]],
  'sort'=>['finance_moneyOut'=>'desc']], $token);
if ($report['http'] !== 200 || empty($report['json']['success'])) {
  echo json_encode(['ok'=>false,'error'=>'kadam_report_failed','http'=>$report['http']]); exit(1);
}
foreach ((array)($report['json']['data']['rows'] ?? []) as $row) {
  if (!is_array($row)) continue;
  $name = strtolower(trim((string)($row['traffic_region']['value'] ?? '')));
  $rid = (int)($name2rid[$name] ?? 0); $cc = (string)($rid2cc[$rid] ?? '');
  if ($cc === '') continue;
  if (!isset($spendByCc[$cc])) $spendByCc[$cc] = ['clicks'=>0,'spend'=>0.0];
  $spendByCc[$cc]['clicks'] += (int)($row['traffic_clicks']['value'] ?? 0);
  $spendByCc[$cc]['spend'] += (float)($row['finance_moneyOut']['value'] ?? 0);
}
$revByCc = [];
if (!MyBidMcpSite::available()) { echo json_encode(['ok'=>false,'error'=>'mybid_unavailable']); exit(1); }
try { $mb = MyBidMcpSite::range($tagId, $day, $day, ['country'], true); }
catch (Throwable $e) { echo json_encode(['ok'=>false,'error'=>'mybid_failed']); exit(1); }
if (!empty($mb['truncated'])) { echo json_encode(['ok'=>false,'error'=>'mybid_partial']); exit(1); }
foreach ((array)($mb['rows'] ?? []) as $r) {
  if (!is_array($r)) continue;
  $cc = strtoupper(trim((string)($r['country'] ?? '')));
  if ($cc === '' || strlen($cc) > 3) continue;
  $revByCc[$cc] = ($revByCc[$cc] ?? 0) + (float)($r['money'] ?? 0);
}

$targets = [];
$alreadyOff = 0;
$q = $db->query("SELECT cc,state,spend_limit FROM site_buy_geo_overrides WHERE state IN ('ON','LIMIT') ORDER BY cc");
if ($q) while ($r = $q->fetch_assoc()) {
  $cc = strtoupper(trim((string)$r['cc']));
  $m = $spendByCc[$cc] ?? ['clicks'=>0,'spend'=>0.0];
  $rev = (float)($revByCc[$cc] ?? 0);
  $rid = (int)array_search($cc, $rid2cc, true);
  $active = $rid > 0 && isset($activeRids[$rid]);
  $decision = kgc_decide((string)$r['state'], $active, (int)$m['clicks'], (float)$m['spend'], $rev,
    ($r['spend_limit'] === null ? null : (float)$r['spend_limit']));
  if (!$active) { $alreadyOff++; continue; }
  if ($decision['status'] === 'OFF' && in_array($decision['reason'], ['negative','limit_negative'], true)) {
    $targets[] = ['cc'=>$cc, 'rid'=>$rid, 'clicks'=>(int)$m['clicks'], 'spend'=>(float)$m['spend'],
                  'revenue'=>$rev, 'reason'=>$decision['reason']];
  }
}
$summary = sprintf('day=%s checked=%d stop=%s already_off=%d', $day,
  $db->query('SELECT COUNT(*) c FROM site_buy_geo_overrides WHERE state IN (\'ON\',\'LIMIT\')')->fetch_assoc()['c'] ?? 0,
  $targets ? implode(',', array_column($targets, 'cc')) : 'none', $alreadyOff);
if (!$apply) { echo json_encode(['ok'=>true,'mode'=>'dry','stop'=>$targets,'summary'=>$summary], JSON_UNESCAPED_UNICODE); exit(0); }

$ok = true;
foreach ($targets as $t) {
  $rid = (int)($t['rid'] ?? 0);
  if ($rid <= 0) continue;
  $r = bsw_http('/stats/extended/bids', 'PUT', kgc_off_payload($campaignId, [$rid]), $token);
  if ($r['http'] < 200 || $r['http'] >= 300) { $ok = false; continue; }
  $st = $db->prepare("UPDATE site_buy_geo_overrides SET state='OFF' WHERE cc=?");
  $st->bind_param('s', $t['cc']); $st->execute(); $st->close();
}
bsw_log($db, $summary . ' apply=' . ($ok ? 'ok' : 'fail'), $ok);
echo json_encode(['ok'=>$ok,'mode'=>'apply','stop'=>$targets,'summary'=>$summary], JSON_UNESCAPED_UNICODE);
