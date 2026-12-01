<?php
declare(strict_types=1);
require_once __DIR__ . '/../lib/PublisherMetrics.php';
function tpm(bool $ok, string $message): void
{
  if (!$ok) { fwrite(STDERR, "FAIL $message\n"); exit(1); }
}
$rows = [
  ['c1'=>'101','click_id'=>'a1','js'=>1,'page_views'=>2,'watch10'=>1,'watch_sec'=>12,'cost'=>0.01,'revenue'=>0.03],
  // Duplicate tracker row for the same click: flags and money must not double.
  ['c1'=>'101','click_id'=>'a1','js'=>1,'page_views'=>2,'watch10'=>1,'watch_sec'=>12,'cost'=>0.01,'revenue'=>0.03],
  ['c1'=>'101','click_id'=>'a2','js'=>0,'page_views'=>1,'watch10'=>0,'watch_sec'=>0,'cost'=>0.02,'revenue'=>null],
  ['c1'=>'101','click_id'=>'a3','js'=>1,'page_views'=>3,'watch10'=>0,'watch_sec'=>0,'cost'=>0.03,'revenue'=>null],
  ['c1'=>'202','click_id'=>'a1','js'=>1,'page_views'=>5,'watch10'=>0,'watch_sec'=>0,'cost'=>0.04,'revenue'=>0.08],
  ['c1'=>'404','click_id'=>'b1','js'=>1,'page_views'=>3,'watch10'=>0,'watch_sec'=>0,'cost'=>0.001,'revenue'=>0.003],
  ['c1'=>'404','click_id'=>'b2','js'=>1,'page_views'=>3,'watch10'=>0,'watch_sec'=>0,'cost'=>null,'revenue'=>0.003],
  ['c1'=>'101','click_id'=>'','js'=>1,'page_views'=>99,'watch10'=>1,'watch_sec'=>20,'cost'=>9,'revenue'=>9],
];
$m = PublisherMetrics::byPublisher($rows);
tpm($m['101']['visitors'] === 3, 'unique click ids counted once per publisher');
tpm($m['101']['js_unique'] === 2, 'JS-confirmed unique click ids');
tpm($m['101']['js_pct'] === 66.7, 'JS percent uses unique JS over unique visitors');
tpm(abs((float)$m['101']['js_pct_exact'] - (2 / 3 * 100)) < 0.000001, 'exact JS ratio is retained for eligibility');
tpm($m['101']['watch10_unique'] === 1, '10s+ counts unique click ids');
tpm($m['101']['page_views'] === 6, 'views use deduplicated click rows');
tpm($m['101']['views_user'] === 2.0, 'views per unique visitor');
tpm(abs((float)$m['101']['views_user_exact'] - 2.0) < 0.000001, 'exact views per user is retained for eligibility');
tpm(abs($m['101']['our_cost'] - 0.06) < 0.000001, 'our cost not doubled for repeated click id');
tpm($m['101']['our_revenue'] === null && $m['101']['revenue_known'] === false, 'partial publisher revenue is unknown rather than a partial positive sum');
tpm($m['202']['visitors'] === 1, 'same click id is scoped to publisher');
tpm($m['202']['our_revenue'] === 0.08, 'direct revenue is publisher-attributed');
tpm($m['202']['revenue_known'] === true, 'fully covered publisher revenue marked known');
tpm($m['404']['cost_known'] === false && $m['404']['our_cost'] === null, 'partial publisher cost is unknown rather than a partial sum');
tpm($m['404']['revenue_known'] === true && abs($m['404']['our_revenue'] - 0.006) < 0.000001, 'fully known publisher revenue remains available');
tpm(!isset($m['303']), 'unattributed publisher does not get fabricated revenue');
$empty = PublisherMetrics::byPublisher([['c1'=>'303','click_id'=>'','js'=>1,'page_views'=>4,'watch10'=>1,'cost'=>0.5,'revenue'=>null]]);
tpm($empty['303']['visitors'] === 0 && $empty['303']['views_user'] === null, 'empty click ids are not visitors');
tpm($empty['303']['our_revenue'] === null && !$empty['303']['revenue_known'], 'missing revenue is unknown, not fabricated zero');
echo "PASS PublisherMetrics\n";
