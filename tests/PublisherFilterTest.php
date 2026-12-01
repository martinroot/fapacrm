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
$c3 = PublisherFilter::defaults(); $c3['max_roi_pct'] = -20;
t(PublisherFilter::fails(['roi'=>-25], $c3) === ['ROI ниже порога'], 'live publisher row roi field is respected');
$c4 = PublisherFilter::defaults(); $c4['min_js_pct'] = 80;
t(PublisherFilter::fails(['js_pct'=>70], $c4) === ['JS ниже порога'], 'JS filter uses click_id-derived percentage');
$c5 = PublisherFilter::defaults(); $c5['min_views_user'] = 3; $c5['max_views_user'] = 4;
t(PublisherFilter::fails(['views_user'=>3.0], $c5) === [], 'lower views/user boundary is inclusive');
t(PublisherFilter::fails(['views_user'=>4.0], $c5) === [], 'upper views/user boundary is inclusive');
t(PublisherFilter::fails(['views_user'=>4.1], $c5) === ['слишком много views/user'], 'maximum views/user is enforced');
echo "PASS PublisherFilter\n";
