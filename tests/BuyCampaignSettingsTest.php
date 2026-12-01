<?php
declare(strict_types=1);
require_once __DIR__ . '/../lib/BuyCampaignSettings.php';
function bcs(bool $ok, string $message): void {
  if (!$ok) { fwrite(STDERR, "FAIL $message\n"); exit(1); }
}
function bcs_throws(callable $fn, string $message): void {
  try { $fn(); bcs(false, $message); }
  catch (InvalidArgumentException $e) {}
}
$normalized = BuyCampaignSettings::normalizeOverrides([
  'max_loss_usd' => '0.40', 'max_bid_override' => '0.0002',
]);
bcs($normalized === ['max_loss_usd'=>0.4,'max_bid_override'=>0.0002], 'pilot caps normalize to exact numeric values');
$existing = ['max_loss_usd'=>0.4,'max_bid_override'=>0.0002];
bcs(BuyCampaignSettings::normalizeOverrides([], $existing) === $existing, 'omitted caps preserve saved campaign values');
bcs(BuyCampaignSettings::normalizeOverrides(['max_loss_usd'=>'','max_bid_override'=>''], $existing)
    === ['max_loss_usd'=>null,'max_bid_override'=>null], 'explicit blank clears only supplied caps');
bcs_throws(fn()=>BuyCampaignSettings::normalizeOverrides(['max_loss_usd'=>'0']), 'zero loss cap is rejected');
bcs_throws(fn()=>BuyCampaignSettings::normalizeOverrides(['max_bid_override'=>'0.0000']), 'zero bid cap is rejected');
bcs_throws(fn()=>BuyCampaignSettings::normalizeOverrides(['max_bid_override'=>'NaN']), 'non-finite bid cap is rejected');
$updated = BuyCampaignSettings::normalizeOverrides(['max_loss_usd'=>'0.30'], $existing);
bcs($updated === ['max_loss_usd'=>0.3,'max_bid_override'=>0.0002], 'omitted bid cap is preserved while updating loss cap');
echo "PASS BuyCampaignSettings\n";
