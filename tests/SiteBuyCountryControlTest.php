<?php
declare(strict_types=1);
require_once __DIR__ . '/../site-tools/kadam-bid-payload.php';
function kbp_assert(bool $ok, string $msg): void { if (!$ok) { echo "FAIL {$msg}\n"; exit(1); } }

$p = kbp_payload(948645, [1,3,119,132], [119=>['bid'=>0.0001]]);
kbp_assert($p['campaignIds'] === [948645], 'campaign scope');
kbp_assert(count($p['bids']) === 2, 'two bid ops');
kbp_assert($p['bids'][0]['action'] === 'off', 'first op off');
kbp_assert($p['bids'][0]['pathIds'] === [130,1,130,3,130,132], 'off pathIds are slice pairs');
kbp_assert($p['bids'][1] === ['pathIds'=>[130,119],'action'=>'set','mode'=>'fixed','bid'=>'0.00010000'], 'second op set SA bid');
kbp_assert(str_contains(json_encode($p), '130'), 'payload contains country slice');

$active = kbp_active_bids(
  ['SA'=>['bid'=>0.0001,'spend_limit'=>null], 'EG'=>['bid'=>0.0001,'spend_limit'=>0.10]],
  ['EG'=>0.20],
  ['SA'=>119,'EG'=>131,'IN'=>44]
);
kbp_assert(array_keys($active) === [119], 'only SA active; limit and off excluded');

$s = file_get_contents(__DIR__ . '/../site-tools/campaign-buy-v2.php');
kbp_assert(is_string($s), 'campaign page exists');
foreach (['geo_cc','geo_state','geo_limit','geo_bid','apply_country_payload','Последние 5','kadam-bid-payload.php'] as $needle) {
  kbp_assert(str_contains($s, $needle), 'campaign page has ' . $needle);
}
echo "PASS SiteBuyCountryControl\n";
