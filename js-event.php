<?php
declare(strict_types=1);
/** Центральный приём JS-событий с доменов, у которых сайт не на этом сервере. */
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
if (!in_array($type, ['js_ready','page_view','video_watch10'], true)) { echo '{"ok":false,"error":"bad event"}'; exit; }
$click = (string)($j['click_ref'] ?? '');
$site = (string)($j['site_ref'] ?? '');
$uiq = (string)($j['uiq'] ?? '');
$seconds = max(0, min(86400, (int)($j['seconds'] ?? 0)));
$views = max(0, min(10000, (int)($j['views'] ?? 0)));
if (!preg_match('/^[A-Za-z0-9_-]{1,128}$/', $click) || !preg_match('/^\d{1,64}$/', $site)
    || !preg_match('/^[a-f0-9]{8,64}$/i', $uiq)) { echo '{"ok":false,"error":"bad fields"}'; exit; }

$db = db_connect();
$q = $db->query('SELECT domain,db_name FROM crm_domains WHERE id=' . $did . " AND status='live' LIMIT 1");
if (!$q || !($d = $q->fetch_assoc())) { echo '{"ok":false,"error":"unknown domain"}'; exit; }
$dbn = (string)$d['db_name'];
if (!preg_match('/^[A-Za-z0-9_]+$/', $dbn)) { echo '{"ok":false,"error":"bad db"}'; exit; }

try {
  if ($type === 'js_ready') {
    $u = $db->prepare("UPDATE `$dbn`.clicks SET js=1 WHERE c2=? AND js=0");
    $u->bind_param('s', $click); $u->execute(); $u->close();
  } elseif ($type === 'page_view') {
    $u = $db->prepare("UPDATE `$dbn`.clicks SET page_views=page_views+1, land_views=GREATEST(land_views,?) WHERE c2=?");
    $u->bind_param('is', $views, $click); $u->execute(); $u->close();
  } else {
    $u = $db->prepare("UPDATE `$dbn`.clicks SET watch10=1, watch_sec=GREATEST(watch_sec,?) WHERE c2=?");
    $u->bind_param('is', $seconds, $click); $u->execute(); $u->close();
  }
  echo '{"ok":true}';
} catch (Throwable $e) {
  http_response_code(500);
  echo '{"ok":false,"error":"db"}';
}
