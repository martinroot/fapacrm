<?php
declare(strict_types=1);
$source = file_get_contents(__DIR__ . '/../api_buy_console.php');
function absf(bool $ok, string $message): void {
  if (!$ok) { fwrite(STDERR, "FAIL $message\n"); exit(1); }
}
$start = strpos($source, 'if ($action === \'account_geo\')');
$end = strpos($source, 'if ($action === \'publisher_filter_get\')', $start === false ? 0 : $start);
$segment = $start !== false && $end !== false ? substr($source, $start, $end - $start) : '';
absf($segment !== '', 'account GEO route located');
absf(str_contains($segment, 'MYBID_REPORT_FAILED') && str_contains($segment, "'status'=>'error'"), 'account report failure is explicit source error, not a page crash');
echo "PASS AccountGeoSourceFailure\n";
