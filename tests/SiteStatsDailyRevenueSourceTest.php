<?php
declare(strict_types=1);
function ssdr_assert(bool $ok, string $msg): void { if (!$ok) { echo "FAIL {$msg}\n"; exit(1); } }
$h = file_get_contents(__DIR__ . '/../site-tools/admin-mybid-rest.php');
ssdr_assert(is_string($h) && str_contains($h, 'mybid_rest_revenue_by_date') && str_contains($h, 'date1') && str_contains($h, 'money'), 'rest helper exists');
$s = file_get_contents(__DIR__ . '/../site-tools/admin-stats-daily.php');
foreach (['admin-mybid-rest.php','mybid_rest_revenue_by_date(','$CFG','fallback'] as $needle) {
  ssdr_assert(str_contains($s, $needle), 'stats daily has ' . $needle);
}
echo "PASS SiteStatsDailyRevenueSource\n";
