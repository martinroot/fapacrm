<?php
declare(strict_types=1);
function mbas_ok(bool $ok, string $message): void { if (!$ok) { fwrite(STDERR, "FAIL $message\n"); exit(1); } }
$src = (string)file_get_contents(__DIR__ . '/../pages/manual_bids.php');
mbas_ok(str_contains($src, "req_str('scope'"), 'manual bids reads scope from URL');
mbas_ok(str_contains($src, "id=\"mbScope\""), 'manual bids exposes scope selector');
mbas_ok(str_contains($src, 'action=account_geo'), 'manual bids can load account-wide geo');
mbas_ok(str_contains($src, 'scope='), 'scope is copied into the filter URL');
mbas_ok(str_contains($src, 'r.countries'), 'account rows are aggregated by country');
echo "PASS ManualBidAccountScope\n";
