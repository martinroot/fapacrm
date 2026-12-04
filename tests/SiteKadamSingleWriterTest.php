<?php
declare(strict_types=1);
function ksw_assert(bool $ok, string $msg): void { if (!$ok) { echo "FAIL {$msg}\n"; exit(1); } }
require_once __DIR__ . '/../site-tools/kadam-write-lock.php';
ksw_assert(kadam_api_write_locked() === true, 'write lock is on');

$dir = __DIR__ . '/../site-tools/';
foreach (['campaign-buy-v2.php','admin-countries.php','admin-kadam-campaigns.php','admin-publishers.php'] as $f) {
  $s = file_get_contents($dir . $f);
  ksw_assert(is_string($s), $f . ' exists');
  ksw_assert(str_contains($s, 'kadam-write-lock.php'), $f . ' includes lock');
  $ok = str_contains($s, 'kadam_api_write_locked()') || str_contains($s, 'Kadam API write отключён') || str_contains($s, 'Kadam writes disabled');
  ksw_assert($ok, $f . ' blocks Kadam writes');
}
$debug = file_get_contents($dir . 'admin-kadam-api-debug.php');
ksw_assert(is_string($debug) && !str_contains($debug, 'kadam-write-lock.php'), 'debug page remains writable');
echo "PASS SiteKadamSingleWriter\n";
