<?php
declare(strict_types=1);
function cc_ok(bool $ok, string $message): void { if (!$ok) { fwrite(STDERR, "FAIL $message\n"); exit(1); } }
$src = (string)file_get_contents(__DIR__ . '/../site-tools/babeporntube-click.php');
cc_ok(str_contains($src, "setcookie('vf_click'"), 'click handler sets vf_click cookie');
cc_ok(str_contains($src, "setcookie('vf_site'"), 'click handler sets vf_site cookie');
cc_ok(str_contains($src, 'click_id='), 'redirect keeps canonical click_id');
cc_ok(str_contains($src, 'c1='), 'redirect keeps publisher macrosId');
echo "PASS ClickCookieContract\n";
