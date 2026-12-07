<?php
declare(strict_types=1);
function sbs_assert(bool $ok, string $msg): void { if (!$ok) { echo "FAIL {$msg}\n"; exit(1); } }
$s = file_get_contents(__DIR__ . '/../site-tools/campaign-buy-v2.php');
sbs_assert(str_contains($s, "\$b['clicks'] <=> \$a['clicks']"), 'sorted by clicks desc');
sbs_assert(!str_contains($s, "\$b['spend'] <=> \$a['spend']"), 'spend sort removed');
sbs_assert(str_contains($s, "'LIMIT'"), 'LIMIT status supported');
sbs_assert(str_contains($s, "'table-warning'"), 'over-limit rows are light yellow');
sbs_assert(str_contains($s, 'bg-warning'), 'LIMIT badge is yellow');
echo "PASS SiteBuySortLimitStyle\n";
