<?php
declare(strict_types=1);
require_once __DIR__ . '/../lib/connectors/MyBidMcp.php';
require_once __DIR__ . '/../lib/BuySuggest.php';
function t(bool $ok, string $m): void { if (!$ok) { fwrite(STDERR, "FAIL $m\n"); exit(1); } }
$s = BuySuggest::make([
  'money' => 0.30, 'impressions' => 10000, 'clicks' => 100, 'visitors' => 50,
], ['coef_cpc' => 0.5, 'coef_epm' => 1.0, 'max_ads_per_user' => 20, 'max_bid' => 0.0215]);
t(abs($s['epc'] - 0.003) < 1e-9, 'epc = money/clicks');
t(abs($s['epm'] - 0.03) < 1e-9, 'epm = money/impressions*1000');
t((int)$s['ads_per_user'] === 200, 'ads per user');
t($s['ads_overload'] === true, 'ads overload flag');
t(abs($s['cpc_target'] - 0.0015) < 1e-9, 'cpc = epc * 0.5');
t($s['suggested_bid'] > 0.0001 && $s['suggested_bid'] <= 0.0215, 'clamped bid');
t($s['suggested_bid'] < $s['cpc_target'], 'overload reduces bid');
t(BuySuggest::make(['money'=>0,'impressions'=>0,'clicks'=>0,'visitors'=>0], [])['suggested_bid'] === 0.0001, 'minimum bid fallback');
t(BuySuggest::clamp(9.9, 0.0001, 0.0215) === 0.0215, 'clamp high');
t(MyBidMcp::validPeriod(30) === true, 'period 30 ok');
t(MyBidMcp::validPeriod(32) === true, 'period 32 ok');
t(MyBidMcp::validPeriod(33) === false, 'period > 32 rejected');
t(MyBidMcp::validPeriod(0) === false, 'period 0 rejected');
echo "PASS BuySuggest\n";
