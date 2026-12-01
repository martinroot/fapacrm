<?php
declare(strict_types=1);
function bcr(bool $ok, string $message): void { if (!$ok) { fwrite(STDERR, "FAIL $message\n"); exit(1); } }
$src=file_get_contents(__DIR__ . '/../api_buy_console.php');
bcr(is_string($src), 'API source is readable');
$start=strpos($src, '$action = req_str(\'action\', \'status\');');
$end=strpos($src, 'if ($action === \'status\')', $start ?: 0);
$context=substr($src, $start ?: 0, ($end ?: strlen($src))-($start ?: 0));
bcr(str_contains($context, '$requestedCid = req_int(\'campaign_id\', 0)'), 'campaign actions read requested campaign id');
bcr(str_contains($context, 'bc_campaign_context($db, $did, $requestedCid)'), 'campaign actions validate exact domain/campaign pair');
bcr(!str_contains($context, 'bc_domain($db, $did)'), 'campaign actions never fall back to arbitrary LIMIT 1 campaign');
bcr(str_contains($context, 'publisher_filter_save'), 'domain-only publisher settings are kept out of campaign selection');
bcr(str_contains($context, 'bc_live_domain($db, $did)'), 'domain-only writes still validate a live domain');
$algorithmStart=strpos($src, 'if ($action === \'algorithm\')');
$algorithmEnd=strpos($src, 'if ($action === \'mcp_report\')', $algorithmStart ?: 0);
$algorithm=substr($src, $algorithmStart ?: 0, ($algorithmEnd ?: strlen($src))-($algorithmStart ?: 0));
bcr(str_contains($algorithm, '(int)$cid') && !str_contains($algorithm, 'bc_domain('), 'algorithm settings use the campaign resolved by the request context');
echo "PASS BuyCampaignRequestApi\n";
