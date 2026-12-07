<?php
declare(strict_types=1);
function bgs_assert(bool $ok, string $msg): void { if (!$ok) { echo "FAIL {$msg}\n"; exit(1); } }
require_once __DIR__ . '/../site-tools/kadam-geo-control.php';

$s = file_get_contents(__DIR__ . '/../site-tools/campaign-buy-v2.php');
foreach (['geo_state[','[\'OFF\',\'LIMIT\',\'ON\']','kadam_active','kgc_decide(','b2_extended_active','Режим'] as $needle) {
  bgs_assert(str_contains($s, $needle), 'campaign page has ' . $needle);
}
$migration = file_get_contents(__DIR__ . '/../site-tools/buy-geo-state-migration.sql');
bgs_assert(is_string($migration) && str_contains($migration, "DEFAULT 'OFF'"), 'migration defines OFF default');

$active = kgc_decide('LIMIT', true, 5, 1.0, 2.0, 10.0);
bgs_assert($active['status'] === 'ON', 'LIMIT below click limit is ON');
$over = kgc_decide('LIMIT', true, 10, 1.0, 2.0, 10.0);
bgs_assert($over['status'] === 'LIMIT' && $over['reason'] === 'limit_reached', 'LIMIT at click limit pauses today');
$off = kgc_decide('OFF', true, 0, 0.0, 0.0, null);
bgs_assert($off['status'] === 'OFF', 'OFF stays off');
$on = kgc_decide('ON', true, 50, 1.0, 2.0, null);
bgs_assert($on['status'] === 'ON', 'ON active in Kadam');
$inactive = kgc_decide('ON', false, 0, 0.0, 0.0, null);
bgs_assert($inactive['status'] === 'OFF', 'not active in Kadam is OFF');
echo "PASS SiteBuyGeoState\n";
