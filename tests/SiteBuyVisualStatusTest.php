<?php
declare(strict_types=1);
function sbv_assert(bool $ok, string $msg): void { if (!$ok) { echo "FAIL {$msg}\n"; exit(1); } }
$s = file_get_contents(__DIR__ . '/../site-tools/campaign-buy-v2.php');
sbv_assert(is_string($s), 'campaign page exists');
foreach (['Активные гео','bg-success','bg-warning text-dark','bg-danger','--bs-table-bg:<?=h(b2_status_bg($st))?>','[$campaignId => $extEntries]'] as $needle) {
  sbv_assert(str_contains($s, $needle), 'campaign page has ' . $needle);
}
sbv_assert(str_contains($s, "implode(', ', \$activeCc)"), 'active geo list is rendered');
echo "PASS SiteBuyVisualStatus\n";
