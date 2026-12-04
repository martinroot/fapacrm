<?php
declare(strict_types=1);
function bsw_assert(bool $ok, string $msg): void { if (!$ok) { echo "FAIL {$msg}\n"; exit(1); } }
$s = file_get_contents(__DIR__ . '/../tools/babe-geo-stop-watch.php');
bsw_assert(is_string($s), 'geo stop watch script exists');
foreach (['--apply','stats/extended/bids','site_buy_log','flock','50','profit','custom-reports/data','bind_param','kadam-geo-control.php','kgc_decide(','kgc_off_payload(','kgc_log_detail(','already_off'] as $needle) {
  bsw_assert(str_contains($s, $needle), 'script has ' . $needle);
}
$cron = file_get_contents(__DIR__ . '/../deploy/babe-geo-stop.cron');
bsw_assert(is_string($cron) && str_contains($cron, '/etc/cron.d'), 'cron file exists');
echo "PASS SiteGeoStopWatch\n";
