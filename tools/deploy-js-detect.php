<?php
declare(strict_types=1);
/**
 * tools/deploy-js-detect.php — идемпотентная раскатка JS-детекта на все live-домены.
 * Режимы: --self-test | --dry-run | --apply --backup-dir=/root/backup-js-detect-<TS>
 * Применять только после бэкапа ad_blocks и прямого подтверждения оператора.
 */
function jsd_valid_db(string $s): bool { return (bool)preg_match('/^[A-Za-z0-9_]+$/', $s); }
function jsd_code(string $path): string { return '<script>' . "\n" . file_get_contents($path) . "\n" . '</script>'; }

$args = [];
foreach (array_slice($argv, 1) as $s) {
  $p = explode('=', ltrim($s, '-'), 2);
  $args[$p[0]] = $p[1] ?? true;
}
if (isset($args['self-test'])) {
  if (!jsd_valid_db('db_velvetflux_click')) exit(1);
  if (jsd_valid_db('db-x;DROP')) exit(1);
  if (!str_contains(jsd_code(__DIR__ . '/../site-tools/js-detect.js'), 'video_watch10')) exit(1);
  echo "PASS js-detect tool\n";
  exit(0);
}
$apply = isset($args['apply']);
$backup = (string)($args['backup-dir'] ?? '');
if ($apply && ($backup === '' || !is_dir($backup))) {
  fwrite(STDERR, "--apply requires existing --backup-dir\n");
  exit(1);
}
$db = new mysqli('localhost', 'root', '', 'fapacrm');
if ($db->connect_error) { fwrite(STDERR, "CRM DB connect failed\n"); exit(1); }
$srcPhp = __DIR__ . '/../site-tools/js-event.php';
$code = jsd_code(__DIR__ . '/../site-tools/js-detect.js');
$esc = str_replace(['\\', "'"], ['\\\\', "''"], $code);
$q = $db->query("SELECT id,domain,db_name FROM crm_domains WHERE status='live' AND db_name<>'' ORDER BY id");
$ok = 0; $skipped = 0;
while ($q && ($d = $q->fetch_assoc())) {
  $dbName = (string)$d['db_name'];
  if (!jsd_valid_db($dbName)) { echo "SKIP bad db $dbName\n"; $skipped++; continue; }
  $root = '/var/www/' . (string)$d['domain'] . '/';
  if (!is_dir($root)) { echo "SKIP no root {$d['domain']}\n"; $skipped++; continue; }
  if (!$apply) { echo "DRY {$d['domain']} -> {$dbName}\n"; continue; }
  copy($srcPhp, $root . 'js-event.php');
  chmod($root . 'js-event.php', 0644);
  $sql = "INSERT INTO `$dbName`.ad_blocks (name,slot,type,code,enabled)
          SELECT 'JS_detect','head','html','$esc',1 FROM DUAL
          WHERE NOT EXISTS (SELECT 1 FROM `$dbName`.ad_blocks WHERE name='JS_detect');
          SET @bid=(SELECT id FROM `$dbName`.ad_blocks WHERE name='JS_detect' LIMIT 1);
          INSERT IGNORE INTO `$dbName`.ad_block_pages (block_id,page_key) VALUES (@bid,'all');";
  file_put_contents($backup . '/' . $dbName . '.sql', $sql);
  if (!$db->multi_query($sql)) { echo "SQL_FAIL {$d['domain']}\n"; $skipped++; continue; }
  do { $db->store_result(); } while ($db->more_results() && $db->next_result());
  $html = (string)@file_get_contents('https://' . $d['domain'] . '/');
  if (str_contains($html, 'js-event.php') && str_contains($html, 'video_watch10')) $ok++;
  else echo "VERIFY_FAIL {$d['domain']}\n";
}
echo ($apply ? 'APPLIED' : 'DRY') . " ok=$ok skipped=$skipped\n";
