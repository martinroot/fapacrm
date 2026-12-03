<?php
declare(strict_types=1);
function jsprt_ok(bool $ok, string $message): void { if (!$ok) { fwrite(STDERR, "FAIL $message\n"); exit(1); } }
$src = (string)file_get_contents(__DIR__ . '/../site-tools/js-event-proxy.php');
jsprt_ok(str_contains($src, 'for ($attempt = 0; $attempt < 3; $attempt++)'), 'JS proxy retries transient upstream errors');
jsprt_ok(str_contains($src, 'usleep('), 'JS proxy waits between retries');
jsprt_ok(str_contains($src, '$code < 500'), 'JS proxy stops on a valid upstream response');
echo "PASS JsEventProxyRetry\n";
