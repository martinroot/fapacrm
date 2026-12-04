<?php
declare(strict_types=1);
function sbh_ok(bool $ok, string $m): void { if (!$ok) { fwrite(STDERR, "FAIL $m\n"); exit(1); } }
$js = (string)file_get_contents(__DIR__ . '/../site-tools/js-detect.js');
$php = (string)file_get_contents(__DIR__ . '/../site-tools/js-event.php');
$central = (string)file_get_contents(__DIR__ . '/../site-tools/js-event-central.php');
sbh_ok(str_contains($js, '"behavior"') || str_contains($js, "'behavior'"), 'JS emits behavior events');
sbh_ok(str_contains($js, 'scrollY') && str_contains($js, 'scrollHeight'), 'JS tracks scroll depth');
sbh_ok(str_contains($js, 'visibilityState'), 'JS tracks active visible time');
sbh_ok(str_contains($js, 'page_view'), 'JS increments page views per loaded page');
sbh_ok(str_contains($php, "'behavior'"), 'receiver accepts behavior events');
sbh_ok(str_contains($php, 'scroll_max') && str_contains($php, 'active_sec'), 'receiver stores scroll and active time in clicks');
sbh_ok(str_contains($php, 'liveness_score'), 'receiver computes liveness score in clicks');
sbh_ok(str_contains($central, "'behavior'") && str_contains($central, 'liveness_score'), 'central receiver stores behavior and liveness');
echo "PASS SiteBehaviorTracking\n";
