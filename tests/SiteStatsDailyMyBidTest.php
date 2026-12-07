<?php
declare(strict_types=1);
function ssda_assert(bool $ok, string $msg): void { if (!$ok) { echo "FAIL {$msg}\n"; exit(1); } }
$s = file_get_contents(__DIR__ . '/../site-tools/admin-stats-daily.php');
ssda_assert(is_string($s), 'stats daily page exists');
foreach (['MyBidMcpSite.php','MyBidMcpSite::range(',"['date']",'$revenueByDate','revenue','fallback'] as $needle) {
  ssda_assert(str_contains($s, $needle), 'stats daily has ' . $needle);
}
echo "PASS SiteStatsDailyMyBid\n";
