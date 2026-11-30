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
$allowed = ['js_ready', 'page_view', 'video_watch10'];
$click = (string)($p['click_ref'] ?? '');
$site = (string)($p['site_ref'] ?? '');
$uiq = (string)($p['uiq'] ?? '');
$seconds = max(0, min(86400, (int)($p['seconds'] ?? 0)));
$views = max(0, min(10000, (int)($p['views'] ?? 0)));

if (!in_array($type, $allowed, true) || !preg_match('/^[A-Za-z0-9_-]{1,128}$/', $click)
    || !preg_match('/^\d{1,64}$/', $site) || !preg_match('/^[a-f0-9]{8,64}$/i', $uiq)) {
  http_response_code(400);
  echo json_encode(['result' => 'err', 'error' => 'bad_payload', 'event_type' => $type]);
  exit;
}

$st = $conn->prepare('INSERT INTO landing_events (click_ref, site_ref, uiq, event_type, seconds, views)
                      VALUES (?, ?, ?, ?, ?, ?)');
$st->bind_param('ssssii', $click, $site, $uiq, $type, $seconds, $views);
$ok = $st->execute();
$st->close();

// JS факта: страница действительно выполнила наш скрипт c click_id из рекламного URL.
if ($ok && $type === 'js_ready') {
  $u = $conn->prepare("UPDATE clicks SET js=1 WHERE c2=? AND js=0 AND campaign_id<>'1'");
  $u->bind_param('s', $click);
  $u->execute();
  $u->close();
}

echo json_encode(['result' => $ok ? 'ok' : 'err', 'event_type' => $type, 'js_marked' => $type === 'js_ready']);
