<?php
declare(strict_types=1);
/** Central JS receiver: writes all behavioral counters into one clicks table. */
require_once __DIR__ . '/../fapacrm/config.php';
header('Content-Type: application/json; charset=utf-8');
header('Access-Control-Allow-Origin: *');
header('Access-Control-Allow-Headers: Content-Type');
header('Access-Control-Allow-Methods: POST, OPTIONS');
if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'OPTIONS') { http_response_code(204); exit; }
if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'POST') { http_response_code(405); echo '{"ok":false,"error":"POST required"}'; exit; }

$j = json_decode((string)file_get_contents('php://input'), true);
if (!is_array($j)) { echo '{"ok":false,"error":"bad json"}'; exit; }
$did = (int)($j['domain_id'] ?? 0);
$type = (string)($j['event_type'] ?? '');
if (!in_array($type, ['js_ready','page_view','video_watch10','behavior'], true)) { echo '{"ok":false,"error":"bad event"}'; exit; }
$click = (string)($j['click_ref'] ?? '');
$site = (string)($j['site_ref'] ?? '');
$uiq = (string)($j['uiq'] ?? '');
$seconds = max(0, min(86400, (int)($j['seconds'] ?? 0)));
$views = max(0, min(10000, (int)($j['views'] ?? 0)));
$scroll = max(0, min(100, (int)($j['scroll'] ?? 0)));
if (!preg_match('/^[A-Za-z0-9_-]{1,128}$/', $click) || !preg_match('/^\d{1,64}$/', $site)
    || !preg_match('/^[a-f0-9]{8,64}$/i', $uiq)) { echo '{"ok":false,"error":"bad fields"}'; exit; }

$db = db_connect();
$q = $db->query('SELECT domain,db_name FROM crm_domains WHERE id=' . $did . " AND status='live' LIMIT 1");
if (!$q || !($d = $q->fetch_assoc())) { echo '{"ok":false,"error":"unknown domain"}'; exit; }
$dbn = (string)$d['db_name'];
if (!preg_match('/^[A-Za-z0-9_]+$/', $dbn)) { echo '{"ok":false,"error":"bad db"}'; exit; }

function pj_recompute(mysqli $db, string $dbn, string $click, string $site): void
{
  $u = $db->prepare("UPDATE `$dbn`.clicks SET liveness_score=LEAST(100, ROUND("
    . "(CASE WHEN js>0 THEN 20 ELSE 0 END) + LEAST(page_views,5)*8 + LEAST(scroll_max,100)/10 + "
    . "LEAST(active_sec,60)/3 + (CASE WHEN watch10>0 THEN 20 ELSE 0 END))) "
    . "WHERE click_id=? AND c1=? AND campaign_id<>'1'");
  $u->bind_param('ss', $click, $site);
  $u->execute();
  $u->close();
}

try {
  $check = $db->prepare("SELECT 1 FROM `$dbn`.clicks WHERE click_id=? AND c1=? AND campaign_id<>'1' LIMIT 1");
  $check->bind_param('ss', $click, $site); $check->execute(); $check->store_result();
  $found = $check->num_rows > 0; $check->close();
  if (!$found) { http_response_code(404); echo '{"ok":false,"error":"click_id_not_found"}'; exit; }

  if ($type === 'js_ready') {
    $u = $db->prepare("UPDATE `$dbn`.clicks SET js=1 WHERE click_id=? AND c1=? AND campaign_id<>'1'");
    $u->bind_param('ss', $click, $site); $u->execute(); $u->close();
  } elseif ($type === 'page_view') {
    $u = $db->prepare("UPDATE `$dbn`.clicks SET page_views=page_views+1, land_views=GREATEST(land_views,?) WHERE click_id=? AND c1=? AND campaign_id<>'1'");
    $u->bind_param('iss', $views, $click, $site); $u->execute(); $u->close();
  } elseif ($type === 'video_watch10') {
    $u = $db->prepare("UPDATE `$dbn`.clicks SET watch10=1, watch_sec=GREATEST(watch_sec,?) WHERE click_id=? AND c1=? AND campaign_id<>'1'");
    $u->bind_param('iss', $seconds, $click, $site); $u->execute(); $u->close();
  } else {
    $u = $db->prepare("UPDATE `$dbn`.clicks SET scroll_max=GREATEST(scroll_max,?), active_sec=GREATEST(active_sec,?) WHERE click_id=? AND c1=? AND campaign_id<>'1'");
    $u->bind_param('iiss', $scroll, $seconds, $click, $site); $u->execute(); $u->close();
  }
  pj_recompute($db, $dbn, $click, $site);
  echo '{"ok":true}';
} catch (Throwable $e) {
  http_response_code(500);
  echo '{"ok":false,"error":"db"}';
}
