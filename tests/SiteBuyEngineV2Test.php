<?php
declare(strict_types=1);
function b2_assert(bool $ok, string $msg): void { if (!$ok) { echo "FAIL {$msg}\n"; exit(1); } }

$page = file_get_contents(__DIR__ . '/../site-tools/campaign-buy-v2.php');
b2_assert(is_string($page), 'buy v2 page exists');
foreach (['partners.kadam.net/api/v1', 'site_buy_settings', 'site_buy_log', 'mybid_tag_id', 'kadam_campaign_id', 'Управление гео — новый принцип', 'Последние 5 запросов', 'site_buy_geo_overrides', 'name="geo_bid', 'name="geo_limit', 'save_geo_overrides'] as $needle) {
  b2_assert(str_contains($page, $needle), 'buy v2 has ' . $needle);
}
b2_assert(!str_contains($page, 'name="action" value="run"'), 'old run automation removed');
b2_assert(!str_contains($page, 'api.kadam.net/ads.'), 'buy v2 has no legacy Kadam API');
b2_assert(!str_contains($page, 'api.tacolo.co'), 'buy v2 has no Taco revenue source');
foreach (['b2_set_campaign_bid','b2_set_campaign_status','b2_apply_country_payload',
          "=== 'save_bid_status'", "=== 'apply_country_payload'"] as $dead) {
  b2_assert(!str_contains($page, $dead), 'dead write handler removed: ' . $dead);
}

$sql = file_get_contents(__DIR__ . '/../site-tools/buy-settings-schema.sql');
b2_assert(is_string($sql) && str_contains($sql, 'site_buy_settings') && str_contains($sql, 'site_buy_log'), 'buy schema exists');

$mybid = file_get_contents(__DIR__ . '/../site-tools/MyBidMcpSite.php');
b2_assert(is_string($mybid) && str_contains($mybid, 'run_report') && str_contains($mybid, 'agent.mybid.io/mcp'), 'site MyBid MCP helper exists');

echo "PASS SiteBuyEngineV2\n";
