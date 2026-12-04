<?php
declare(strict_types=1);
function kb_assert(bool $ok, string $msg): void { if (!$ok) { echo "FAIL {$msg}\n"; exit(1); } }

$s = file_get_contents(__DIR__ . '/../site-tools/admin-kadam-bid-update.php');
kb_assert(is_string($s), 'kadam bid update page exists');
foreach (['/campaigns/{id}/bid', 'bids', 'bid', 'leadCost', 'countries', 'site_buy_log', 'debug_bid_update'] as $needle) {
  kb_assert(str_contains($s, $needle), 'bid update page has ' . $needle);
}
echo "PASS SiteKadamBidUpdate\n";
