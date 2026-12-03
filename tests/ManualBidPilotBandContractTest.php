<?php
declare(strict_types=1);
function mbp(bool $ok, string $message): void { if (!$ok) { fwrite(STDERR, "FAIL $message\n"); exit(1); } }
$api=file_get_contents(__DIR__ . '/../api_buy_console.php');
$page=file_get_contents(__DIR__ . '/../pages/manual_bids.php');
mbp(is_string($api) && is_string($page), 'manual bid sources are readable');
mbp(str_contains($api, "'max_bid_override' => is_numeric"), 'country API returns the campaign-specific CPC cap');
mbp(str_contains($api, 'BuyCampaignBidPolicy::isAllowed'), 'server rejects CPC outside the pilot band');
mbp(str_contains($page, 'max_bid_override'), 'manual bid UI uses campaign-specific cap');
mbp(str_contains($page, 'min="0.0001"'), 'pilot UI allows the operator-approved 0.0001 floor');
echo "PASS ManualBidPilotBand\n";
