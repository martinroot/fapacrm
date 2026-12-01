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
t(count(BuySuggest::accountRows([
  ['date'=>'2026-12-01','cc'=>'US','money'=>1.0,'impressions'=>1000,'clicks'=>10],
  ['date'=>'2026-12-01','cc'=>'RU','money'=>0.5,'impressions'=>0,'clicks'=>1],
  ['date'=>'2026-12-01','cc'=>'DE','money'=>0.2,'impressions'=>100,'clicks'=>2],
  ['date'=>'2026-12-01','cc'=>'FR','money'=>0,'impressions'=>100,'clicks'=>2],
], 0)) === 3, 'revenue rows kept, zero revenue dropped');
t(BuySuggest::accountRows([['date'=>'x','cc'=>'RU','money'=>0.5,'impressions'=>0,'clicks'=>1]], 0)[0]['epm'] === null, 'epm unknown without impressions');
$ar = BuySuggest::accountRows([
  ['date'=>'2026-12-01','cc'=>'US','money'=>1.0,'impressions'=>1000,'clicks'=>10],
  ['date'=>'2026-12-01','cc'=>'DE','money'=>0.2,'impressions'=>100,'clicks'=>2],
], 0);
t($ar[0]['cc'] === 'US', 'sorted by impressions desc');
t(count(BuySuggest::accountRows([
  ['date'=>'x','cc'=>'US','money'=>1.0,'impressions'=>1000,'clicks'=>10],
  ['date'=>'x','cc'=>'DE','money'=>0.001,'impressions'=>1000,'clicks'=>1],
], 0.5)) === 1, 'min EPM filter');
t(abs(BuySuggest::accountRows([['date'=>'x','cc'=>'US','money'=>1.0,'impressions'=>1000,'clicks'=>10]], 0)[0]['epm'] - 1.0) < 1e-9, 'epm field');
t(abs(BuySuggest::bidFromEpc(0.01) - 0.005) < 1e-9, 'bid = epc/2');
t(BuySuggest::bidFromEpc(0.0001) === 0.0001, 'bid floor');
t(BuySuggest::bidFromEpc(1.0) === 0.0215, 'bid cap');
t(abs(BuySuggest::accountRows([['date'=>'x','cc'=>'US','money'=>1.0,'impressions'=>1000,'clicks'=>100,'epc'=>0.01]], 0)[0]['suggested_bid'] - 0.005) < 1e-9, 'row suggested bid');
t(count(BuySuggest::dailyRows([
  ['date'=>'2026-12-01','cc'=>'US','money'=>1.0,'impressions'=>1000,'clicks'=>10],
  ['date'=>'2026-12-01','cc'=>'DE','money'=>0.5,'impressions'=>500,'clicks'=>5],
  ['date'=>'2026-11-30','cc'=>'US','money'=>0.2,'impressions'=>200,'clicks'=>2],
  ['date'=>'','cc'=>'XX','money'=>9,'impressions'=>9,'clicks'=>9],
])) === 2, 'daily groups');
$dr = BuySuggest::dailyRows([
  ['date'=>'2026-12-01','cc'=>'US','money'=>1.0,'impressions'=>1000,'clicks'=>10],
  ['date'=>'2026-12-01','cc'=>'DE','money'=>0.5,'impressions'=>500,'clicks'=>5],
  ['date'=>'2026-11-30','cc'=>'US','money'=>0.2,'impressions'=>200,'clicks'=>2],
]);
t($dr[0]['date'] === '2026-12-01', 'daily sorted desc');
t((int)$dr[0]['impressions'] === 1500 && abs($dr[0]['money'] - 1.5) < 1e-9, 'daily sums');
t((int)$dr[0]['countries'] === 2, 'daily country count');
t(abs($dr[0]['epm'] - 1.0) < 1e-9, 'daily epm');
t(count(BuySuggest::countryRows([
  ['date'=>'2026-12-01','cc'=>'US','money'=>1.0,'impressions'=>1000,'clicks'=>10,'epc'=>0.1],
  ['date'=>'2026-11-30','cc'=>'US','money'=>0.5,'impressions'=>500,'clicks'=>5,'epc'=>0.1],
  ['date'=>'2026-12-01','cc'=>'DE','money'=>0.2,'impressions'=>100,'clicks'=>2,'epc'=>0.1],
])) === 2, 'one row per country');
t(count(BuySuggest::countryRows([
  ['date'=>'x','cc'=>'US','money'=>1.0,'impressions'=>1000,'clicks'=>10],
  ['date'=>'x','cc'=>'FR','money'=>0,'impressions'=>100,'clicks'=>2],
])) === 1, 'country with no revenue dropped');
$cr = BuySuggest::countryRows([
  ['date'=>'2026-12-01','cc'=>'US','money'=>1.0,'impressions'=>1000,'clicks'=>10,'epc'=>0.1],
  ['date'=>'2026-11-30','cc'=>'US','money'=>0.5,'impressions'=>500,'clicks'=>5,'epc'=>0.1],
  ['date'=>'2026-12-01','cc'=>'DE','money'=>0.2,'impressions'=>100,'clicks'=>2,'epc'=>0.1],
]);
t($cr[0]['cc'] === 'US' && (int)$cr[0]['impressions'] === 1500 && (int)$cr[0]['days'] === 2, 'country sums');
t(abs($cr[0]['epm'] - 1.0) < 1e-9 && abs($cr[0]['suggested_bid'] - 0.0215) < 1e-9, 'country metrics');
t(count(BuySuggest::manualBidGroups([
  ['cc'=>'US','cpc'=>0.0002], ['cc'=>'DE','cpc'=>0], ['cc'=>'FR','cpc'=>0.00005],
], 0.0215)['groups']) === 2, 'zero cpc skipped');
$mb = BuySuggest::manualBidGroups([
  ['cc'=>'US','cpc'=>0.0002], ['cc'=>'DE','cpc'=>0], ['cc'=>'FR','cpc'=>0.00005],
], 0.0215);
t(isset($mb['groups']['0.0001']) && in_array('FR', $mb['groups']['0.0001'], true), 'cpc clamped to min');
t(count($mb['skipped']) === 1, 'skipped listed');
t(MyBidMcp::validPeriod(30) === true, 'period 30 ok');
t(MyBidMcp::validPeriod(32) === true, 'period 32 ok');
t(MyBidMcp::validPeriod(33) === false, 'period > 32 rejected');
t(MyBidMcp::validPeriod(0) === false, 'period 0 rejected');
echo "PASS BuySuggest\n";
