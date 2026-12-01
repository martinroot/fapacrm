<?php
declare(strict_types=1);
require_once __DIR__ . '/../lib/BuyDataSnapshot.php';
function t(bool $ok, string $message): void {
  if (!$ok) { fwrite(STDERR, "FAIL $message\n"); exit(1); }
}
$scope = ['type'=>'campaign','domain_id'=>57,'campaign_id'=>955006];
$window = ['from'=>'2026-11-25','to_exclusive'=>'2026-12-02','timezone'=>'UTC+03:00'];
$sources = [
  'kadam'=>['status'=>'ok','fetched_at'=>'2026-12-01T12:00:00+03:00','coverage'=>1.0],
  'mybid'=>['status'=>'stale','fetched_at'=>'2026-12-01T11:00:00+03:00','coverage'=>0.7],
  'clicks'=>['status'=>'ok','fetched_at'=>'2026-12-01T12:01:00+03:00','coverage'=>0.95],
];
$metrics = ['kadam_clicks'=>100,'mybid_revenue'=>null,'click_visitors'=>80,'js_unique'=>60];
$s = BuyDataSnapshot::build($scope,$window,$sources,$metrics);
t(($s['schema_version'] ?? null) === 1, 'schema version');
t(($s['scope'] ?? null) == $scope, 'scope preserved');
t(($s['window'] ?? null) == $window, 'window preserved');
t(!empty($s['snapshot_id']), 'snapshot id present');
t(($s['sources']['mybid']['status'] ?? '') === 'stale', 'source freshness preserved');
t(array_key_exists('mybid_revenue', $s['metrics'] ?? []) && $s['metrics']['mybid_revenue'] === null, 'unknown revenue remains null');
t(($s['metrics']['kadam_clicks'] ?? null) === 100, 'metric preserved');
try {
  BuyDataSnapshot::build($scope, ['from'=>'2026-12-02','to_exclusive'=>'2026-12-01','timezone'=>'UTC+03:00'], $sources, $metrics);
  t(false, 'reject reversed date window');
} catch (InvalidArgumentException $e) {}
try {
  BuyDataSnapshot::build($scope, $window, $sources, ['click_id'=>'raw-tracker-id']);
  t(false, 'reject raw click identifiers in decision snapshots');
} catch (InvalidArgumentException $e) {}
try {
  BuyDataSnapshot::build(['type'=>'campaign','domain_id'=>57], $window, $sources, $metrics);
  t(false, 'reject campaign scope without campaign id');
} catch (InvalidArgumentException $e) {}
$registry = [
  ['domain_id'=>57,'campaign_id'=>955006],
  ['domain_id'=>58,'campaign_id'=>948645],
  ['domain_id'=>57,'campaign_id'=>955007],
];
$resolved = BuyDataSnapshot::resolveCampaignScope(57, 955006, $registry);
t($resolved === ['type'=>'campaign','domain_id'=>57,'campaign_id'=>955006], 'resolve exact campaign/domain mapping');
try {
  BuyDataSnapshot::resolveCampaignScope(58, 955006, $registry);
  t(false, 'reject campaign from another domain');
} catch (InvalidArgumentException $e) {}
try {
  BuyDataSnapshot::resolveCampaignScope(57, 0, $registry);
  t(false, 'reject ambiguous domain with multiple campaigns');
} catch (InvalidArgumentException $e) {}
$window7 = BuyDataSnapshot::windowForDays(7, 'UTC+03:00', new DateTimeImmutable('2026-12-01T12:30:00+03:00'));
t(($window7['from'] ?? '') === '2026-11-25', 'seven day window starts at expected local date');
t(($window7['to_exclusive'] ?? '') === '2026-12-02', 'seven day window is half open');
t(BuyDataSnapshot::providerInclusiveEnd($window7) === '2026-12-01', 'inclusive API adapter end');
$epoch = BuyDataSnapshot::epochWindow($window7);
$tz = new DateTimeZone('+03:00');
t($epoch['from'] === (new DateTimeImmutable('2026-11-25 00:00:00', $tz))->getTimestamp(), 'epoch boundary honors UTC+03');
t($epoch['to_exclusive'] === (new DateTimeImmutable('2026-12-02 00:00:00', $tz))->getTimestamp(), 'exclusive epoch boundary');
t(BuyDataSnapshot::timezoneOffsetHours('UTC+03:00') === 3, 'Kadam timezone offset');
t(method_exists(BuyDataSnapshot::class, 'windowForDates'), 'explicit selected date range normalizer exists');
$custom = BuyDataSnapshot::windowForDates('2026-11-25', '2026-12-01', 'UTC+03:00');
t(($custom['from'] ?? '') === '2026-11-25' && ($custom['to_exclusive'] ?? '') === '2026-12-02', 'selected inclusive date range becomes half-open');
t(BuyDataSnapshot::providerInclusiveEnd($custom) === '2026-12-01', 'selected range adapts to inclusive API end');
try { BuyDataSnapshot::windowForDates('2026-12-02','2026-12-01','UTC+03:00'); t(false,'reject reversed selected range'); }
catch (InvalidArgumentException $e) {}
t(method_exists(BuyDataSnapshot::class, 'requestedWindow'), 'request boundary selects explicit dates or bounded fallback days');
$requested = BuyDataSnapshot::requestedWindow('2026-11-25','2026-12-01',7,'UTC+03:00');
t(($requested['from'] ?? '') === '2026-11-25' && ($requested['to_exclusive'] ?? '') === '2026-12-02', 'requested date range wins over fallback');
$fallback = BuyDataSnapshot::requestedWindow('','',3,'UTC+03:00',new DateTimeImmutable('2026-12-01T12:00:00+03:00'));
t(($fallback['from'] ?? '') === '2026-11-29' && ($fallback['to_exclusive'] ?? '') === '2026-12-02', 'fallback uses selected number of local days');
try { BuyDataSnapshot::requestedWindow('2026-11-25','',7,'UTC+03:00'); t(false,'reject incomplete requested range'); }
catch (InvalidArgumentException $e) {}
echo "PASS BuyDataSnapshot\n";
