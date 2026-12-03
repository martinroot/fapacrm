<?php
declare(strict_types=1);
function agr_ok(bool $ok, string $message): void { if (!$ok) { fwrite(STDERR, "FAIL $message\n"); exit(1); } }
$src = (string)file_get_contents(__DIR__ . '/../api_buy_console.php');
$start = strpos($src, "if (\$action === 'account_geo')");
$end = strpos($src, "if (\$action === 'publisher_filter_get')", $start ?: 0);
$block = substr($src, $start ?: 0, ($end ?: strlen($src)) - ($start ?: 0));
agr_ok(str_contains($block, 'for ($attempt = 0; $attempt < 3; $attempt++)'), 'account geo retries Kadam chunks');
agr_ok(str_contains($block, 'usleep('), 'retry waits before the next attempt');
agr_ok(str_contains($block, "if (!empty(\$r['json']['success'])) break;"), 'retry stops on Kadam success');
echo "PASS AccountGeoRetry\n";
