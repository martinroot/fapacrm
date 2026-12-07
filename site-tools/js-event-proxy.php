<?php
declare(strict_types=1);
header('Content-Type: application/json; charset=utf-8');
if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
  http_response_code(405);
  echo '{"ok":false,"error":"POST required"}';
  exit;
}
$payload = json_decode((string)file_get_contents('php://input'), true);
if (!is_array($payload)) {
  echo '{"ok":false,"error":"bad json"}';
  exit;
}
$type = (string)($payload['event_type'] ?? '');
if (!in_array($type, ['js_ready','page_view','video_watch10','behavior'], true)) {
  echo '{"ok":false,"error":"bad event"}';
  exit;
}

$configPath = '';
foreach ([__DIR__ . '/config.php', __DIR__ . '/../config.php', __DIR__ . '/../../fapacrm/config.php'] as $p) {
  if (is_file($p)) { $configPath = $p; break; }
}
$conn = null;
if ($configPath !== '') {
  require_once $configPath;
  try {
    $conn = function_exists('hp_db') ? hp_db() : (function_exists('db_connect') ? db_connect() : null);
  } catch (Throwable $e) {
    $conn = null;
  }
}

$cid = (int)($payload['click_id_int'] ?? 0);
$hasCanonical = ((string)($payload['click_ref'] ?? '') !== '' && (string)($payload['site_ref'] ?? '') !== '');
$row = null;
if (!$hasCanonical && $cid > 0 && $conn instanceof mysqli) {
  $st = $conn->prepare('SELECT id,click_id,c1 FROM clicks WHERE id=? LIMIT 1');
  if ($st) {
    $st->bind_param('i', $cid); $st->execute();
    $res = $st->get_result(); $row = $res ? $res->fetch_assoc() : null;
    $st->close();
  }
  if (is_array($row)) {
    if ((string)($row['click_id'] ?? '') !== '' && (string)($row['c1'] ?? '') !== '') {
      $payload['click_ref'] = (string)$row['click_id'];
      $payload['site_ref'] = (string)$row['c1'];
      $hasCanonical = true;
    }
  } else {
    http_response_code(404);
    echo '{"ok":false,"error":"click_id_not_found"}';
    exit;
  }
}

// Lead2/first-page clicks sometimes exist only as an internal clicks.id with no canonical click_id.
// Count those views locally instead of dropping them at the central receiver.
if (!$hasCanonical && is_array($row) && $conn instanceof mysqli) {
  $views = max(0, min(10000, (int)($payload['views'] ?? 0)));
  $seconds = max(0, min(86400, (int)($payload['seconds'] ?? 0)));
  $scroll = max(0, min(100, (int)($payload['scroll'] ?? 0)));
  $id = (int)$row['id'];
  if ($type === 'js_ready') {
    $u = $conn->prepare("UPDATE clicks SET js=1 WHERE id=? AND campaign_id<>'1'");
    $u->bind_param('i', $id); $u->execute(); $u->close();
  } elseif ($type === 'page_view') {
    $u = $conn->prepare("UPDATE clicks SET js=1, page_views=page_views+1, land_views=GREATEST(land_views,?) WHERE id=? AND campaign_id<>'1'");
    $u->bind_param('ii', $views, $id); $u->execute(); $u->close();
  } elseif ($type === 'video_watch10') {
    $u = $conn->prepare("UPDATE clicks SET watch10=1, watch_sec=GREATEST(watch_sec,?) WHERE id=? AND campaign_id<>'1'");
    $u->bind_param('ii', $seconds, $id); $u->execute(); $u->close();
  } else {
    $u = $conn->prepare("UPDATE clicks SET scroll_max=GREATEST(scroll_max,?), active_sec=GREATEST(active_sec,?) WHERE id=? AND campaign_id<>'1'");
    $u->bind_param('iii', $scroll, $seconds, $id); $u->execute(); $u->close();
  }
  $conn->query("UPDATE clicks SET liveness_score=LEAST(100, ROUND((CASE WHEN js>0 THEN 20 ELSE 0 END)"
    . " + LEAST(page_views,5)*8 + LEAST(scroll_max,100)/10 + LEAST(active_sec,60)/3"
    . " + (CASE WHEN watch10>0 THEN 20 ELSE 0 END))) WHERE id=" . $id . " AND campaign_id<>'1'");
  echo '{"ok":true,"local":true}';
  exit;
}

$payload['domain_id'] = 58;
$out = false; $code = 0; $err = '';
for ($attempt = 0; $attempt < 3; $attempt++) {
  $ch = curl_init('https://pornfluxx.ru/js-event.php');
  curl_setopt_array($ch, [
    CURLOPT_RETURNTRANSFER => true,
    CURLOPT_POST => true,
    CURLOPT_HTTPHEADER => ['Content-Type: application/json'],
    CURLOPT_POSTFIELDS => json_encode($payload, JSON_UNESCAPED_SLASHES),
    CURLOPT_TIMEOUT => 10,
    CURLOPT_CONNECTTIMEOUT => 5,
  ]);
  $out = curl_exec($ch);
  $code = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
  $err = curl_error($ch);
  curl_close($ch);
  if ($err === '' && $code < 500) break;
  usleep(200000);
}
if ($err !== '') {
  http_response_code(502);
  echo '{"ok":false,"error":"upstream"}';
  exit;
}
http_response_code($code);
echo $out === false ? '{"ok":false,"error":"upstream"}' : $out;
