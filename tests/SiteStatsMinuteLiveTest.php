<?php
declare(strict_types=1);
function sl_assert(bool $ok, string $msg): void { if (!$ok) { echo "FAIL {$msg}\n"; exit(1); } }
$s = file_get_contents(__DIR__ . '/../site-tools/admin-stats-minute.php');
sl_assert(is_string($s), 'stats minute page exists');
foreach (['live24','Расход Kadam','Доход Сетки','24 HOUR','SUM(COALESCE(cost','SUM(COALESCE(revenue','cumulative','setTimeout','line','table-responsive'] as $needle) {
  sl_assert(str_contains($s, $needle), 'stats minute has ' . $needle);
}
foreach (['stats/extended/bids','campaigns/activate','stats/sites/block','campaigns/{id}/update'] as $bad) {
  sl_assert(!str_contains($s, $bad), 'stats minute has no Kadam write endpoint: ' . $bad);
}
echo "PASS SiteStatsMinuteLive\n";
