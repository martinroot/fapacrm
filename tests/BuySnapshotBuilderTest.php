<?php
declare(strict_types=1);
require_once __DIR__ . '/../lib/BuySnapshotBuilder.php';
function tsb(bool $ok, string $message): void {
  if (!$ok) { fwrite(STDERR, "FAIL $message\n"); exit(1); }
}
$rows = BuySnapshotBuilder::campaignCountries(
  [
    ['cc'=>'US','kid'=>34,'clicks'=>100,'spend'=>2.5,'views'=>5000,'current_bid'=>0.001],
    ['cc'=>'CA','kid'=>36,'clicks'=>10,'spend'=>0.4,'views'=>500,'current_bid'=>0.0005],
    ['cc'=>'MX','kid'=>37,'clicks'=>80,'spend'=>0.5,'views'=>800,'current_bid'=>0.0008],
    ['cc'=>'DE','kid'=>38,'clicks'=>20,'spend'=>0.0,'views'=>200,'current_bid'=>0.0001],
  ],
  [
    'US'=>['money'=>3.0,'impressions'=>10000,'clicks'=>100],
    'FR'=>['money'=>0.3,'impressions'=>1000,'clicks'=>10],
    'MX'=>['money'=>0.4,'impressions'=>2000,'clicks'=>50],
    'DE'=>['money'=>0.3,'impressions'=>1000,'clicks'=>20],
  ],
  [
    'US'=>['click_rows'=>105,'visitors'=>150,'js_unique'=>100,'js_pct'=>66.7,'watch10_unique'=>12,'page_views'=>220,'views_user'=>1.5,'cost'=>0.2,'revenue'=>null],
    'CA'=>['click_rows'=>7,'visitors'=>6,'js_unique'=>0,'js_pct'=>0.0,'watch10_unique'=>0,'page_views'=>3,'views_user'=>0.5,'cost'=>0.1,'revenue'=>null],
    'MX'=>['click_rows'=>55,'visitors'=>50,'js_unique'=>45,'js_pct'=>90.0,'watch10_unique'=>20,'page_views'=>180,'views_user'=>3.6,'cost'=>0.5,'revenue'=>null],
    'DE'=>['click_rows'=>20,'visitors'=>18,'js_unique'=>17,'js_pct'=>94.4,'watch10_unique'=>8,'page_views'=>60,'views_user'=>3.3,'cost'=>0.0,'revenue'=>null],
  ],
  ['coef_cpc'=>0.5,'coef_epm'=>1.0,'max_ads_per_user'=>100,'max_bid'=>0.0215]
);
tsb(isset($rows['US']), 'union contains Kadam and monetization countries');
tsb($rows['US']['recommendation_status'] === 'shadow_candidate', 'complete country is a shadow-only candidate');
tsb(abs($rows['US']['suggested_bid'] - 0.015) < 1e-9, 'bid uses scoped EPC and configured coefficient');
tsb($rows['US']['ads_overload'] === false, 'overload fact is exposed');
tsb($rows['US']['js_unique'] === 100 && $rows['US']['kadam_clicks'] === 100.0, 'Kadam clicks remain separate from JS IDs');
tsb(isset($rows['CA']) && $rows['CA']['recommendation_status'] === 'insufficient_data', 'missing monetization holds recommendation');
tsb($rows['CA']['suggested_bid'] === null, 'insufficient data never emits minimum bid');
tsb(isset($rows['FR']) && $rows['FR']['recommendation_status'] === 'insufficient_data', 'no tracker coverage holds monetization-only country');
tsb(isset($rows['US']['max_profitable_cpc']) && abs($rows['US']['max_profitable_cpc'] - 0.03) < 1e-9, 'country revenue per Kadam click sets conservative break-even CPC');
tsb($rows['MX']['recommendation_status'] === 'insufficient_data' && $rows['MX']['hold_reason'] === 'country_not_profitable', 'negative country profit cannot become a buy candidate');
tsb($rows['MX']['suggested_bid'] === null, 'loss-making country emits no bid');
tsb($rows['DE']['recommendation_status'] === 'insufficient_data' && $rows['DE']['hold_reason'] === 'country_spend_unknown', 'zero Kadam spend is not treated as profitable evidence');
echo "PASS BuySnapshotBuilder\n";
