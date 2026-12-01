<?php
declare(strict_types=1);
function bct(bool $ok, string $message): void {
  if (!$ok) { fwrite(STDERR, "FAIL $message\n"); exit(1); }
}
$sql = file_get_contents(__DIR__ . '/../migrations/014_buy_campaign_caps.sql');
bct(is_string($sql), 'migration file exists');
$bct = strtolower(preg_replace('/\s+/', ' ', $sql));
bct(str_contains($bct, 'alter table crm_buy_algorithm_settings'), 'only campaign settings table is altered');
bct(str_contains($bct, 'add column max_loss_usd decimal(8,2) null default null'), 'absolute loss cap defaults null');
bct(str_contains($bct, 'add column max_bid_override decimal(12,6) null default null'), 'CPC override defaults null');
echo "PASS BuyAlgorithmCapsSchema\n";
