<?php
declare(strict_types=1);
/** Site-owned buy automation v2: Kadam v1 cost + MyBid MCP revenue, settings and run log. */
require_once __DIR__ . '/../config.php';
require_once __DIR__ . '/../site-tools/kadam-write-lock.php';
require_once __DIR__ . '/../../site-tools/MyBidMcpSite.php';
require_once __DIR__ . '/../site-tools/kadam-bid-payload.php';
require_once __DIR__ . '/../site-tools/kadam-geo-control.php';
$roiColorPath = __DIR__ . '/roi-color.php';
if (!file_exists($roiColorPath)) $roiColorPath = __DIR__ . '/../../site-tools/roi-color.php';
require_once $roiColorPath;

const B2_ALGO = 'site_buy_v2_kadam_v1_mybid_mcp_v1';
const B2_KADAM = 'https://partners.kadam.net/api/v1';
const B2_SETTING_DEFAULTS = [
  'kadam_campaign_id' => 948645,
  'mybid_tag_id' => 451024,
  'freq' => 2.5,
  'bid_min' => 0.0001,
  'bid_max' => 0.0002,
  'bid_step' => 0.00001,
  'roi_target' => 100.0,
  'roi_stop' => -80.0,
  'min_spend_off' => 0.20,
  'safe_pad' => 0.90,
  'max_loss_usd' => 0.50,
  'window_days' => 14,
];

function b2_sql_val($v): string
{
  return $v === null ? 'NULL' : "'" . addslashes((string)$v) . "'";
}

function b2_settings(mysqli $db): array
{
  $out = B2_SETTING_DEFAULTS;
  $q = $db->query('SELECT setting_key,setting_value FROM site_buy_settings');
  if ($q) while ($r = $q->fetch_assoc()) {
    $k = (string)($r['setting_key'] ?? '');
    if (array_key_exists($k, $out)) $out[$k] = (string)($r['setting_value'] ?? $out[$k]);
  }
  return $out;
}

function b2_save_settings(mysqli $db, array $post): void
{
  foreach (array_keys(B2_SETTING_DEFAULTS) as $k) {
    if (!array_key_exists($k, $post)) continue;
    $v = trim((string)$post[$k]);
    if ($v === '') continue;
    if (!is_numeric($v)) throw new RuntimeException('Setting ' . $k . ' must be numeric');
    $st = $db->prepare('INSERT INTO site_buy_settings(setting_key,setting_value) VALUES(?,?) ON DUPLICATE KEY UPDATE setting_value=VALUES(setting_value)');
    $st->bind_param('ss', $k, $v);
    $st->execute();
    $st->close();
  }
}

function b2_geo_overrides(mysqli $db): array
{
  $out = [];
  $q = $db->query('SELECT cc,bid,spend_limit,state FROM site_buy_geo_overrides');
  if ($q) while ($r = $q->fetch_assoc()) {
    $cc = strtoupper(trim((string)($r['cc'] ?? '')));
    if ($cc === '') continue;
    $mode = strtoupper(trim((string)($r['state'] ?? 'OFF')));
    if (!in_array($mode, ['OFF','LIMIT','ON'], true)) $mode = 'OFF';
    $out[$cc] = [
      'bid' => $r['bid'] === null ? null : (float)$r['bid'],
      'spend_limit' => $r['spend_limit'] === null ? null : (float)$r['spend_limit'],
      'state' => $mode,
    ];
  }
  return $out;
}

function b2_save_geo_overrides(mysqli $db, array $post): int
{
  $bids = is_array($post['geo_bid'] ?? null) ? $post['geo_bid'] : [];
  $limits = is_array($post['geo_limit'] ?? null) ? $post['geo_limit'] : [];
  $states = is_array($post['geo_state'] ?? null) ? $post['geo_state'] : [];
  $keys = array_unique(array_merge(array_keys($bids), array_keys($limits), array_keys($states)));
  $saved = 0;
  foreach ($keys as $ccRaw) {
    $cc = strtoupper(trim((string)$ccRaw));
    if (!preg_match('/^[A-Z]{2}$/', $cc)) continue;
    $st = $db->prepare('SELECT bid,spend_limit,state FROM site_buy_geo_overrides WHERE cc=? LIMIT 1');
    $st->bind_param('s', $cc); $st->execute();
    $old = $st->get_result()->fetch_assoc(); $st->close();

    $bid = $old && $old['bid'] !== null ? (float)$old['bid'] : null;
    if (array_key_exists($ccRaw, $bids)) {
      $v = trim((string)$bids[$ccRaw]);
      if ($v === '') $bid = null;
      else {
        if (!is_numeric($v)) throw new RuntimeException('Bid для ' . $cc . ' должен быть числом');
        $bid = (float)$v;
        if ($bid <= 0 || $bid > 1) throw new RuntimeException('Bid для ' . $cc . ' вне диапазона');
      }
    }
    $limit = $old && $old['spend_limit'] !== null ? (float)$old['spend_limit'] : null;
    if (array_key_exists($ccRaw, $limits)) {
      $v = trim((string)$limits[$ccRaw]);
      if ($v === '') $limit = null;
      else {
        if (!is_numeric($v)) throw new RuntimeException('Лимит кликов для ' . $cc . ' должен быть числом');
        $limit = floor((float)$v);
        if ($limit < 0) throw new RuntimeException('Лимит кликов для ' . $cc . ' отрицательный');
      }
    }

    $state = $old ? strtoupper(trim((string)($old['state'] ?? 'OFF'))) : 'OFF';
    if (!in_array($state, ['OFF','LIMIT','ON'], true)) $state = 'OFF';
    if (array_key_exists($ccRaw, $states)) {
      $state = strtoupper(trim((string)$states[$ccRaw]));
      if (!in_array($state, ['OFF','LIMIT','ON'], true)) $state = 'OFF';
    }

    if ($bid === null && $limit === null && $state === 'OFF') {
      $st = $db->prepare('DELETE FROM site_buy_geo_overrides WHERE cc=?');
      $st->bind_param('s', $cc); $st->execute(); $st->close();
      continue;
    }
    $st = $db->prepare('INSERT INTO site_buy_geo_overrides(cc,bid,spend_limit,state) VALUES(?,?,?,?) ON DUPLICATE KEY UPDATE bid=VALUES(bid),spend_limit=VALUES(spend_limit),state=VALUES(state)');
    $st->bind_param('sdds', $cc, $bid, $limit, $state); $st->execute(); $st->close();
    $saved++;
  }
  return $saved;
}

function b2_log(mysqli $db, string $action, array $sourceStatus, array $detail, bool $ok, ?string $error, string $from, string $to): void
{
  $actor = (string)($_SERVER['PHP_AUTH_USER'] ?? 'admin');
  $algo = B2_ALGO;
  $json = json_encode($sourceStatus, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
  $det = kgc_log_detail((string)($detail['summary'] ?? $action), $detail);
  $fromVal = $from; $toVal = $to;
  $st = $db->prepare('INSERT INTO site_buy_log(created_at,actor,action,algorithm,window_from,window_to,source_status,countries,detail,ok,error) VALUES(NOW(6),?,?,?,?,?,?,?,?,?,?)');
  $countries = (int)($detail['countries'] ?? 0);
  $okInt = $ok ? 1 : 0;
  $st->bind_param('ssssssisis', $actor, $action, $algo, $fromVal, $toVal, $json, $countries, $det, $okInt, $error);
  $st->execute();
  $st->close();
}

function b2_http(string $url, string $method, ?array $body, ?string $token): array
{
  $h = ['Content-Type: application/json', 'Accept: application/json'];
  if ($token !== null) $h[] = 'Authorization: Bearer ' . $token;
  $ch = curl_init($url);
  $opt = [CURLOPT_CUSTOMREQUEST => $method, CURLOPT_RETURNTRANSFER => 1, CURLOPT_TIMEOUT => 12, CURLOPT_CONNECTTIMEOUT => 5, CURLOPT_HTTPHEADER => $h, CURLOPT_ENCODING => ''];
  if ($body !== null) $opt[CURLOPT_POSTFIELDS] = json_encode($body, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
  curl_setopt_array($ch, $opt);
  $raw = curl_exec($ch);
  $http = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
  curl_close($ch);
  return ['http' => $http, 'raw' => $raw === false ? '' : (string)$raw];
}

function b2_bearer(mysqli $db): string
{
  $q = $db->query('SELECT bearer FROM fapacrm.v_babe_kadam_bearer LIMIT 1');
  $r = $q ? $q->fetch_assoc() : null;
  return trim((string)($r['bearer'] ?? ''));
}

function b2_geo(mysqli $db): array
{
  $rid2cc = []; $cc2rid = [];
  $q = $db->query('SELECT kadam_id,cc FROM fapacrm.v_babe_kadam_geolist');
  if ($q) while ($r = $q->fetch_assoc()) {
    $rid = (int)($r['kadam_id'] ?? 0);
    $cc = strtoupper(trim((string)($r['cc'] ?? '')));
    if ($rid > 0 && $cc !== '') { $rid2cc[$rid] = $cc; $cc2rid[$cc] = $rid; }
  }
  return [$rid2cc, $cc2rid, array_values($cc2rid) === [] ? array_keys($cc2rid) : array_keys($cc2rid)];
}

function b2_kadam_today(mysqli $db, array $rid2cc, int $campaignId, string $day): array
{
  $token = b2_bearer($db);
  if ($token === '') return ['by' => [], 'status' => 'error', 'rows' => 0, 'error' => 'bearer_missing'];
  $body = ['page' => 1, 'perPage' => 500,
    'groups' => ['traffic_region'], 'metrics' => ['traffic_clicks', 'finance_moneyOut'],
    'filters' => ['dateFrom' => $day, 'dateTo' => $day, 'timezone' => 3,
      'filters' => [['id' => 'advertiser_campaign', 'type' => 'list', 'include' => [$campaignId]]]],
    'sort' => ['finance_moneyOut' => 'desc']];
  $r = b2_http(B2_KADAM . '/custom-reports/data', 'POST', $body, $token);
  $j = json_decode($r['raw'], true);
  if ($r['http'] !== 200 || !is_array($j) || empty($j['success'])) {
    return ['by' => [], 'status' => 'error', 'rows' => 0, 'error' => 'http_' . $r['http']];
  }
  $name2rid = [];
  $q = $db->query('SELECT kadam_id,title FROM fapacrm.v_babe_kadam_geolist');
  if ($q) while ($g = $q->fetch_assoc()) $name2rid[strtolower(trim((string)($g['title'] ?? '')))] = (int)($g['kadam_id'] ?? 0);
  $by = []; $rows = (array)($j['data']['rows'] ?? []);
  foreach ($rows as $row) {
    if (!is_array($row)) continue;
    $name = strtolower(trim((string)($row['traffic_region']['value'] ?? '')));
    $rid = (int)($name2rid[$name] ?? 0);
    $cc = (string)($rid2cc[$rid] ?? '');
    if ($cc === '') continue;
    if (!isset($by[$cc])) $by[$cc] = ['clicks' => 0, 'spend' => 0.0];
    $by[$cc]['clicks'] += (int)($row['traffic_clicks']['value'] ?? 0);
    $by[$cc]['spend'] += (float)($row['finance_moneyOut']['value'] ?? 0);
  }
  return ['by' => $by, 'status' => 'ok', 'rows' => count($rows)];
}

function b2_local_today(mysqli $db, int $campaignId, string $day): array
{
  $from = $day . ' 00:00:00';
  $to = gmdate('Y-m-d 00:00:00', strtotime($day . ' +1 day'));
  $sql = "SELECT UPPER(TRIM(country)) AS cc, COUNT(*) AS clicks,
                 SUM(COALESCE(cost,0)) AS spend, SUM(COALESCE(revenue,0)) AS rev
          FROM clicks
          WHERE ts >= ? AND ts < ? AND campaign_id=? AND COALESCE(country,'') <> ''
          GROUP BY UPPER(TRIM(country))";
  $st = $db->prepare($sql);
  if (!$st) return [];
  $cid = (string)$campaignId;
  $st->bind_param('sss', $from, $to, $cid); $st->execute();
  $res = $st->get_result(); $by = [];
  while ($r = $res->fetch_assoc()) {
    $cc = (string)($r['cc'] ?? '');
    if ($cc === '') continue;
    $by[$cc] = ['clicks'=>(int)($r['clicks'] ?? 0), 'spend'=>(float)($r['spend'] ?? 0)];
    $by[$cc]['rev'] = (float)($r['rev'] ?? 0);
  }
  $st->close();
  return $by;
}

function b2_extended_entries(mysqli $db, int $cid): array
{
  $token = b2_bearer($db);
  if ($token === '') return [];
  $r = b2_http(B2_KADAM . '/stats/extended/bids?campaignIds%5B%5D=' . $cid . '&perPage=500', 'GET', null, $token);
  $j = json_decode($r['raw'], true);
  if ($r['http'] !== 200 || !is_array($j) || empty($j['success'])) return [];
  return (array)(($j['data']['bids'] ?? [])[$cid] ?? []);
}

function b2_mybid_range(int $tagId, string $from, string $to, bool $fresh): array
{
  if (!MyBidMcpSite::available()) return ['by' => [], 'status' => 'error', 'rows' => 0, 'error' => 'token_missing'];
  try {
    $d = MyBidMcpSite::range($tagId, $from, $to, ['country'], $fresh);
  } catch (Throwable $e) {
    return ['by' => [], 'status' => 'error', 'rows' => 0, 'error' => substr($e->getMessage(), 0, 120)];
  }
  $by = [];
  foreach ((array)($d['rows'] ?? []) as $r) {
    if (!is_array($r)) continue;
    $cc = strtoupper(trim((string)($r['country'] ?? '')));
    if ($cc === '' || strlen($cc) > 3) continue;
    if (!isset($by[$cc])) $by[$cc] = ['rev' => 0.0, 'impr' => 0, 'clicks' => 0];
    $by[$cc]['rev'] += (float)($r['money'] ?? 0);
    $by[$cc]['impr'] += (int)($r['impressions'] ?? 0);
    $by[$cc]['clicks'] += (int)($r['clicks'] ?? 0);
  }
  return ['by' => $by, 'status' => !empty($d['truncated']) ? 'partial' : 'ok', 'rows' => count((array)($d['rows'] ?? [])),
          'fetched_at' => $d['fetched_at'] ?? null, 'cached' => !empty($d['cached'])];
}

function b2_algo(array $ctx, array $s, array $overrides = [], array $activeRids = []): array
{
  $kT = (array)($ctx['kadam']['today'] ?? []);
  $mT = (array)($ctx['mybid']['today'] ?? []);
  $m14 = (array)($ctx['mybid']['window'] ?? []);
  $freq = max(1.0, min(6.0, (float)($s['freq'] ?? 2.5)));
  $bidMin = (float)($s['bid_min'] ?? 0.0001);
  $bidMax = (float)($s['bid_max'] ?? 0.0002);
  $bidStep = max(0.000001, (float)($s['bid_step'] ?? 0.00001));
  $roiTarget = max(1.0, (float)($s['roi_target'] ?? 100));
  $roiStop = (float)($s['roi_stop'] ?? -80);
  $minSpend = (float)($s['min_spend_off'] ?? 0.2);
  $safePad = (float)($s['safe_pad'] ?? 0.9);
  $maxLoss = (float)($s['max_loss_usd'] ?? 0.5);
  $force = ((string)($_POST['force'] ?? '') === '1');
  $valueShare = 100.0 / (100.0 + $roiTarget);

  $ct = []; $rows = [];
  $ccs = array_unique(array_merge(array_keys($kT), array_keys($mT), array_keys($m14)));
  sort($ccs);
  foreach ($ccs as $cc) {
    $clicks = (int)($kT[$cc]['clicks'] ?? 0);
    $spend = (float)($kT[$cc]['spend'] ?? 0);
    $rev = (float)($mT[$cc]['rev'] ?? 0);
    $impr = (int)($mT[$cc]['impr'] ?? 0);
    $rev14 = (float)($m14[$cc]['rev'] ?? 0);
    $impr14 = (int)($m14[$cc]['impr'] ?? 0);
    $eCPM14 = $impr14 > 0 ? ($rev14 / $impr14 * 1000.0) : 0.0;
    $epu = $impr14 > 0 ? ($rev14 / $impr14 * $freq) : 0.0;
    $bid = $epu * $valueShare * $safePad;
    $bid = max($bidMin, min($bidMax, $bid));
    $bid = floor($bid / $bidStep + 1e-12) * $bidStep;
    $bid = (float)number_format($bid, 6, '.', '');
    $ov = $overrides[$cc] ?? [];
    // spend_limit is a click limit, not USD.
    $clickLimit = isset($ov['spend_limit']) ? (float)$ov['spend_limit'] : null;
    if (isset($ov['bid']) && $ov['bid'] !== null) {
      $bid = (float)number_format((float)$ov['bid'], 6, '.', '');
    }
    // Kadam often reports a $0.01 floor per country; show and rank profit by clicks * effective CPC.
    $spendCpc = $clicks * $bid;
    $roiKadam = $spend > 0 ? (($rev - $spend) / $spend * 100.0) : null;
    $roi = $spendCpc > 0 ? (($rev - $spendCpc) / $spendCpc * 100.0) : null;
    $mode = (string)($ov['state'] ?? 'OFF');
    $rid = (int)($ctx['geo']['cc_to_kadam_id'][$cc] ?? 0);
    $kadamActive = $rid > 0 && isset($activeRids[$rid]);
    $decision = kgc_decide($mode, $kadamActive, $clicks, $spend, $rev, $clickLimit);
    $status = $decision['status'];
    if ($status === 'ON' && $rid > 0) $ct[$rid] = ['bid' => $bid, 'leadCost' => 0.01];
    $rows[] = [
      'cc'=>$cc, 'clicks'=>$clicks, 'spend'=>$spend, 'spend_cpc'=>$spendCpc, 'rev'=>$rev,
      'impr'=>$impr, 'roi'=>$roi, 'roi_kadam'=>$roiKadam, 'rev14'=>$rev14, 'impr14'=>$impr14,
      'ecpm14'=>$eCPM14, 'epu'=>$epu, 'bid'=>$bid, 'limit'=>$clickLimit,
      'mode'=>kgc_mode($mode), 'effective_mode'=>$decision['effective_mode'], 'kadam_active'=>$kadamActive,
      'status'=>$status, 'reason'=>$decision['reason'],
    ];
  }
  usort($rows, fn($a, $b) => $b['clicks'] <=> $a['clicks']);
  return ['rows' => $rows, 'countryTarget' => $ct, 'freq' => $freq];
}

function b2_campaign_state(mysqli $db, int $campaignId): array
{
  $token = b2_bearer($db);
  if ($token === '') return ['ok' => false, 'error' => 'bearer_missing'];
  $r = b2_http(B2_KADAM . '/campaigns/' . $campaignId, 'GET', null, $token);
  $j = json_decode($r['raw'], true);
  if ($r['http'] !== 200 || !is_array($j) || empty($j['success'])) {
    return ['ok' => false, 'error' => 'get_failed_' . $r['http'], 'raw' => substr($r['raw'], 0, 200)];
  }
  $c = (array)($j['data'] ?? []);
  $bids = (array)($c['bids'] ?? []);
  $bid = 0.0;
  foreach ($bids as $grp) if (is_array($grp) && isset($grp['bid'])) { $bid = (float)$grp['bid']; break; }
  $status = (int)($c['status'] ?? -1);
  $class = in_array($status, [1, 10], true) ? 'active' : ($status === 0 ? 'paused' : 'other');
  return ['ok' => true, 'status' => $status, 'status_class' => $class, 'bid' => $bid, 'bids' => $bids];
}

function b2_country_targets(mysqli $db, int $campaignId): array
{
  $token = b2_bearer($db);
  if ($token === '') return [];
  $r = b2_http(B2_KADAM . '/campaigns/' . $campaignId, 'GET', null, $token);
  $j = json_decode($r['raw'], true);
  if ($r['http'] !== 200 || !is_array($j) || empty($j['success'])) return [];
  $out = [];
  foreach ((array)($j['data']['bids'] ?? []) as $grp) {
    if (!is_array($grp)) continue;
    foreach ((array)($grp['countries'] ?? []) as $rid) $out[(int)$rid] = (int)$rid;
  }
  ksort($out);
  return array_values($out);
}

function b2_save_country(mysqli $db, array $post): array
{
  $cc = strtoupper(trim((string)($post['geo_cc'] ?? '')));
  if (!preg_match('/^[A-Z]{2}$/', $cc)) throw new RuntimeException('Выберите страну');
  $state = strtoupper(trim((string)($post['geo_state'] ?? 'OFF')));
  if (!in_array($state, ['OFF','LIMIT','ON'], true)) $state = 'OFF';
  if ($state === 'OFF') {
    $st = $db->prepare('DELETE FROM site_buy_geo_overrides WHERE cc=?');
    $st->bind_param('s', $cc); $st->execute(); $st->close();
    return ['cc'=>$cc, 'state'=>'OFF'];
  }
  $bidRaw = trim((string)($post['geo_bid'] ?? ''));
  if (!is_numeric($bidRaw)) throw new RuntimeException('Bid должен быть числом');
  $bid = (float)$bidRaw;
  if ($bid <= 0 || $bid > 1) throw new RuntimeException('Bid вне диапазона');
  $limitRaw = trim((string)($post['geo_limit'] ?? ''));
  if ($limitRaw === '') $limit = null;
  else {
    if (!is_numeric($limitRaw)) throw new RuntimeException('Лимит кликов должен быть числом');
    $limit = floor((float)$limitRaw);
    if ($limit < 0) throw new RuntimeException('Лимит кликов отрицательный');
  }
  $st = $db->prepare('INSERT INTO site_buy_geo_overrides(cc,bid,spend_limit,state) VALUES(?,?,?,?) ON DUPLICATE KEY UPDATE bid=VALUES(bid),spend_limit=VALUES(spend_limit),state=VALUES(state),updated_at=NOW()');
  $st->bind_param('sdds', $cc, $bid, $limit, $state); $st->execute(); $st->close();
  return ['cc'=>$cc, 'state'=>$state, 'bid'=>$bid, 'limit'=>$limit];
}

$msg = ''; $err = ''; $rows = []; $dec = []; $source = []; $log = []; $geoLog = []; $lastGeoTick = null; $stale = true; $degraded = false;
try {
  $db = db_connect();
  $settings = b2_settings($db);
  $campaignId = (int)$settings['kadam_campaign_id'];
  $tagId = (int)$settings['mybid_tag_id'];
  $days = max(1, min(32, (int)$settings['window_days']));
  $to = gmdate('Y-m-d');
  $from = gmdate('Y-m-d', strtotime($to . ' -' . ($days - 1) . ' days'));

  [$rid2cc, $cc2rid, $allcc] = b2_geo($db);
  $state = b2_campaign_state($db, $campaignId);
  $overrides = b2_geo_overrides($db);
  $allRids = b2_country_targets($db, $campaignId);

  if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST' && ($_POST['action'] ?? '') === 'save_country') {
    $saved = b2_save_country($db, $_POST);
    $overrides = b2_geo_overrides($db);
    $msg = 'Страна ' . $saved['cc'] . ' → ' . $saved['state'] . ' сохранена.';
    b2_log($db, 'country_save', [], ['summary' => sprintf('cc=%s state=%s', $saved['cc'], $saved['state'])], true, null, $from, $to);
  }

  if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST' && ($_POST['action'] ?? '') === 'save_geo_overrides') {
    $saved = b2_save_geo_overrides($db, $_POST);
    $overrides = b2_geo_overrides($db);
    $msg = 'Лимиты и Bid по гео сохранены: ' . $saved . '.';
    b2_log($db, 'geo_overrides', [], ['saved' => $saved, 'cc' => array_keys($overrides)], true, null, $from, $to);
  }

  $fresh = false;
  $kadam = b2_kadam_today($db, $rid2cc, $campaignId, $to);
  $degraded = false;
  $kadamBy = (array)($kadam['by'] ?? []);
  $kadamSource = (string)($kadam['status'] ?? 'error');
  if ($kadamSource !== 'ok') {
    $degraded = true;
    $kadamSource = 'fallback_local';
    $kadamBy = b2_local_today($db, $campaignId, $to);
  }
  $mbToday = b2_mybid_range($tagId, $to, $to, $fresh);
  $mbWindow = b2_mybid_range($tagId, $from, $to, $fresh);
  $mbSource = (string)($mbToday['status'] ?? 'error');
  $mbTodayBy = (array)($mbToday['by'] ?? []);
  if ($mbSource !== 'ok') {
    $degraded = true;
    $mbSource = 'fallback_clicks';
    $mbTodayBy = [];
    foreach ($kadamBy as $cc => $v) {
      $mbTodayBy[$cc] = ['rev'=>(float)($v['rev'] ?? 0), 'impr'=>0, 'clicks'=>(int)($v['clicks'] ?? 0)];
    }
  }
  $source = ['kadam' => $kadamSource, 'mybid_today' => $mbSource, 'mybid_window' => $mbWindow['status']];
  $ctx = ['geo' => ['all_cc' => $allcc, 'cc_to_kadam_id' => $cc2rid], 'kadam' => ['today' => $kadamBy],
          'mybid' => ['today' => $mbTodayBy, 'window' => $mbWindow['by']]];
  $extEntries = b2_extended_entries($db, $campaignId);
  $activeRids = b2_extended_active([$campaignId => $extEntries], $campaignId);
  if (!$extEntries && $degraded) {
    foreach ($overrides as $cc => $ov) {
      if (!in_array((string)($ov['state'] ?? 'OFF'), ['ON','LIMIT'], true)) continue;
      $rid = (int)($cc2rid[strtoupper($cc)] ?? 0);
      if ($rid > 0) $activeRids[$rid] = true;
    }
  }
  $dec = b2_algo($ctx, $settings, $overrides, $activeRids);
  $rows = $dec['rows'];

  $activeCc = array_values(array_filter(array_map(
    fn($r) => ($r['status'] === 'ON' && ($r['mode'] ?? 'OFF') === 'ON') ? (string)$r['cc'] : null,
    $rows
  )));

  $q = $db->query("SELECT created_at,action,countries,ok,detail FROM site_buy_log WHERE action IN ('country_apply','country_save') ORDER BY id DESC LIMIT 5");
  if ($q) while ($r = $q->fetch_assoc()) $log[] = $r;

  $q = $db->query("SELECT created_at,ok,detail FROM site_buy_log WHERE action='geo_stop' ORDER BY id DESC LIMIT 5");
  if ($q) while ($r = $q->fetch_assoc()) $geoLog[] = $r;
  $lastGeoTick = $geoLog[0]['created_at'] ?? null;
  if ($lastGeoTick !== null) {
    $ts = strtotime((string)$lastGeoTick . ' UTC');
    $stale = $ts === false || (time() - $ts) > 180;
  }
} catch (Throwable $e) {
  $err = $e->getMessage();
}
?>
<div class="d-flex justify-content-between align-items-center mb-3">
  <h3 class="mb-0">🎯 Настройки закупа — сайт</h3>
  <a class="btn btn-sm btn-outline-secondary" href="menu.php?page=dashboard">← Назад</a>
</div>
<?php if ($msg !== ''): ?><div class="alert alert-success"><?=h($msg)?></div><?php endif; ?>
<?php if ($err !== ''): ?><div class="alert alert-danger"><?=h($err)?></div><?php endif; ?>
<?php if ($degraded): ?><div class="alert alert-warning" id="degraded-banner">Kadam API недоступен — показаны локальные данные из <code>clicks</code>. Статус гео — из базы сайта.</div><?php endif; ?>

<div class="card mb-3">
  <div class="card-header">Управление гео — новый принцип</div>
  <div class="card-body">
    <div class="small text-muted mb-2">
      В базе хранятся только включённые страны. Сейчас активны: <b><?=h($activeCc ? implode(', ', $activeCc) : 'нет')?></b>.
      Запрос для Kadam собирается как на странице <a href="menu.php?page=kadam_api_debug">Kadam API debug</a>:
      первый объект <code>bids</code> выключает все страны, второй ставит ставку активной.
    </div>
    <form method="post" class="row g-2 align-items-end mb-3" onsubmit="return confirm('Сохранить страну в базе?');">
      <input type="hidden" name="action" value="save_country">
      <div class="col-md-4">
        <label class="form-label small mb-0">Страна</label>
        <select class="form-select form-select-sm" name="geo_cc" id="geo_cc" onchange="b2FillGeo(this.value)">
          <?php foreach ($allcc as $cc): ?>
            <option value="<?=h((string)$cc)?>" <?=((string)$cc === 'SA' ? 'selected' : '')?>><?=h((string)$cc)?></option>
          <?php endforeach; ?>
        </select>
      </div>
      <div class="col-md-2">
        <label class="form-label small mb-0">Статус</label>
        <select class="form-select form-select-sm" name="geo_state" id="geo_state">
          <option value="ON">ON</option>
          <option value="OFF" selected>OFF</option>
        </select>
      </div>
      <div class="col-md-3">
        <label class="form-label small mb-0">Bid</label>
        <input class="form-control form-control-sm" type="number" step="0.000001" min="0.000001" max="1" name="geo_bid" id="geo_bid" value="0.000100">
      </div>
      <div class="col-md-3">
        <label class="form-label small mb-0">Лимит $</label>
        <input class="form-control form-control-sm" type="number" step="0.01" min="0" name="geo_limit" id="geo_limit" placeholder="∞">
      </div>
      <div class="col-12"><button class="btn btn-sm btn-primary" type="submit">Сохранить страну</button></div>
    </form>
      <div class="small text-muted">Kadam API write отключён. Изменения ставок и гео только через <a href="menu.php?page=kadam_api_debug">Kadam API debug</a>.</div>
    <script>
      var b2GeoMap = <?=json_encode($overrides, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)?>;
      function b2FillGeo(cc) {
        var o = b2GeoMap[cc] || null;
        document.getElementById('geo_state').value = o ? 'ON' : 'OFF';
        document.getElementById('geo_bid').value = o && o.bid ? Number(o.bid).toFixed(6) : '0.000100';
        document.getElementById('geo_limit').value = o && o.spend_limit ? Number(o.spend_limit).toFixed(2) : '';
      }
      b2FillGeo(document.getElementById('geo_cc').value);
    </script>
  </div>
</div>

<div class="card mb-3">
  <div class="card-body">
    <div class="small">Источники: Kadam <b><?=h((string)($source['kadam'] ?? 'n/a'))?></b>
      | MyBid today <b><?=h((string)($source['mybid_today'] ?? 'n/a'))?></b>
    </div>
    <div class="small text-muted">День: <?=h((string)($to ?? ''))?> | Kadam campaign <?=(int)($campaignId ?? 0)?> | MyBid tag <?=(int)($tagId ?? 0)?></div>
    <div class="small text-muted mt-2">Автозапуск снят. Управление ставками — через карточку «Управление гео — новый принцип».</div>
  </div>
</div>

<form method="post" class="mb-2" onsubmit="return confirm('Сохранить лимиты и Bid по гео?');">
  <input type="hidden" name="action" value="save_geo_overrides">
  <button class="btn btn-sm btn-outline-primary" type="submit">Сохранить лимит / Bid по гео</button>
  <span class="small text-muted ms-2">Лимит — клики за сегодня по гео; пусто = без лимита. Bid здесь переопределяет ставку для отображения статуса. Kadam API не вызывается.</span>
</form>
<div class="alert alert-success py-2 small mb-2">
  <b>Активные гео (<?=count($activeCc)?>):</b>
  <?=h($activeCc ? implode(', ', $activeCc) : 'нет')?>
</div>
<div class="table-responsive mb-4 compact-buy-table">
  <table class="table table-sm table-striped mb-0">
    <style>
      .compact-buy-table th, .compact-buy-table td { padding: 2px 4px !important; font-size: 12px; vertical-align: middle; }
      .compact-buy-table .form-control, .compact-buy-table .form-select { height: 24px !important; padding: 0 4px !important; font-size: 12px !important; }
    </style>
    <thead><tr><th>CC</th><th class="text-end">Клики сегодня</th><th class="text-end">Расход Kadam</th><th class="text-end">Расход CPC</th><th class="text-end">Доход MyBid</th><th class="text-end">ROI CPC</th><th class="text-end">Лимит кликов</th><th class="text-end">Bid</th><th class="text-center">Режим</th><th class="text-center">Статус сегодня</th></tr></thead>
    <tbody>
    <?php foreach ($rows as $r): ?>
      <?php $ccKey = (string)$r['cc']; ?>
      <?php
        $mode = kgc_mode((string)($r['mode'] ?? 'OFF'));
        $st = (string)$r['status'];
        $rowClass = ($st === 'LIMIT') ? 'table-warning' : (($mode === 'ON' && $st === 'ON') ? 'row-active table-success' : 'table-danger');
      ?>
      <tr class="<?=$rowClass?>">
        <td><?=h($ccKey)?></td>
        <td class="text-end"><?=number_format((int)$r['clicks'])?></td>
        <td class="text-end"><?=number_format((float)$r['spend'], 4)?></td>
        <td class="text-end"><?=number_format((float)($r['spend_cpc'] ?? 0), 4)?></td>
        <td class="text-end"><?=number_format((float)$r['rev'], 6)?></td>
        <td class="text-end" style="background-color:<?=h(b2_roi_color(isset($r['roi']) ? (float)$r['roi'] : null))?>;<?=($r['roi_kadam'] === null ? '' : ' cursor:help;')?>" title="<?=($r['roi_kadam'] === null ? 'Kadam ROI: -' : 'Kadam ROI: ' . number_format((float)$r['roi_kadam'], 1) . '%')?>"><?=($r['roi'] === null ? '-' : number_format((float)$r['roi'], 1) . '%')?></td>
        <td class="text-end" style="width:92px;">
          <input class="form-control form-control-sm text-end" type="number" step="1" min="0" placeholder="∞"
                 name="geo_limit[<?=h($ccKey)?>]" value="<?=($r['limit'] === null ? '' : number_format((float)$r['limit'], 0, '.', ''))?>">
        </td>
        <td class="text-end" style="width:110px;">
          <input class="form-control form-control-sm text-end" type="number" step="0.000001" min="0.000001" max="1"
                 name="geo_bid[<?=h($ccKey)?>]" value="<?=number_format((float)$r['bid'], 6, '.', '')?>">
        </td>
        <td class="text-center">
          <select class="form-select form-select-sm" name="geo_state[<?=h($ccKey)?>]" aria-label="Режим <?=h($ccKey)?>">
            <?php foreach (['OFF','LIMIT','ON'] as $m): ?>
              <option value="<?=$m?>" <?=(($r['effective_mode'] ?? $r['mode'] ?? 'OFF') === $m ? 'selected' : '')?>><?=$m?></option>
            <?php endforeach; ?>
          </select>
        </td>
        <td class="text-center">
          <?php $st = (string)$r['status']; ?>
          <?php $title = $st . ' / ' . (string)($r['reason'] ?? '') . ' / ' . (!empty($r['kadam_active']) ? 'Kadam active' : 'Kadam off'); ?>
          <span class="badge <?=($st === 'ON' ? 'bg-success' : ($st === 'LIMIT' ? 'bg-warning text-dark' : 'bg-danger'))?>" title="<?=h($title)?>"><?=h($st)?></span>
        </td>
      </tr>
    <?php endforeach; ?>
    </tbody>
  </table>
</div>

<div class="card mb-3" id="last_geo_tick">
  <div class="card-header d-flex justify-content-between">
    <span>Последняя проверка гео</span>
    <span class="badge <?=$stale?'bg-danger':'bg-success'?>"><?=$stale?'stale':'ok'?></span>
  </div>
  <div class="table-responsive">
    <table class="table table-sm table-striped mb-0">
      <thead><tr><th>Время</th><th>OK</th><th>Строка лога</th></tr></thead>
      <tbody>
      <?php if (!$geoLog): ?><tr><td colspan="3" class="text-center text-muted">Проверок пока нет.</td></tr><?php endif; ?>
      <?php foreach ($geoLog as $g): ?>
        <?php
          $gd = json_decode((string)($g['detail'] ?? ''), true);
          $gline = is_array($gd) ? (string)($gd['summary'] ?? '') : (string)($g['detail'] ?? '');
        ?>
        <tr>
          <td><?=h((string)$g['created_at'])?></td>
          <td><?=((int)$g['ok']===1?'✅':'❌')?></td>
          <td class="small"><code><?=h($gline)?></code></td>
        </tr>
      <?php endforeach; ?>
      </tbody>
    </table>
  </div>
</div>

<div class="card mb-3">
  <div class="card-header">Последние 5 запросов</div>
  <div class="table-responsive">
    <table class="table table-sm table-striped mb-0">
      <thead><tr><th>Время</th><th>Действие</th><th>Гео</th><th>OK</th><th>Строка лога</th></tr></thead>
      <tbody>
      <?php if (!$log): ?><tr><td colspan="5" class="text-center text-muted">Запросов пока нет.</td></tr><?php endif; ?>
      <?php foreach ($log as $l): ?>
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
