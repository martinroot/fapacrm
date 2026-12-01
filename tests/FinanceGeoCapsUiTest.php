<?php
declare(strict_types=1);
function fgct(bool $ok, string $message): void { if (!$ok) { fwrite(STDERR, "FAIL $message\n"); exit(1); } }
$source=file_get_contents(__DIR__ . '/../pages/finance_geo.php');
fgct(is_string($source), 'GEO source is readable');
fgct(str_contains($source, 'name="max_loss_usd"'), 'GEO exposes absolute net-loss setting');
fgct(str_contains($source, 'name="max_bid_override"'), 'GEO exposes campaign CPC cap');
fgct(str_contains($source, "fd.set('action', 'save_algorithm')"), 'cap form submits through the audited API');
fgct(str_contains($source, 'CPC пилота: строго') && str_contains($source, '≤0.0002'), 'GEO explains the pilot band');
fgct(!str_contains($source, "/var/lib/kadam-buy-guard-v1.json"), 'GEO does not claim another guard state for this campaign');
echo "PASS FinanceGeoCapsUi\n";
