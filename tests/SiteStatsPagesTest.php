<?php
declare(strict_types=1);
function ss_assert(bool $ok, string $msg): void { if (!$ok) { echo "FAIL {$msg}\n"; exit(1); } }

$common = file_get_contents(__DIR__ . '/../site-tools/admin-stats-common.php');
ss_assert(is_string($common), 'stats common module exists');
foreach (['COUNT(DISTINCT click_id)', 'SUM(COALESCE(page_views,0))', 'SUM(COALESCE(watch10,0))', 'js_pct', 'depth', 'label'] as $needle) {
  ss_assert(str_contains($common, $needle), 'stats common has ' . $needle);
}

$daily = file_get_contents(__DIR__ . '/../site-tools/admin-stats-daily.php');
ss_assert(is_string($daily) && str_contains($daily, "'day'"), 'daily stats page exists');

$geo = file_get_contents(__DIR__ . '/../site-tools/admin-stats-countries.php');
ss_assert(is_string($geo) && str_contains($geo, "'country'"), 'country stats page exists');

echo "PASS SiteStatsPages\n";
