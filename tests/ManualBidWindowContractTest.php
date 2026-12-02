<?php
declare(strict_types=1);
$source = file_get_contents(__DIR__ . '/../pages/manual_bids.php');
function mbw(bool $ok, string $message): void {
  if (!$ok) { fwrite(STDERR, "FAIL $message\n"); exit(1); }
}
mbw(is_string($source) && $source !== '', 'manual bids source readable');
mbw(str_contains($source, 'BuyDataSnapshot::requestedWindow('), 'manual bids use shared explicit window');
mbw(str_contains($source, 'id="mbFrom"') && str_contains($source, 'id="mbTo"'), 'manual bids expose exact date range');
mbw(str_contains($source, "'&from=' +") && str_contains($source, "'&to=' +"), 'manual snapshot request sends same range');
mbw(str_contains($source, 'req_int(\'campaign_id\''), 'campaign selection can be restored from Finance/GEO link');
mbw(str_contains($source, "req_str('scope'") && str_contains($source, 'action=account_geo'), 'account aggregate used only in explicit scope mode');
mbw(str_contains($source, "'&campaign_id=' +"), 'apply remains bound to the selected campaign');
echo "PASS ManualBidWindowContract\n";
