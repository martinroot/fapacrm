<?php
declare(strict_types=1);
require_once __DIR__ . '/../lib/connectors/MyBidMcp.php';
function mcf(bool $ok, string $message): void {
  if (!$ok) { fwrite(STDERR, "FAIL $message\n"); exit(1); }
}
$cacheDir = __DIR__ . '/../var/cache';
if (!is_dir($cacheDir) && !mkdir($cacheDir, 0770, true) && !is_dir($cacheDir)) { fwrite(STDERR, "FAIL cache dir writable\n"); exit(1); }
$tag = 900000000 + random_int(1, 9000000);
$cases = []; $files = [];
for ($i=0; $i<30; $i++) {
  $from = gmdate('Y-m-d', time() - random_int(1000000, 1500000000)); $to = $from; $dims = ['country'];
  $rangeKey = md5($tag . '|' . $from . '|' . $to . '|' . implode(',', $dims));
  $accountKey = md5('account|' . $from . '|' . $to . '|' . implode(',', ['date','country']));
  $candidates = [
    ['range', $rangeKey, ['rows'=>[], 'totals'=>null, 'row_count'=>0, 'truncated'=>false, 'cached'=>false]],
    ['account', $accountKey, ['rows'=>[], 'totals'=>null, 'row_count'=>0, 'truncated'=>false, 'cached'=>false]],
    ['report', md5($tag . '|' . $from . '|'), ['rows'=>[], 'totals'=>null, 'cached'=>false]],
  ];
  $paths = [
    $cacheDir . '/mybid_mcp_range_' . $rangeKey . '.json',
    $cacheDir . '/mybid_mcp_account_' . $accountKey . '.json',
    $cacheDir . '/mybid_mcp_report_' . md5($tag . '|' . $from . '|') . '.json',
  ];
  if (!file_exists($paths[0]) && !file_exists($paths[1]) && !file_exists($paths[2])) { $cases=$candidates; $files=$paths; break; }
}
if (!$cases) { fwrite(STDERR, "FAIL unique cache fixture path\n"); exit(1); }
try {
  foreach ($cases as $index=>$case) {
    [$kind,$key,$payload] = $case;
    $file = $files[$index];
    file_put_contents($file, json_encode($payload));
    touch($file, time() - 120);
    $expectedFetched = gmdate(DATE_ATOM, filemtime($file));
    $result = $kind === 'range'
      ? MyBidMcp::reportRange($tag,$from,$to,$dims,false)
      : ($kind === 'account' ? MyBidMcp::accountRange($from,$to,['date','country'],false) : MyBidMcp::report($tag,$from,[]));
    mcf(($result['cached'] ?? false) === true, $kind . ' cache hit is reported as cached');
    mcf(($result['fetched_at'] ?? null) === $expectedFetched, $kind . ' preserves cache fetch time');
  }
} finally { foreach ($files as $file) if (is_file($file)) unlink($file); }
echo "PASS MyBidMcpCacheFreshness\n";
