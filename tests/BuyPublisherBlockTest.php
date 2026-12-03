<?php
declare(strict_types=1);
require_once __DIR__ . '/../lib/BuyPublisherEligibility.php';
function bpbk(bool $ok, string $m): void { if (!$ok) { fwrite(STDERR, "FAIL $m\n"); exit(1); } }
$crit=['block_js_pct'=>70.0,'block_max_depth'=>3.0,'block_min_clicks'=>20];
$base=['source_status'=>'ok','mapping_verified'=>true,'visitors'=>37,'js_pct_exact'=>8.1,'views_user_exact'=>0.0,'bl'=>false];
bpbk(BuyPublisherEligibility::blockDecision($base,$crit)['block']===true,'low JS and low depth publisher is a block candidate');
bpbk(BuyPublisherEligibility::blockDecision(array_merge($base,['js_pct_exact'=>80.0]),$crit)['block']===false,'good JS publisher is not blocked');
bpbk(BuyPublisherEligibility::blockDecision(array_merge($base,['views_user_exact'=>3.5]),$crit)['block']===false,'sufficient depth publisher is not blocked');
bpbk(BuyPublisherEligibility::blockDecision(array_merge($base,['visitors'=>5]),$crit)['block']===false,'small sample is not blocked');
bpbk(BuyPublisherEligibility::blockDecision(array_merge($base,['source_status'=>'partial']),$crit)['block']===false,'incomplete sources are not blocked');
bpbk(BuyPublisherEligibility::blockDecision(array_merge($base,['bl'=>true]),$crit)['block']===false,'already blocked publisher is skipped');
echo "PASS BuyPublisherBlock\n";
