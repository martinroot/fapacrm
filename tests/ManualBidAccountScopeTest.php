<?php
declare(strict_types=1);
function mbas_ok(bool $ok, string $message): void { if (!$ok) { fwrite(STDERR, "FAIL $message\n"); exit(1); } }
$src = (string)file_get_contents(__DIR__ . '/../pages/manual_bids.php');
mbas_ok(str_contains($src, 'action=account_geo'), 'manual bids uses account-wide geo');
mbas_ok(str_contains($src, "req_str('freq'"), 'manual bids restores impressions per user from URL');
mbas_ok(str_contains($src, "mbApplyCid"), 'apply target is shown explicitly');
mbas_ok(str_contains($src, "'&campaign_id=' +"), 'apply remains bound to the selected campaign');
mbas_ok(str_contains($src, 'slice(0, 15)'), 'account geo list is limited to top 15');
echo "PASS ManualBidAccountScope\n";
