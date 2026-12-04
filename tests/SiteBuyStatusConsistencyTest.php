<?php
declare(strict_types=1);
function sbsc_assert(bool $ok, string $msg): void { if (!$ok) { echo "FAIL {$msg}\n"; exit(1); } }
$s = file_get_contents(__DIR__ . '/../site-tools/campaign-buy-v2.php');
sbsc_assert(is_string($s), 'campaign page exists');
foreach (['kadam-geo-control.php','kgc_decide(','kgc_log_detail(','$activeRids'] as $needle) {
  sbsc_assert(str_contains($s, $needle), 'campaign page has ' . $needle);
}
foreach (['geo_stop','Последняя проверка гео','$lastGeoTick','$stale'] as $needle) {
  sbsc_assert(str_contains($s, $needle), 'campaign page has ' . $needle);
}
sbsc_assert(!str_contains($s, 'kbp_active_bids($overrides, $spendByCc, $cc2rid)'),
  'old spend-based active list removed');
echo "PASS SiteBuyStatusConsistency\n";
