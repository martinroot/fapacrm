<?php
declare(strict_types=1);
/** js-event.php — приём событий входной страницы: JS-ready, 10s+ видео, views/user. */
header('Content-Type: application/json; charset=utf-8');
require_once __DIR__ . '/config.php';

$conn = hp_db();
if (!($conn instanceof mysqli)) {
  http_response_code(500);
  echo json_encode(['result' => 'err', 'error' => 'db_connect_failed']);
  exit;
}

$p = json_decode((string)file_get_contents('php://input'), true);
if (!is_array($p)) $p = [];

$type = (string)($p['event_type'] ?? '');
$allowed = ['js_ready', 'page_view', 'video_watch10', 'behavior'];
$click = (string)($p['click_ref'] ?? '');
$site = (string)($p['site_ref'] ?? '');
$uiq = (string)($p['uiq'] ?? '');
$seconds = max(0, min(86400, (int)($p['seconds'] ?? 0)));
$views = max(0, min(10000, (int)($p['views'] ?? 0)));
$scroll = max(0, min(100, (int)($p['scroll'] ?? 0)));

function hp_recompute_liveness(mysqli $conn, string $click, string $site): void
{
  $u = $conn->prepare("UPDATE clicks SET liveness_score=LEAST(100, ROUND("
    . "(CASE WHEN js>0 THEN 20 ELSE 0 END) + LEAST(page_views,5)*8 + LEAST(scroll_max,100)/10 + "
    . "LEAST(active_sec,60)/3 + (CASE WHEN watch10>0 THEN 20 ELSE 0 END))) "
    . "WHERE click_id=? AND c1=? AND campaign_id<>'1'");
  $u->bind_param('ss', $click, $site);
  $u->execute();
  $u->close();
}

if (!in_array($type, $allowed, true) || !preg_match('/^[A-Za-z0-9_-]{1,128}$/', $click)
    || !preg_match('/^\d{1,64}$/', $site) || !preg_match('/^[a-f0-9]{8,64}$/i', $uiq)) {
  http_response_code(400);
  echo json_encode(['result' => 'err', 'error' => 'bad_payload', 'event_type' => $type]);
  exit;
}

// click_id — канонический идентификатор; c1 проверяет, что JS-сайт совпал с macrosId.
$check = $conn->prepare("SELECT 1 FROM clicks WHERE click_id=? AND c1=? AND campaign_id<>'1' LIMIT 1");
$check->bind_param('ss', $click, $site); $check->execute(); $check->store_result();
$found = $check->num_rows > 0; $check->close();
if (!$found) {
  http_response_code(404);
  echo json_encode(['result' => 'err', 'error' => 'click_id_not_found']);
  exit;
}

// Все поведенческие показатели хранятся непосредственно в clicks.
$ok = false;
if ($type === 'js_ready') {
  $u = $conn->prepare("UPDATE clicks SET js=1 WHERE click_id=? AND c1=? AND campaign_id<>'1'");
  $u->bind_param('ss', $click, $site); $ok = $u->execute(); $u->close();
} elseif ($type === 'page_view') {
  $u = $conn->prepare("UPDATE clicks SET page_views=page_views+1, land_views=GREATEST(land_views,?) WHERE click_id=? AND c1=? AND campaign_id<>'1'");
  $u->bind_param('iss', $views, $click, $site); $ok = $u->execute(); $u->close();
} elseif ($type === 'behavior') {
  $u = $conn->prepare("UPDATE clicks SET scroll_max=GREATEST(scroll_max,?), active_sec=GREATEST(active_sec,?) WHERE click_id=? AND c1=? AND campaign_id<>'1'");
  $u->bind_param('iiss', $scroll, $seconds, $click, $site); $ok = $u->execute(); $u->close();
} else {
  $u = $conn->prepare("UPDATE clicks SET watch10=1, watch_sec=GREATEST(watch_sec,?) WHERE click_id=? AND c1=? AND campaign_id<>'1'");
  $u->bind_param('iss', $seconds, $click, $site); $ok = $u->execute(); $u->close();
}
if ($ok) hp_recompute_liveness($conn, $click, $site);

echo json_encode(['result' => $ok ? 'ok' : 'err', 'event_type' => $type, 'click_id' => $click]);
