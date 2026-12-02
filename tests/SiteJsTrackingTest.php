<?php
declare(strict_types=1);
function jsok(bool $ok, string $message): void { if (!$ok) { fwrite(STDERR, "FAIL $message\n"); exit(1); } }
$root = __DIR__ . '/..';
$proxy = (string)file_get_contents($root . '/site-tools/js-event-proxy.php');
$detect = (string)file_get_contents($root . '/site-tools/js-detect.js');
jsok(str_contains($proxy, 'domain_id'), 'proxy forwards domain_id');
jsok(str_contains($proxy, 'pornfluxx.ru/js-event.php'), 'proxy targets central receiver');
jsok(str_contains($proxy, 'POST required'), 'proxy rejects non-POST');
jsok(str_contains($detect, 'js_ready') && str_contains($detect, 'page_view') && str_contains($detect, 'video_watch10'), 'detect emits all events');
jsok(str_contains($detect, '/js-event.php'), 'detect uses local relative endpoint');
echo "PASS SiteJsTracking\n";
