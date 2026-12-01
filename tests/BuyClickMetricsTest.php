<?php
declare(strict_types=1);
require_once __DIR__ . '/../lib/BuyClickMetrics.php';
function tcm(bool $ok, string $message): void {
  if (!$ok) { fwrite(STDERR, "FAIL $message\n"); exit(1); }
}
$rows = [
  ['cc'=>'us','click_id'=>'a1','js'=>1,'page_views'=>2,'watch10'=>1,'watch_sec'=>12,'cost'=>0.01,'revenue'=>0.03],
  ['cc'=>'US','click_id'=>'a1','js'=>1,'page_views'=>2,'watch10'=>1,'watch_sec'=>12,'cost'=>0.01,'revenue'=>0.03],
  ['cc'=>'US','click_id'=>'a2','js'=>0,'page_views'=>1,'watch10'=>0,'watch_sec'=>0,'cost'=>0.02,'revenue'=>null],
  ['cc'=>'RU','click_id'=>'b1','js'=>1,'page_views'=>4,'watch10'=>1,'watch_sec'=>15,'cost'=>0.04,'revenue'=>0.08],
  ['cc'=>'US','click_id'=>'','js'=>1,'page_views'=>99,'watch10'=>1,'watch_sec'=>20,'cost'=>9,'revenue'=>9],
];
$m = BuyClickMetrics::byCountry($rows);
tcm($m['US']['click_rows'] === 3, 'raw click rows remain diagnostic only');
tcm($m['US']['visitors'] === 2, 'deduplicate unique IDs by country');
tcm($m['US']['js_unique'] === 1, 'JS unique subset by ID');
tcm($m['US']['js_pct'] === 50.0, 'JS percent uses unique IDs');
tcm($m['US']['watch10_unique'] === 1, '10s+ unique IDs');
tcm($m['US']['page_views'] === 3, 'pageviews deduplicated by click id');
tcm($m['US']['views_user'] === 1.5, 'views per click-id visitor');
tcm(abs($m['US']['cost'] - 0.03) < 0.000001, 'money does not multiply duplicate click rows');
tcm($m['RU']['visitors'] === 1 && $m['RU']['js_unique'] === 1, 'separate country aggregate');
tcm(abs($m['RU']['revenue'] - 0.08) < 0.000001, 'direct click revenue retained');
echo "PASS BuyClickMetrics\n";
