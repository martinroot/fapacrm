<?php
declare(strict_types=1);
function mbflu_ok(bool $ok, string $message): void { if (!$ok) { fwrite(STDERR, "FAIL $message\n"); exit(1); } }
$src = (string)file_get_contents(__DIR__ . '/../pages/manual_bids.php');
mbflu_ok(str_contains($src, 'mbReloadWithFilter'), 'manual bids has filter URL reload function');
mbflu_ok(str_contains($src, 'Перезагрузить по фильтру'), 'manual bids has filter reload button');
mbflu_ok(str_contains($src, "req_str('min_epm'"), 'manual bids reads min_epm from URL');
mbflu_ok(str_contains($src, "req_str('sort'"), 'manual bids reads sort from URL');
mbflu_ok(str_contains($src, "req_str('bulk_cpc'"), 'manual bids reads bulk_cpc from URL');
mbflu_ok(str_contains($src, 'min_epm=') && str_contains($src, 'sort=') && str_contains($src, 'bulk_cpc='), 'filter URL carries all controls');
mbflu_ok(str_contains($src, 'максимум EPM'), 'empty state explains why filter hides rows');
echo "PASS ManualBidFilterUrl\n";
