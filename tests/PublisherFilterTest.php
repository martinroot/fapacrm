<?php
declare(strict_types=1);
require_once __DIR__ . '/../lib/PublisherFilter.php';
function t(bool $ok, string $m): void { if (!$ok) { fwrite(STDERR, "FAIL $m\n"); exit(1); } }
$c = PublisherFilter::defaults();
$c['min_clicks'] = 100; $c['min_js_pct'] = 10; $c['max_roi_pct'] = -20;
t(PublisherFilter::fails(['k_clicks'=>200,'k_roi'=>5,'js_pct'=>25], $c) === [], 'pass row');
t(PublisherFilter::fails(['k_clicks'=>50,'k_roi'=>-30,'js_pct'=>1], $c) === ['мало кликов','ROI ниже порога','JS ниже порога'], 'fail reasons');
$c2 = PublisherFilter::defaults(); $c2['blacklist_only'] = 1;
t(count(PublisherFilter::fails(['bl'=>0], $c2)) === 1, 'blacklist only');
echo "PASS PublisherFilter\n";
