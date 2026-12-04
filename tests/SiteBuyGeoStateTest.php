<?php
declare(strict_types=1);
function bgs_assert(bool $ok, string $msg): void { if (!$ok) { echo "FAIL {$msg}\n"; exit(1); } }
require_once __DIR__ . '/../site-tools/kadam-bid-payload.php';

$s = file_get_contents(__DIR__ . '/../site-tools/campaign-buy-v2.php');
foreach (['geo_state[','[\'OFF\',\'LIMIT\',\'ON\']','kadam_active','b2_geo_state','b2_extended_active','Режим'] as $needle) {
  bgs_assert(str_contains($s, $needle), 'campaign page has ' . $needle);
}
$migration = file_get_contents(__DIR__ . '/../site-tools/buy-geo-state-migration.sql');
bgs_assert(is_string($migration) && str_contains($migration, "DEFAULT 'OFF'"), 'migration defines OFF default');

$active = b2_geo_state('LIMIT', true, 5, 10);
bgs_assert($active === 'ON', 'LIMIT below click limit is ON');
$over = b2_geo_state('LIMIT', true, 10, 10);
bgs_assert($over === 'OFF', 'LIMIT at click limit is OFF');
$off = b2_geo_state('OFF', true, 0, 10);
bgs_assert($off === 'OFF', 'OFF stays off');
$on = b2_geo_state('ON', true, 50, null);
bgs_assert($on === 'ON', 'ON active in Kadam');
$inactive = b2_geo_state('ON', false, 0, null);
bgs_assert($inactive === 'OFF', 'not active in Kadam is OFF');
echo "PASS SiteBuyGeoState\n";
