<?php
declare(strict_types=1);
function sbcs_assert(bool $ok, string $msg): void { if (!$ok) { echo "FAIL {$msg}\n"; exit(1); } }
$s = file_get_contents(__DIR__ . '/../site-tools/campaign-buy-v2.php');
sbcs_assert(is_string($s), 'campaign page exists');
foreach (["'spend_cpc'", "'roi_kadam'", 'Расход CPC', 'ROI CPC', '$clicks * $bid'] as $needle) {
  sbcs_assert(str_contains($s, $needle), 'campaign page has ' . $needle);
}
echo "PASS SiteBuyCpcSpend\n";
