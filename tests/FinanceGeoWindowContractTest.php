<?php
declare(strict_types=1);
$source = file_get_contents(__DIR__ . '/../pages/finance_geo.php');
function fgw(bool $ok, string $message): void {
  if (!$ok) { fwrite(STDERR, "FAIL $message\n"); exit(1); }
}
fgw(is_string($source) && $source !== '', 'GEO page source readable');
fgw(str_contains($source, 'BuyDataSnapshot::requestedWindow('), 'GEO accepts the explicit finance window');
fgw(str_contains($source, 'name="from"') && str_contains($source, 'name="to"'), 'GEO exposes editable date boundaries');
fgw(str_contains($source, '&from=') && str_contains($source, '&to='), 'GEO snapshot request keeps the displayed window');
fgw(str_contains($source, 'BuyDataSnapshot::resolveCampaignScope'), 'GEO is bound to exact campaign/domain registry scope');
fgw(str_contains($source, "decision.decision !== 'shadow_candidate'"), 'GEO only displays validated shadow decisions from the source-gated ledger');
echo "PASS FinanceGeoWindowContract\n";
