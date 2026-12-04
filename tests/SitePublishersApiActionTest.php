<?php
declare(strict_types=1);
function pwa_assert(bool $ok, string $msg): void { if (!$ok) { echo "FAIL {$msg}\n"; exit(1); } }
$s = file_get_contents(__DIR__ . '/../site-tools/admin-publishers.php');
pwa_assert(is_string($s), 'publishers page exists');
foreach (['publisher_wl_apply','/campaigns/{id}/update','campaigns/validate',"'sites'", '$newMode = 1', 'isInBlackList','readback','kadamResult','Последний запрос Kadam','publisher_list_update'] as $needle) {
  pwa_assert(str_contains($s, $needle), 'publishers page has ' . $needle);
}
pwa_assert(str_contains($s, 'name="pub[]" value='), 'publisher checkboxes exist');
pwa_assert(str_contains($s, "!empty(\$r['is_candidate']) ? 'checked' : ''"), 'WL candidates are checked by default');
pwa_assert(str_contains($s, 'if (!$blackIds) { foreach ($rows as $rr) if (!empty($rr[\'is_candidate\']))'), 'fallback to WL candidates');
echo "PASS SitePublishersApiAction\n";
