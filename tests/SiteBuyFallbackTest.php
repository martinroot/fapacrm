<?php
declare(strict_types=1);
function sbf_assert(bool $ok, string $msg): void { if (!$ok) { echo "FAIL {$msg}\n"; exit(1); } }
$s = file_get_contents(__DIR__ . '/../site-tools/campaign-buy-v2.php');
sbf_assert(is_string($s), 'campaign page exists');
foreach (['b2_local_today(','fallback_local','Kadam API недоступен','degraded','CURLOPT_TIMEOUT => 12','CURLOPT_CONNECTTIMEOUT => 5'] as $needle) {
  sbf_assert(str_contains($s, $needle), 'campaign page has ' . $needle);
}
sbf_assert(!str_contains($s, 'CURLOPT_TIMEOUT => 60'), 'long API timeout removed');
echo "PASS SiteBuyFallback\n";
