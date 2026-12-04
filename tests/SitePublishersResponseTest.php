<?php
declare(strict_types=1);
function pk_assert(bool $ok, string $msg): void { if (!$ok) { echo "FAIL {$msg}\n"; exit(1); } }
$s = file_get_contents(__DIR__ . '/../site-tools/admin-publishers.php');
pk_assert(is_string($s), 'publishers page exists');
foreach (['pb_blacklist_ids','Последний запрос Kadam','Kadam BL','lastRequest','lastResponse','kadamResult','readback'] as $needle) {
  pk_assert(str_contains($s, $needle), 'publishers page has ' . $needle);
}
echo "PASS SitePublishersResponse\n";
