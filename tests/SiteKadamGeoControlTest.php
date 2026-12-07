<?php
declare(strict_types=1);
require_once __DIR__ . '/../site-tools/kadam-geo-control.php';
function kgc_assert(bool $ok, string $msg): void { if (!$ok) { echo "FAIL {$msg}\n"; exit(1); } }

$d = kgc_decide('LIMIT', true, 50, 0.50, 0.10, 50.0);
kgc_assert($d['status'] === 'LIMIT' && $d['reason'] === 'limit_reached', 'limit reached pauses today');

$d = kgc_decide('LIMIT', true, 50, 0.50, 0.60, 50.0);
kgc_assert($d['status'] === 'LIMIT' && $d['reason'] === 'limit_reached', 'limit reached pauses even when profitable');

$d = kgc_decide('LIMIT', true, 49, 0.50, 0.10, 50.0);
kgc_assert($d['status'] === 'ON' && $d['reason'] === 'ok', 'below limit');

$d = kgc_decide('ON', true, 49, 0.50, 0.40, 50.0);
kgc_assert($d['status'] === 'ON' && $d['reason'] === 'ok', 'ON below limit keeps pouring');

$d = kgc_decide('ON', true, 104, 0.01, 0.0, 50.0);
kgc_assert($d['status'] === 'LIMIT' && $d['reason'] === 'limit_reached', 'ON over limit pauses today');
kgc_assert($d['effective_mode'] === 'LIMIT', 'ON over limit becomes LIMIT mode');

$d = kgc_decide('ON', false, 104, 0.01, 0.0, 50.0);
kgc_assert($d['status'] === 'LIMIT' && $d['reason'] === 'limit_reached', 'Kadam-off geo still shows LIMIT at click limit');

$d = kgc_decide('ON', false, 10, 0.01, 1.00, null);
kgc_assert($d['status'] === 'OFF' && $d['reason'] === 'kadam_inactive', 'not active in Kadam');

$d = kgc_decide('OFF', true, 0, 0.0, 0.0, null);
kgc_assert($d['status'] === 'OFF' && $d['reason'] === 'mode_off', 'mode OFF');

$p = kgc_off_payload(948645, [119, 132]);
kgc_assert($p === ['campaignIds'=>[948645], 'bids'=>[
  ['pathIds'=>[130,119], 'action'=>'off'],
  ['pathIds'=>[130,132], 'action'=>'off'],
]], 'off payload');

$p = kgc_set_payload(948645, 119, 0.0001);
kgc_assert($p['bids'][0]['action'] === 'set' && $p['bids'][0]['bid'] === '0.00010000', 'set payload');
echo "PASS SiteKadamGeoControl\n";
