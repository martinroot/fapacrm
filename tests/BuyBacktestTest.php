<?php
declare(strict_types=1);
require_once __DIR__ . '/../lib/BuyBacktest.php';
function bbt(bool $ok,string $message): void { if(!$ok){fwrite(STDERR,"FAIL $message\n");exit(1);} }
function decision(string $state='applied', string $type='shadow_candidate'): array {
  return ['idempotency_key'=>str_repeat('a',64),'algorithm_version'=>'buy-heuristic-v1','decision'=>$type,
          'applied_state'=>$state,'scope'=>['type'=>'campaign','domain_id'=>57,'campaign_id'=>955006,'country_cc'=>'US'],
          'window'=>['from'=>'2026-11-25','to_exclusive'=>'2026-12-02','timezone'=>'UTC+03:00']];
}
function outcome(string $from='2026-12-02', ?string $key=null): array {
  return ['decision_key'=>$key??str_repeat('a',64),'status'=>'complete',
          'scope'=>['type'=>'campaign','domain_id'=>57,'campaign_id'=>955006,'country_cc'=>'US'],
          'window'=>['from'=>$from,'to_exclusive'=>'2026-12-09','timezone'=>'UTC+03:00'],
          'sources'=>['kadam'=>['status'=>'ok','fetched_at'=>'2026-12-09T00:00:00Z','coverage'=>1.0],
                      'mybid'=>['status'=>'ok','fetched_at'=>'2026-12-09T00:00:00Z','coverage'=>1.0],
                      'clicks'=>['status'=>'ok','fetched_at'=>'2026-12-09T00:00:00Z','coverage'=>1.0]],
          'metrics'=>['spend'=>0.4,'revenue'=>0.6,'profit'=>0.2]];
}
bbt(method_exists(BuyBacktest::class,'walkForward'),'walk-forward evaluator exists');
$score=BuyBacktest::walkForward([['decision'=>decision(),'outcome'=>outcome()]]);
bbt($score['status']==='evaluated' && $score['complete_outcomes']===1,'applied decision with future complete outcome is scored');
bbt($score['spend']===0.4 && $score['revenue']===0.6,'scored totals come from realized outcomes');
bbt(abs($score['roi_pct']-((0.6-0.4)/0.4*100))<0.0001,'ROI is derived from realized totals');
$leak=BuyBacktest::walkForward([['decision'=>decision(),'outcome'=>outcome('2026-12-01')]]);
bbt($leak['complete_outcomes']===0 && $leak['leakage_rejected']===1,'overlapping/future-leaking outcome is rejected');
$wrongScope=outcome(); $wrongScope['scope']['domain_id']=58;
$wrong=BuyBacktest::walkForward([['decision'=>decision(),'outcome'=>$wrongScope]]);
bbt($wrong['complete_outcomes']===0 && $wrong['leakage_rejected']===1,'cross-domain outcome is rejected');
$missing=outcome(); $missing['sources']['mybid']['status']='missing';
$incomplete=BuyBacktest::walkForward([['decision'=>decision(),'outcome'=>$missing]]);
bbt($incomplete['complete_outcomes']===0 && $incomplete['incomplete_outcomes']===1,'outcome with missing source is not scored');
$shadow=BuyBacktest::walkForward([['decision'=>decision('not_applied'),'outcome'=>outcome()]]);
bbt($shadow['status']==='insufficient_data' && $shadow['counterfactual_unavailable']===1,'unapplied shadow outcome is not claimed as strategy performance');
$hold=BuyBacktest::walkForward([['decision'=>decision('not_applied','hold'),'outcome'=>outcome()]]);
bbt($hold['hold_decisions']===1 && $hold['complete_outcomes']===0,'HOLD decision is not treated as a candidate');
echo "PASS BuyBacktest\n";
