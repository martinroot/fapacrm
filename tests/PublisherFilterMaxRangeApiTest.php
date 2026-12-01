<?php
declare(strict_types=1);
function pfm(bool $ok, string $message): void { if (!$ok) { fwrite(STDERR, "FAIL $message\n"); exit(1); } }
$api=file_get_contents(__DIR__ . '/../api_buy_console.php');
$page=file_get_contents(__DIR__ . '/../pages/finance_publishers.php');
pfm(is_string($api) && is_string($page), 'API and page source are readable');
$start=strpos($api, 'if ($action === \'publisher_filter_save\')');
$end=strpos($api, 'if ($action === \'save_algorithm\')', $start ?: 0);
$save=substr($api, $start ?: 0, ($end ?: strlen($api))-($start ?: 0));
pfm(str_contains($save, 'max_views_user'), 'publisher filter API persists the upper views/user bound');
pfm(str_contains($page, 'name="max_views_user"'), 'publisher UI exposes upper views/user bound');
pfm(str_contains($page, 'BuyPublisherEligibility::evaluate'), 'publisher UI displays the buy-only eligibility gate');
echo "PASS PublisherFilterMaxRangeApi\n";
