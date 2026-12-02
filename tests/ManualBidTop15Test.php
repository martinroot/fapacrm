<?php
declare(strict_types=1);
function mbt15_ok(bool $ok, string $message): void { if (!$ok) { fwrite(STDERR, "FAIL $message\n"); exit(1); } }
$src = (string)file_get_contents(__DIR__ . '/../pages/manual_bids.php');
mbt15_ok(str_contains($src, "req_str('freq'"), 'impressions per user is restored from URL');
mbt15_ok(str_contains($src, 'effEpm'), 'EPM is adjusted by impressions per user');
mbt15_ok(str_contains($src, 'slice(0, 15)'), 'list is limited to top 15 countries');
mbt15_ok(str_contains($src, 'EPM×freq'), 'table shows adjusted EPM');
mbt15_ok(str_contains($src, 'Макс CPC'), 'table shows max profitable CPC');
mbt15_ok(!str_contains($src, 'id="mbScope"'), 'misleading data-source selector is removed');
mbt15_ok(str_contains($src, 'action=account_geo'), 'list uses the whole MyBid account');
echo "PASS ManualBidTop15\n";
