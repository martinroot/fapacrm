<?php
declare(strict_types=1);
require_once __DIR__ . '/../site-tools/roi-color.php';
function srg_assert(bool $ok, string $msg): void { if (!$ok) { echo "FAIL {$msg}\n"; exit(1); } }
$colors = [];
foreach (range(-100, 100, 10) as $roi) $colors[$roi] = b2_roi_color((float)$roi);
$unique = array_unique(array_values($colors));
srg_assert(count($unique) === 21, '21 pastel buckets: 10 red + white + 10 green');
srg_assert($colors[0] === '#ffffff', 'zero is white');
srg_assert($colors[-100][0] === '#' && $colors[100][0] === '#', 'hex colors');
srg_assert(b2_roi_color(-1000) === b2_roi_color(-100), 'red clamped');
srg_assert(b2_roi_color(1000) === b2_roi_color(100), 'green clamped');
srg_assert(b2_roi_color(null) === '#ffffff', 'null is white');
$s = file_get_contents(__DIR__ . '/../site-tools/campaign-buy-v2.php');
srg_assert(str_contains($s, "roi-color.php"), 'campaign page loads roi helper');
srg_assert(str_contains($s, 'b2_roi_color('), 'campaign page colors ROI');
srg_assert(str_contains($s, '$roiTint = b2_roi_color('), 'whole row tinted by ROI');
srg_assert(str_contains($s, '--bs-table-bg:<?=h($roiTint)?>'), 'row uses ROI background variable');
srg_assert(str_contains($s, '<div class="table-responsive mb-4 compact-buy-table">' . "\n" . '  <table class="table table-sm mb-0">'), 'striped rows removed so ROI tint is visible');
srg_assert(str_contains($s, 'b2_status_bg('), 'status column keeps its own coloring');
echo "PASS SiteRoiGradient\n";
