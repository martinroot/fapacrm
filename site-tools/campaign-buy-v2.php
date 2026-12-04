<?php
declare(strict_types=1);
/** Site-owned buy automation v2: Kadam v1 cost + MyBid MCP revenue, settings and run log. */
require_once __DIR__ . '/../config.php';
require_once __DIR__ . '/../../site-tools/MyBidMcpSite.php';
require_once __DIR__ . '/../site-tools/kadam-bid-payload.php';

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
  $q = $db->query('SELECT cc,bid,spend_limit FROM site_buy_geo_overrides');
  if ($q) while ($r = $q->fetch_assoc()) {
    $cc = strtoupper(trim((string)($r['cc'] ?? '')));
    if ($cc === '') continue;
    $out[$cc] = [
      'bid' => $r['bid'] === null ? null : (float)$r['bid'],
      'spend_limit' => $r['spend_limit'] === null ? null : (float)$r['spend_limit'],
    ];
  }
  return $out;
}

function b2_save_geo_overrides(mysqli $db, array $post): int
{
  $bids = is_array($post['geo_bid'] ?? null) ? $post['geo_bid'] : [];
  $limits = is_array($post['geo_limit'] ?? null) ? $post['geo_limit'] : [];
  $keys = array_unique(array_merge(array_keys($bids), array_keys($limits)));
  $saved = 0;
  foreach ($keys as $ccRaw) {
    $cc = strtoupper(trim((string)$ccRaw));
    if (!preg_match('/^[A-Z]{2}$/', $cc)) continue;
    $st = $db->prepare('SELECT bid,spend_limit FROM site_buy_geo_overrides WHERE cc=? LIMIT 1');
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
        if (!is_numeric($v)) throw new RuntimeException('Лимит для ' . $cc . ' должен быть числом');
        $limit = (float)$v;
        if ($limit < 0) throw new RuntimeException('Лимит для ' . $cc . ' отрицательный');
      }
    }

    if ($bid === null && $limit === null) {
      $st = $db->prepare('DELETE FROM site_buy_geo_overrides WHERE cc=?');
      $st->bind_param('s', $cc); $st->execute(); $st->close();
      continue;
    }
    $st = $db->prepare('INSERT INTO site_buy_geo_overrides(cc,bid,spend_limit) VALUES(?,?,?) ON DUPLICATE KEY UPDATE bid=VALUES(bid),spend_limit=VALUES(spend_limit)');
    $st->bind_param('sdd', $cc, $bid, $limit); $st->execute(); $st->close();
    $saved++;
  }
  return $saved;
}

function b2_log(mysqli $db, string $action, array $sourceStatus, array $detail, bool $ok, ?string $error, string $from, string $to): void
{
  $actor = (string)($_SERVER['PHP_AUTH_USER'] ?? 'admin');
  $algo = B2_ALGO;
  $json = json_encode($sourceStatus, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
  $det = json_encode($detail, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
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
  $opt = [CURLOPT_CUSTOMREQUEST => $method, CURLOPT_RETURNTRANSFER => 1, CURLOPT_TIMEOUT => 60, CURLOPT_CONNECTTIMEOUT => 10, CURLOPT_HTTPHEADER => $h, CURLOPT_ENCODING => ''];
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

function b2_algo(array $ctx, array $s, array $overrides = []): array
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
    $roi = $spend > 0 ? (($rev - $spend) / $spend * 100.0) : null;
    $eCPM14 = $impr14 > 0 ? ($rev14 / $impr14 * 1000.0) : 0.0;
    $epu = $impr14 > 0 ? ($rev14 / $impr14 * $freq) : 0.0;
    $bid = $epu * $valueShare * $safePad;
    $bid = max($bidMin, min($bidMax, $bid));
    $bid = floor($bid / $bidStep + 1e-12) * $bidStep;
    $bid = (float)number_format($bid, 6, '.', '');
    $ov = $overrides[$cc] ?? [];
    $limit = isset($ov['spend_limit']) ? (float)$ov['spend_limit'] : null;
    if (isset($ov['bid']) && $ov['bid'] !== null) $bid = (float)number_format((float)$ov['bid'], 6, '.', '');
    $status = 'LIMIT';
    if ($limit !== null && $limit > 0 && $spend >= $limit) $status = 'OFF';
    if ($roi !== null && $spend >= $minSpend && ($roi <= $roiStop || ($spend - $rev) >= $maxLoss)) $status = 'OFF';
    if ($status !== 'OFF' && $bid >= $bidMin && $eCPM14 > 0 && $spend > 0 && $clicks > 0) $status = 'ON';
    if ($force && $status !== 'OFF' && $eCPM14 > 0) $status = 'ON';
    $rid = (int)($ctx['geo']['cc_to_kadam_id'][$cc] ?? 0);
    if ($status === 'ON' && $rid > 0) $ct[$rid] = ['bid' => $bid, 'leadCost' => 0.01];
    elseif ($status === 'ON') $status = 'LIMIT';
    $rows[] = ['cc' => $cc, 'clicks' => $clicks, 'spend' => $spend, 'rev' => $rev, 'impr' => $impr,
      'roi' => $roi, 'rev14' => $rev14, 'impr14' => $impr14, 'ecpm14' => $eCPM14,
      'epu' => $epu, 'bid' => $bid, 'limit' => $limit, 'status' => $status];
  }
  usort($rows, fn($a, $b) => $b['spend'] <=> $a['spend']);
  return ['rows' => $rows, 'countryTarget' => $ct, 'freq' => $freq];
}

function b2_kadam_update(mysqli $db, int $campaignId, array $ct): array
{
  if (!$ct) return ['ok' => false, 'error' => 'empty_target', 'raw' => ''];
  $token = b2_bearer($db);
  if ($token === '') return ['ok' => false, 'error' => 'bearer_missing', 'raw' => ''];
  $base = B2_KADAM . '/campaigns/' . $campaignId;
  $g = b2_http($base, 'GET', null, $token);
  $j = json_decode($g['raw'], true);
  if ($g['http'] !== 200 || !is_array($j) || empty($j['success'])) return ['ok' => false, 'error' => 'get_failed', 'raw' => substr($g['raw'], 0, 200)];
  $bids = (array)($j['data']['bids'] ?? []);
  if (!$bids) $bids = [['bid' => 0.0001, 'leadCost' => 0.01, 'countries' => []]];
  $first = null;
  foreach ($bids as $i => $grp) if (isset($grp['countries']) && is_array($grp['countries'])) { $first = $i; break; }
  if ($first === null) { $bids[] = ['bid' => 0.0001, 'leadCost' => 0.01, 'countries' => []]; $first = count($bids) - 1; }
  $rids = array_map('intval', array_keys($ct));
  foreach ($bids as $i => &$grp) if (isset($grp['countries']) && is_array($grp['countries'])) $grp['countries'] = array_values(array_diff($grp['countries'], $rids));
  unset($grp);
  foreach ($ct as $rid => $v) {
    $bids[$first]['countries'][] = (int)$rid;
    $bids[$first]['bid'] = (float)$v['bid'];
    $bids[$first]['leadCost'] = (float)($v['leadCost'] ?? 0.01);
  }
  $bids[$first]['countries'] = array_values(array_unique(array_map('intval', $bids[$first]['countries'])));
  $p = b2_http($base . '/bid', 'PUT', ['bids' => $bids], $token);
  return ['ok' => $p['http'] === 200, 'error' => $p['http'] === 200 ? null : 'put_failed_' . $p['http'], 'raw' => substr($p['raw'], 0, 300)];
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

function b2_set_campaign_bid(mysqli $db, int $campaignId, float $bid): array
{
  if ($bid <= 0 || $bid > 1) return ['ok' => false, 'error' => 'bid_out_of_range'];
  $state = b2_campaign_state($db, $campaignId);
  if (empty($state['ok'])) return ['ok' => false, 'error' => $state['error'] ?? 'state_failed'];
  $bids = (array)($state['bids'] ?? []);
  if (!$bids) $bids = [['bid' => $bid, 'leadCost' => 0.01, 'countries' => []]];
  foreach ($bids as &$grp) if (is_array($grp)) $grp['bid'] = $bid;
  unset($grp);
  $token = b2_bearer($db);
  $r = b2_http(B2_KADAM . '/campaigns/' . $campaignId . '/bid', 'PUT', ['bids' => $bids], $token);
  if ($r['http'] !== 200) return ['ok' => false, 'error' => 'bid_put_failed_' . $r['http'], 'raw' => substr($r['raw'], 0, 200)];
  $check = b2_campaign_state($db, $campaignId);
  return ['ok' => !empty($check['ok']) && abs((float)($check['bid'] ?? 0) - $bid) < 1e-9,
          'error' => empty($check['ok']) ? 'readback_failed' : null,
          'readback_bid' => $check['bid'] ?? null];
}

function b2_set_campaign_status(mysqli $db, int $campaignId, string $desired): array
{
  if (!in_array($desired, ['active', 'paused'], true)) return ['ok' => false, 'error' => 'status_not_allowed'];
  $token = b2_bearer($db);
  $path = $desired === 'active' ? '/campaigns/activate' : '/campaigns/pause';
  $r = b2_http(B2_KADAM . $path, 'POST', ['campaignIds' => [$campaignId]], $token);
  if ($r['http'] !== 200) return ['ok' => false, 'error' => 'status_post_failed_' . $r['http'], 'raw' => substr($r['raw'], 0, 200)];
  $check = b2_campaign_state($db, $campaignId);
  return ['ok' => !empty($check['ok']) && ($check['status_class'] ?? '') === $desired,
          'error' => empty($check['ok']) ? 'readback_failed' : null,
          'readback_status' => $check['status'] ?? null];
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
  $state = (string)($post['geo_state'] ?? 'OFF');
  if ($state === 'OFF') {
    $st = $db->prepare('DELETE FROM site_buy_geo_overrides WHERE cc=?');
    $st->bind_param('s', $cc); $st->execute(); $st->close();
    return ['cc'=>$cc, 'state'=>'OFF'];
  }
  if ($state !== 'ON') throw new RuntimeException('Статус должен быть ON или OFF');
  $bidRaw = trim((string)($post['geo_bid'] ?? ''));
  if (!is_numeric($bidRaw)) throw new RuntimeException('Bid должен быть числом');
  $bid = (float)$bidRaw;
  if ($bid <= 0 || $bid > 1) throw new RuntimeException('Bid вне диапазона');
  $limitRaw = trim((string)($post['geo_limit'] ?? ''));
  if ($limitRaw === '') $limit = null;
  else {
    if (!is_numeric($limitRaw)) throw new RuntimeException('Лимит должен быть числом');
    $limit = (float)$limitRaw;
    if ($limit < 0) throw new RuntimeException('Лимит отрицательный');
  }
  $st = $db->prepare('INSERT INTO site_buy_geo_overrides(cc,bid,spend_limit) VALUES(?,?,?) ON DUPLICATE KEY UPDATE bid=VALUES(bid),spend_limit=VALUES(spend_limit),updated_at=NOW()');
  $st->bind_param('sdd', $cc, $bid, $limit); $st->execute(); $st->close();
  return ['cc'=>$cc, 'state'=>'ON', 'bid'=>$bid, 'limit'=>$limit];
}

function b2_apply_country_payload(mysqli $db, int $campaignId, array $allRids, array $active): array
{
  $payload = kbp_payload($campaignId, $allRids, $active);
  $token = b2_bearer($db);
  if ($token === '') return ['ok'=>false, 'error'=>'bearer_missing', 'http'=>0];
  $r = b2_http(B2_KADAM . '/stats/extended/bids', 'PUT', $payload, $token);
  if ($r['http'] < 200 || $r['http'] >= 300) {
    return ['ok'=>false, 'error'=>'put_failed_' . $r['http'], 'http'=>$r['http'], 'raw'=>substr($r['raw'],0,200)];
  }
  $rb = b2_http(B2_KADAM . '/stats/extended/bids?campaignIds%5B%5D=' . $campaignId . '&perPage=500', 'GET', null, $token);
  $j = json_decode($rb['raw'], true);
  $entries = (array)(($j['data']['bids'] ?? [])[$campaignId] ?? []);
  $disabled = []; $activeSeen = [];
  foreach ($entries as $e) {
    if (!is_array($e)) continue;
    $p = (array)($e['pathIds'] ?? []);
    $rids = [];
    for ($i = 0; $i + 1 < count($p); $i += 2) if ((int)$p[$i] === 130) $rids[] = (int)$p[$i+1];
    if (($e['state'] ?? '') === 'disabled') foreach ($rids as $rid) $disabled[$rid] = true;
    elseif (($e['state'] ?? '') === 'active') foreach ($rids as $rid) $activeSeen[$rid] = true;
  }
  $all = array_fill_keys($allRids, true);
  foreach (array_keys($active) as $rid) unset($all[$rid]);
  $missingOff = array_keys(array_diff_key($all, $disabled));
  $missingOn = array_keys(array_diff_key($active, $activeSeen));
  $ok = !$missingOff && !$missingOn;
  return ['ok'=>$ok, 'http'=>$r['http'], 'countries'=>count($allRids), 'off'=>count($all), 'active'=>count($active),
          'missing_off'=>$missingOff, 'missing_on'=>$missingOn,
          'error'=>$ok ? null : 'readback_mismatch', 'raw'=>substr($r['raw'],0,200)];
}

$msg = ''; $err = ''; $rows = []; $dec = []; $source = []; $log = [];
try {
  $db = db_connect();
  $settings = b2_settings($db);
  $campaignId = (int)$settings['kadam_campaign_id'];
  $tagId = (int)$settings['mybid_tag_id'];
  $days = max(1, min(32, (int)$settings['window_days']));
  $to = gmdate('Y-m-d');
  $from = gmdate('Y-m-d', strtotime($to . ' -' . ($days - 1) . ' days'));

  if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST' && ($_POST['action'] ?? '') === 'save_settings') {
    b2_save_settings($db, $_POST);
    $settings = b2_settings($db);
    $campaignId = (int)$settings['kadam_campaign_id'];
    $tagId = (int)$settings['mybid_tag_id'];
    $msg = 'Настройки закупа сохранены.';
    b2_log($db, 'settings', [], ['keys' => array_keys($_POST)], true, null, $from, $to);
  }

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

  if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST' && ($_POST['action'] ?? '') === 'save_bid_status') {
    $results = [];
    $details = ['campaign_id' => $campaignId, 'bid' => null, 'status' => null];
    $bidRaw = trim((string)($_POST['bid'] ?? ''));
    if ($bidRaw !== '' && !is_numeric($bidRaw)) throw new RuntimeException('Bid должен быть числом');
    if ($bidRaw !== '') {
      $newBid = (float)$bidRaw;
      if ($newBid <= 0 || $newBid > 1) throw new RuntimeException('Bid вне диапазона (0..1)');
      if (abs($newBid - (float)($state['bid'] ?? 0)) >= 1e-9) {
        $results['bid'] = b2_set_campaign_bid($db, $campaignId, $newBid);
        $details['bid'] = $newBid;
      } else {
        $results['bid'] = ['ok' => true, 'error' => null, 'unchanged' => true];
        $details['bid'] = $newBid;
      }
    }
    $desired = (string)($_POST['campaign_status'] ?? 'keep');
    if (in_array($desired, ['active', 'paused'], true)) {
      if ($desired !== (string)($state['status_class'] ?? '')) {
        $results['status'] = b2_set_campaign_status($db, $campaignId, $desired);
      } else {
        $results['status'] = ['ok' => true, 'error' => null, 'unchanged' => true];
      }
      $details['status'] = $desired;
    }
    $okAll = true;
    foreach ($results as $res) if (empty($res['ok'])) $okAll = false;
    $state = b2_campaign_state($db, $campaignId);
    b2_log($db, 'bid_status', [], ['results' => $results] + $details, $okAll,
      $okAll ? null : 'one_or_more_updates_failed', $from, $to);
    if ($okAll) $msg = 'Bid и статус синхронизированы с Kadam.';
    else $err = 'Не удалось применить bid/status: ' . json_encode($results, JSON_UNESCAPED_UNICODE);
  }

  $fresh = false;
  $kadam = b2_kadam_today($db, $rid2cc, $campaignId, $to);
  $mbToday = b2_mybid_range($tagId, $to, $to, $fresh);
  $mbWindow = b2_mybid_range($tagId, $from, $to, $fresh);
  $source = ['kadam' => $kadam['status'], 'mybid_today' => $mbToday['status'], 'mybid_window' => $mbWindow['status']];
  $ctx = ['geo' => ['all_cc' => $allcc, 'cc_to_kadam_id' => $cc2rid], 'kadam' => ['today' => $kadam['by']],
          'mybid' => ['today' => $mbToday['by'], 'window' => $mbWindow['by']]];
  $dec = b2_algo($ctx, $settings, $overrides);
  $rows = $dec['rows'];

  $spendByCc = [];
  foreach ((array)($kadam['by'] ?? []) as $cc => $v) $spendByCc[$cc] = (float)($v['spend'] ?? 0);
  $activeBids = kbp_active_bids($overrides, $spendByCc, $cc2rid);
  $activeCc = array_values(array_map(fn($x) => (string)($x['cc'] ?? ''), $activeBids));

  if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST' && ($_POST['action'] ?? '') === 'apply_country_payload') {
    if (!$allRids) throw new RuntimeException('Не удалось прочитать список стран РК');
    if ($source['kadam'] !== 'ok') throw new RuntimeException('Kadam источник недоступен: ' . $source['kadam']);
    $upd = b2_apply_country_payload($db, $campaignId, $allRids, $activeBids);
    $summary = sprintf('countries=%d off=%d active=%d http=%d status=%s', (int)$upd['countries'], (int)$upd['off'], (int)$upd['active'], (int)$upd['http'], empty($upd['ok']) ? 'FAIL' : 'OK');
    $detail = ['summary' => $summary, 'countries' => (int)$upd['countries'], 'active' => $activeCc, 'error' => $upd['error'] ?? null];
    b2_log($db, 'country_apply', $source, $detail, !empty($upd['ok']), $upd['error'] ?? null, $from, $to);
    if (!empty($upd['ok'])) $msg = 'Ставки обновлены: ' . $summary;
    else $err = 'Не удалось обновить ставки: ' . $summary . ' ' . (string)($upd['error'] ?? '');
  }

  $q = $db->query("SELECT created_at,action,countries,ok,detail FROM site_buy_log WHERE action IN ('country_apply','country_save') ORDER BY id DESC LIMIT 5");
  if ($q) while ($r = $q->fetch_assoc()) $log[] = $r;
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

<div class="card mb-3">
  <div class="card-header">Kadam-РК: bid и статус</div>
  <div class="card-body">
    <?php if (empty($state['ok'])): ?>
      <div class="alert alert-warning mb-0">Не удалось прочитать текущее состояние Кампании: <?=h((string)($state['error'] ?? 'unknown'))?></div>
    <?php else: ?>
      <div class="small mb-2">
        Campaign <b><?=(int)$campaignId?></b>: текущий bid <b><?=number_format((float)($state['bid'] ?? 0), 6)?></b>,
        статус <b><?=h((string)($state['status_class'] ?? 'other'))?></b> (<?=(int)($state['status'] ?? -1)?>).
      </div>
      <form method="post" class="row g-2 align-items-end" onsubmit="return confirm('Применить bid и статус к Kadam?');">
        <input type="hidden" name="action" value="save_bid_status">
        <div class="col-6 col-md-3">
          <label class="form-label small mb-0">Bid</label>
          <input class="form-control form-control-sm" type="number" step="0.000001" min="0.000001" max="1" name="bid" value="<?=number_format((float)($state['bid'] ?? 0), 6, '.', '')?>">
        </div>
        <div class="col-6 col-md-3">
          <label class="form-label small mb-0">Статус</label>
          <select class="form-select form-select-sm" name="campaign_status">
            <option value="active" <?=(($state['status_class'] ?? '') === 'active' ? 'selected' : '')?>>Active</option>
            <option value="paused" <?=(($state['status_class'] ?? '') === 'paused' ? 'selected' : '')?>>Paused</option>
          </select>
        </div>
        <div class="col-12 col-md-3"><button class="btn btn-sm btn-warning w-100" type="submit">Сохранить bid и статус</button></div>
        <div class="col-12 small text-muted">Bid применяется ко всем группам гео текущей РК. Статус меняется через v1 activate/pause.</div>
      </form>
    <?php endif; ?>
  </div>
</div>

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
    <form method="post" onsubmit="return confirm('Отправить OFF + ставки в Kadam?');">
      <input type="hidden" name="action" value="apply_country_payload">
      <button class="btn btn-sm btn-warning" type="submit">Применить к Kadam</button>
      <span class="small text-muted ms-2">OFF или превышение лимита = страна выключается. Лог — 1 строка, последние 5 запросов.</span>
    </form>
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
  <div class="card-header">Параметры</div>
  <div class="card-body">
    <form method="post" class="row g-2">
      <input type="hidden" name="action" value="save_settings">
      <?php foreach (['kadam_campaign_id','mybid_tag_id','freq','bid_min','bid_max','bid_step','roi_target','roi_stop','min_spend_off','safe_pad','max_loss_usd','window_days'] as $k): ?>
        <div class="col-6 col-md-3">
          <label class="form-label small mb-0"><?=h($k)?></label>
          <input class="form-control form-control-sm" name="<?=h($k)?>" value="<?=h((string)($settings[$k] ?? ''))?>">
        </div>
      <?php endforeach; ?>
      <div class="col-12"><button class="btn btn-sm btn-primary" type="submit">Сохранить параметры</button></div>
    </form>
  </div>
</div>

<div class="card mb-3">
  <div class="card-body">
    <div class="small">Источники: Kadam <b><?=h((string)($source['kadam'] ?? 'n/a'))?></b>
      | MyBid today <b><?=h((string)($source['mybid_today'] ?? 'n/a'))?></b>
      | MyBid <?=(int)($settings['window_days'] ?? 14)?>d <b><?=h((string)($source['mybid_window'] ?? 'n/a'))?></b></div>
    <div class="small text-muted">Window: <?=h((string)($from ?? ''))?> → <?=h((string)($to ?? ''))?> | Kadam campaign <?=(int)($campaignId ?? 0)?> | MyBid tag <?=(int)($tagId ?? 0)?></div>
    <div class="small text-muted mt-2">Автозапуск снят. Управление ставками — через карточку «Управление гео — новый принцип».</div>
  </div>
</div>

<form method="post" class="mb-2" onsubmit="return confirm('Сохранить лимиты и Bid по гео?');">
  <input type="hidden" name="action" value="save_geo_overrides">
  <button class="btn btn-sm btn-outline-primary" type="submit">Сохранить лимит / Bid по гео</button>
  <span class="small text-muted ms-2">Лимит — дневной расход на гео в USD; пусто = без лимита. Bid здесь переопределяет расчётное значение для следующего запуска.</span>
</form>
<div class="table-responsive mb-4">
  <table class="table table-sm table-striped">
    <thead><tr><th>CC</th><th class="text-end">Клики</th><th class="text-end">Расход Kadam</th><th class="text-end">Доход MyBid</th><th class="text-end">ROI</th><th class="text-end">Impr14</th><th class="text-end">Rev14</th><th class="text-end">eCPM14</th><th class="text-end">Лимит $</th><th class="text-end">Bid</th><th>Статус</th></tr></thead>
    <tbody>
    <?php foreach ($rows as $r): ?>
      <?php $ccKey = (string)$r['cc']; ?>
      <tr class="<?=($r['status'] === 'ON' ? 'table-success' : ($r['status'] === 'OFF' ? 'table-danger' : ''))?>">
        <td><?=h($ccKey)?></td>
        <td class="text-end"><?=number_format((int)$r['clicks'])?></td>
        <td class="text-end"><?=number_format((float)$r['spend'], 4)?></td>
        <td class="text-end"><?=number_format((float)$r['rev'], 6)?></td>
        <td class="text-end"><?=($r['roi'] === null ? '-' : number_format((float)$r['roi'], 1) . '%')?></td>
        <td class="text-end"><?=number_format((int)$r['impr14'])?></td>
        <td class="text-end"><?=number_format((float)$r['rev14'], 6)?></td>
        <td class="text-end"><?=number_format((float)$r['ecpm14'], 4)?></td>
        <td class="text-end" style="width:92px;">
          <input class="form-control form-control-sm text-end" type="number" step="0.01" min="0" placeholder="∞"
                 name="geo_limit[<?=h($ccKey)?>]" value="<?=($r['limit'] === null ? '' : number_format((float)$r['limit'], 2, '.', ''))?>">
        </td>
        <td class="text-end" style="width:110px;">
          <input class="form-control form-control-sm text-end" type="number" step="0.000001" min="0.000001" max="1"
                 name="geo_bid[<?=h($ccKey)?>]" value="<?=number_format((float)$r['bid'], 6, '.', '')?>">
        </td>
        <td><?=h((string)$r['status'])?></td>
      </tr>
    <?php endforeach; ?>
    </tbody>
  </table>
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
