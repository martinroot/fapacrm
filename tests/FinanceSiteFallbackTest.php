<?php
declare(strict_types=1);
function ff_assert(bool $ok, string $msg): void { if (!$ok) { echo "FAIL {$msg}\n"; exit(1); } }
$s = file_get_contents(__DIR__ . '/../pages/finance.php');
foreach ([
  'MyBidMcp.php', 'finance_live_site_totals(',  'WHERE ts>=? AND ts<DATE_ADD(?, INTERVAL 1 DAY)',
  "accountRange(", "'tag_id', 'tag_name'", '$rev_by_domain[', '$cost_by[',
  'finance_live_site_totals used', 'cron не запущен',
] as $needle) ff_assert(str_contains($s, $needle), 'finance has ' . $needle);
echo "PASS FinanceSiteFallback\n";
