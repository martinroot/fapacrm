<?php
declare(strict_types=1);
function fgml_ok(bool $ok, string $message): void { if (!$ok) { fwrite(STDERR, "FAIL $message\n"); exit(1); } }
$source = (string)file_get_contents(__DIR__ . '/../pages/finance_geo.php');
fgml_ok(str_contains($source, 'menu.php?page=manual_bids&domain_id='), 'manual bid link has domain_id');
fgml_ok(str_contains($source, '&campaign_id='), 'manual bid link has campaign_id');
fgml_ok(str_contains($source, '&from='), 'manual bid link has from');
fgml_ok(str_contains($source, '&to='), 'manual bid link has to');
fgml_ok(!str_contains($source, 'href="menu.php?page=manual_bids"'), 'no bare manual bid link');
echo "PASS FinanceGeoManualBidLink\n";
