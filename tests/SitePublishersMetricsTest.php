<?php
declare(strict_types=1);
function pm_assert(bool $ok, string $msg): void { if (!$ok) { echo "FAIL {$msg}\n"; exit(1); } }

$s = file_get_contents(__DIR__ . '/../site-tools/admin-publishers.php');
pm_assert(is_string($s), 'publishers page exists');
foreach (['js_pct', 'js_clicks', 'page_views', 'js_depth', 'Каждый клик может дать несколько просмотров страниц',
          'update_click_lead2.php', 'cnv_id', 'external_postback', 'justliketool.ru/rtb/postback.php',
          '/stats/sites', '/stats/sites/block', '/stats/sites/unblock', "'zones'"] as $needle) {
  pm_assert(str_contains($s, $needle), 'publishers page has ' . $needle);
}
echo "PASS SitePublishersMetrics\n";
