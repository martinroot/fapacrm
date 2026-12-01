<?php
declare(strict_types=1);
require_once __DIR__ . '/../lib/BuyPublisherEligibility.php';
function bpe(bool $ok, string $message): void {
  if (!$ok) { fwrite(STDERR, "FAIL $message\n"); exit(1); }
}
$criteria=['min_js_pct'=>15.0,'min_views_user'=>3.0,'max_views_user'=>4.0];
$base=['source_status'=>'ok','mapping_verified'=>true,'js_pct_exact'=>15.01,'views_user_exact'=>3.5,
       'cost_known'=>true,'our_cost'=>0.01,'revenue_known'=>true,'our_revenue'=>0.02];
bpe(BuyPublisherEligibility::evaluate($base,$criteria) === ['eligible'=>true,'reason'=>'profitable_quality_qualified'], 'profitable mapped publisher in range qualifies');
$row=$base; $row['js_pct_exact']=15.0;
bpe(BuyPublisherEligibility::evaluate($row,$criteria)['reason']==='js_not_above_threshold','JS threshold is strict');
$row=$base; $row['views_user_exact']=4.01;
bpe(BuyPublisherEligibility::evaluate($row,$criteria)['reason']==='views_user_out_of_range','views/user upper bound is enforced');
$row=$base; $row['views_user_exact']=2.99;
bpe(BuyPublisherEligibility::evaluate($row,$criteria)['reason']==='views_user_out_of_range','views/user lower bound is enforced');
$row=$base; $row['source_status']='stale';
bpe(BuyPublisherEligibility::evaluate($row,$criteria)['reason']==='source_incomplete','stale source is HOLD');
$row=$base; $row['mapping_verified']=false;
bpe(BuyPublisherEligibility::evaluate($row,$criteria)['reason']==='publisher_mapping_unverified','unmapped publisher is HOLD');
$row=$base; $row['revenue_known']=false;
bpe(BuyPublisherEligibility::evaluate($row,$criteria)['reason']==='profit_unknown','unattributed revenue is HOLD');
$row=$base; $row['our_revenue']=0.01;
bpe(BuyPublisherEligibility::evaluate($row,$criteria)['reason']==='not_profitable','non-positive net profit is rejected');
echo "PASS BuyPublisherEligibility\n";
