<?php
declare(strict_types=1);
function ssm_assert(bool $ok, string $msg): void { if (!$ok) { echo "FAIL {$msg}\n"; exit(1); } }
$s = file_get_contents(__DIR__ . '/../site-tools/admin-stats-common.php');
ssm_assert(is_string($s), 'stats common exists');
foreach (['stats_money_rows(','SUM(COALESCE(cost','SUM(COALESCE(revenue',"'spend'", "'revenue'", '<th class="text-end">Расход</th>','<th class="text-end">Доход</th>'] as $needle) {
  ssm_assert(str_contains($s, $needle), 'stats common has ' . $needle);
}
echo "PASS SiteStatsMoney\n";
