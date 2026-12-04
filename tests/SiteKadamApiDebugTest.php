<?php
declare(strict_types=1);
function ka_assert(bool $ok, string $msg): void { if (!$ok) { echo "FAIL {$msg}\n"; exit(1); } }

$s = file_get_contents(__DIR__ . '/../site-tools/admin-kadam-api-debug.php');
ka_assert(is_string($s), 'kadam api debug page exists');
foreach (['PUT /campaigns/{id}/bid', 'PUT /stats/extended/bids', 'GET /stats/extended/bids',
          'POST /campaigns/validate', 'GET /dictionaries/countries', 'site_buy_log', 'debug_call',
          'off_all_except_sa', 'kadam-bid-payload.php'] as $needle) {
  ka_assert(str_contains($s, $needle), 'debug page has ' . $needle);
}
$shared = file_get_contents(__DIR__ . '/../site-tools/kadam-bid-payload.php');
ka_assert(is_string($shared) && str_contains($shared, "'off'") && str_contains($shared, "'set'") && str_contains($shared, 'pathIds'), 'shared payload has off and set ops');
echo "PASS SiteKadamApiDebug\n";
