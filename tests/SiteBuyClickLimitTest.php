<?php
declare(strict_types=1);
function bcl_assert(bool $ok, string $msg): void { if (!$ok) { echo "FAIL {$msg}\n"; exit(1); } }
$s = file_get_contents(__DIR__ . '/../site-tools/campaign-buy-v2.php');
bcl_assert(is_string($s), 'campaign page exists');
foreach (['Лимит кликов','Статус сегодня','$clicks >= $clickLimit','click_limit','name="geo_limit[','Статус'] as $needle) {
  bcl_assert(str_contains($s, $needle), 'campaign page has ' . $needle);
}
bcl_assert(!str_contains($s, '<th class="text-end">Лимит $</th>'), 'old USD limit label removed');
echo "PASS SiteBuyClickLimit\n";
