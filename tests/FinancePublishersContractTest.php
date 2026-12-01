<?php
declare(strict_types=1);
$source = file_get_contents(__DIR__ . '/../pages/finance_publishers.php');
function fpc(bool $ok, string $message): void {
  if (!$ok) { fwrite(STDERR, "FAIL $message\n"); exit(1); }
}
fpc(is_string($source) && $source !== '', 'publisher page source readable');
fpc(str_contains($source, 'BuyDataSnapshot::requestedWindow(') && str_contains($source, 'UTC+03:00'), 'publisher window is explicit UTC+03 and accepts a shared range');
fpc(str_contains($source, 'name="from"') && str_contains($source, 'name="to"'), 'publisher exposes exact window inputs');
fpc(str_contains($source, 'BuyDataSnapshot::resolveCampaignScope'), 'publisher page resolves exact campaign/domain pair');
fpc(str_contains($source, 'BuyDataSnapshot::epochWindow($window)'), 'clicks use canonical half-open window');
fpc(!str_contains($source, 'UTC_DATE()'), 'no server-timezone-dependent click query');
fpc(str_contains($source, 'timezoneOffsetHours($window[\'timezone\'])'), 'Kadam stats timezone matches canonical window');
echo "PASS FinancePublishersContract\n";
