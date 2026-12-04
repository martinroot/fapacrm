<?php
declare(strict_types=1);
function sm_assert(bool $ok, string $msg): void { if (!$ok) { echo "FAIL {$msg}\n"; exit(1); } }

$page = file_get_contents(__DIR__ . '/../site-tools/admin-stats-minute.php');
sm_assert(is_string($page), 'minute stats page exists');
foreach (['DATE_FORMAT(ts,', 'COUNT(*) AS clicks', 'COUNT(DISTINCT click_id)', 'page_views', 'График объёма по минутам'] as $needle) {
  sm_assert(str_contains($page, $needle), 'minute stats has ' . $needle);
}
echo "PASS SiteStatsMinute\n";
