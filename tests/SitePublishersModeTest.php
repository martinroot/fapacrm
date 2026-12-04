<?php
declare(strict_types=1);
require_once __DIR__ . '/../site-tools/publisher-mode.php';
function pm_assert(bool $ok, string $msg): void { if (!$ok) { echo "FAIL {$msg}\n"; exit(1); } }

pm_assert(pp_mode_value('wl') === 'WL', 'normalize WL');
pm_assert(pp_mode_value('blacklist') === 'BL', 'normalize BL');
pm_assert(pp_mode_value('') === 'WL', 'default WL');

$bl = pp_labels('BL');
$wl = pp_labels('WL');
pm_assert($bl['candidate'] === 'BL' && $bl['cr_op'] === '<' && $bl['badge'] === 'BL', 'BL labels');
pm_assert($wl['candidate'] === 'WL' && $wl['cr_op'] === '>=' && $wl['badge'] === 'WL', 'WL labels');

$row = ['clicks'=>30, 'cr2'=>0.10, 'publisher'=>'1234567890123456'];
pm_assert(pp_is_candidate($row, 'BL', 20, 15.0), 'BL low CR qualifies');
pm_assert(!pp_is_candidate($row, 'WL', 20, 15.0), 'BL row not WL candidate');
$row2 = ['clicks'=>30, 'cr2'=>0.50, 'publisher'=>'1234567890123456'];
pm_assert(pp_is_candidate($row2, 'WL', 20, 15.0), 'WL high CR qualifies');
pm_assert(!pp_is_candidate(['clicks'=>5,'cr2'=>0.01,'publisher'=>'1234567890123456'], 'BL', 20, 15.0), 'min clicks gate');
pm_assert(!pp_is_candidate(['clicks'=>30,'cr2'=>0.01,'publisher'=>'[empty]'], 'BL', 20, 15.0), 'empty publisher rejected');

$helper = file_get_contents(__DIR__ . '/../site-tools/publisher-mode.php');
$s = file_get_contents(__DIR__ . '/../site-tools/admin-publishers.php');
pm_assert(is_string($s), 'publishers page exists');
foreach (['publisher_mode','set_publisher_mode','Кандидатов ','Лог обновлений WL / BL','последние 50','pm_log','publishersLog','WhiteList','BlackList'] as $needle) {
  pm_assert(str_contains($s, $needle), 'publishers page has ' . $needle);
}
pm_assert(str_contains($helper, 'mode=%s') && str_contains($helper, 'status=%s') && str_contains($helper, 'count=%d'), 'log line has mode/count/status');
echo "PASS SitePublishersMode\n";
