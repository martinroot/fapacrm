<?php
declare(strict_types=1);
function cg_assert(bool $ok, string $msg): void { if (!$ok) { echo "FAIL {$msg}\n"; exit(1); } }

$s = file_get_contents(__DIR__ . '/../site-tools/admin-countries.php');
cg_assert(is_string($s), 'countries admin page exists');
foreach (['/stats/extended/bids', "'action'=>'off'", 'pathIds', 'IN', '/campaigns/validate', '/campaigns/{id}/update',
          'status РК', 'Спенд сегодня', 'Активных гео', 'CPC средний', 'max_loss_usd', 'min_spend_off', 'roi_stop', 'freq', 'cg_set_status'] as $needle) {
  cg_assert(str_contains($s, $needle), 'countries geo control has ' . $needle);
}
echo "PASS SiteCountriesGeo\n";
