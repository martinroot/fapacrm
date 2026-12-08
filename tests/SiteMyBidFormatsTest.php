<?php
declare(strict_types=1);
function smb_assert(bool $ok, string $msg): void { if (!$ok) { echo "FAIL {$msg}\n"; exit(1); } }
$m = file_get_contents(__DIR__ . '/../site-tools/MyBidMcpSite.php');
smb_assert(str_contains($m, 'function tags('), 'MyBid site reader has tags()');
$p = file_get_contents(__DIR__ . '/../site-tools/admin-mybid-stats.php');
foreach ([
  "name=\"tag_id\"", "'adformat'", "'spot_id'", "'spot_name'",
  'Формат', 'Показов', 'Кликов', 'Денег', 'Спотов нет данных',
  'MyBid MCP недоступен', 'tag_name', 'adformats',
] as $needle) smb_assert(str_contains($p, $needle), 'MyBid stats page has ' . $needle);
$d = file_get_contents(__DIR__ . '/../site-tools/cmd-menu-mybid.patch');
smb_assert(str_contains($d, "'mybid_stats'"), 'menu patch registers mybid_stats page');
smb_assert(str_contains($d, "'MyBid'"), 'menu patch adds MyBid group');
echo "PASS SiteMyBidFormats\n";
