<?php
declare(strict_types=1);
function sljv_assert(bool $ok, string $msg): void { if (!$ok) { echo "FAIL {$msg}\n"; exit(1); } }
$js = file_get_contents(__DIR__ . '/../site-tools/js-detect.js');
sljv_assert(is_string($js), 'js detector exists');
foreach (['click_id_int', 'window.__cid_int', 'q.get("cid")', 'send("page_view"'] as $needle) {
  sljv_assert(str_contains($js, $needle), 'js detector has ' . $needle);
}
$p = file_get_contents(__DIR__ . '/../site-tools/js-event-proxy.php');
sljv_assert(is_string($p), 'js proxy exists');
foreach (['click_id_int', 'click_id,c1 FROM clicks WHERE id=?', 'page_views=page_views+1', 'liveness_score'] as $needle) {
  sljv_assert(str_contains($p, $needle), 'js proxy has ' . $needle);
}
echo "PASS SiteLead2JsViews\n";
