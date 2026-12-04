<?php
declare(strict_types=1);
function pwa_assert(bool $ok, string $msg): void { if (!$ok) { echo "FAIL {$msg}\n"; exit(1); } }
$s = file_get_contents(__DIR__ . '/../site-tools/admin-publishers.php');
pwa_assert(is_string($s), 'publishers page exists');
foreach (['publisher_wl_apply','/stats/sites/unblock','/stats/sites/block','isInBlackList','readback','kadamResult','Последний запрос Kadam','publisher_list_update'] as $needle) {
  pwa_assert(str_contains($s, $needle), 'publishers page has ' . $needle);
}
pwa_assert(!str_contains($s, 'kadam_api_write_locked() && !kadam_api_write_locked()'), 'no double lock');
echo "PASS SitePublishersApiAction\n";
