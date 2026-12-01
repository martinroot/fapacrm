<?php
declare(strict_types=1);
require_once __DIR__ . '/../lib/connectors/MyBidMcp.php';
function mdw(bool $ok, string $message): void {
  if (!$ok) { fwrite(STDERR, "FAIL $message\n"); exit(1); }
}
mdw(method_exists(MyBidMcp::class, 'periodDays'), 'MyBid period uses calendar dates independent of server timezone');
mdw(MyBidMcp::periodDays('2026-03-07','2026-03-09') === 3, 'DST boundary counts three calendar days');
mdw(MyBidMcp::periodDays('2026-11-01','2026-11-01') === 1, 'one-day range counts one day');
try { MyBidMcp::periodDays('2026-03-09','2026-03-07'); mdw(false,'reject reversed range'); }
catch (InvalidArgumentException $e) {}
echo "PASS MyBidMcpDateWindow\n";
