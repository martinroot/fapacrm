<?php
declare(strict_types=1);
/** Publisher BL/WL mode helpers shared by the admin page. */
function pp_mode_value($v): string
{
  $mode = strtoupper(trim((string)$v));
  if ($mode === 'BLACKLIST') return 'BL';
  if ($mode === 'WHITELIST') return 'WL';
  return in_array($mode, ['BL', 'WL'], true) ? $mode : 'WL';
}

function pp_labels(string $mode): array
{
  return pp_mode_value($mode) === 'WL'
    ? ['candidate'=>'WL', 'cr_op'=>'>=', 'badge'=>'WL', 'action'=>'Включить в WL', 'undo'=>'Исключить из WL']
    : ['candidate'=>'BL', 'cr_op'=>'<', 'badge'=>'BL', 'action'=>'Заблокировать', 'undo'=>'Разблокировать'];
}

function pp_is_candidate(array $row, string $mode, int $minClicks, float $crPct): bool
{
  $pub = trim((string)($row['publisher'] ?? ''));
  if ($pub === '' || $pub === '[empty]') return false;
  if ((int)($row['clicks'] ?? 0) < max(1, $minClicks)) return false;
  $cr = (float)($row['cr2'] ?? 0) * 100.0;
  return pp_mode_value($mode) === 'WL'
    ? $cr >= max(0.0, $crPct)
    : $cr < max(0.0, $crPct);
}

function pp_mode(mysqli $conn): string
{
  $q = $conn->query("SELECT setting_value FROM site_buy_settings WHERE setting_key='publisher_mode' LIMIT 1");
  $r = $q ? $q->fetch_assoc() : null;
  return pp_mode_value($r['setting_value'] ?? 'WL');
}

function pp_save_mode(mysqli $conn, string $mode): string
{
  $mode = pp_mode_value($mode);
  $st = $conn->prepare("INSERT INTO site_buy_settings(setting_key,setting_value) VALUES('publisher_mode',?) ON DUPLICATE KEY UPDATE setting_value=VALUES(setting_value)");
  $st->bind_param('s', $mode); $st->execute(); $st->close();
  return $mode;
}

function pm_log(mysqli $conn, string $mode, int $count, bool $ok, string $detail, string $from = '', string $to = ''): void
{
  $mode = pp_mode_value($mode);
  $from = $from !== '' ? $from : date('Y-m-d');
  $to = $to !== '' ? $to : date('Y-m-d');
  $actor = (string)($_SERVER['PHP_AUTH_USER'] ?? 'admin');
  $summary = sprintf('mode=%s count=%d status=%s %s', $mode, $count, $ok ? 'OK' : 'FAIL', $detail);
  $source = json_encode(['publisher_mode' => $mode], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
  $det = json_encode(['summary' => $summary, 'mode' => $mode, 'count' => $count], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
  $st = $conn->prepare("INSERT INTO site_buy_log(created_at,actor,action,algorithm,window_from,window_to,source_status,countries,detail,ok,error) VALUES(NOW(6),?,'publisher_list_update','publisher_mode_v1',?,?,?,?,?,?,?)");
  $okInt = $ok ? 1 : 0; $err = $ok ? null : substr($detail, 0, 200);
  $st->bind_param('ssssisis', $actor, $from, $to, $source, $count, $det, $okInt, $err);
  $st->execute(); $st->close();
}
