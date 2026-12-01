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
  ],
  [
    'US'=>['money'=>3.0,'impressions'=>10000,'clicks'=>100],
    'FR'=>['money'=>0.3,'impressions'=>1000,'clicks'=>10],
  ],
  [
    'US'=>['click_rows'=>105,'visitors'=>150,'js_unique'=>100,'js_pct'=>66.7,'watch10_unique'=>12,'page_views'=>220,'views_user'=>1.5,'cost'=>0.2,'revenue'=>null],
    'CA'=>['click_rows'=>7,'visitors'=>6,'js_unique'=>0,'js_pct'=>0.0,'watch10_unique'=>0,'page_views'=>3,'views_user'=>0.5,'cost'=>0.1,'revenue'=>null],
  ],
  ['coef_cpc'=>0.5,'coef_epm'=>1.0,'max_ads_per_user'=>100,'max_bid'=>0.0215]
);
tsb(isset($rows['US']), 'union contains Kadam and monetization countries');
tsb($rows['US']['recommendation_status'] === 'candidate', 'complete country has a candidate');
tsb(abs($rows['US']['suggested_bid'] - 0.015) < 1e-9, 'bid uses scoped EPC and configured coefficient');
tsb($rows['US']['js_unique'] === 100 && $rows['US']['kadam_clicks'] === 100.0, 'Kadam clicks remain separate from JS IDs');
tsb(isset($rows['CA']) && $rows['CA']['recommendation_status'] === 'insufficient_data', 'missing monetization holds recommendation');
tsb($rows['CA']['suggested_bid'] === null, 'insufficient data never emits minimum bid');
tsb(isset($rows['FR']) && $rows['FR']['recommendation_status'] === 'insufficient_data', 'no tracker coverage holds monetization-only country');
echo "PASS BuySnapshotBuilder\n";
