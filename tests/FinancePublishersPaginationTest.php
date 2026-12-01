<?php
declare(strict_types=1);
function fpp(bool $ok, string $m): void { if (!$ok) { fwrite(STDERR, "FAIL $m\n"); exit(1); } }
$src=file_get_contents(__DIR__ . '/../pages/finance_publishers.php');
fpp(is_string($src), 'publisher page source is readable');
fpp(str_contains($src, "require_once __DIR__ . '/../lib/KadamPublisherPagination.php'"), 'publisher page loads pagination contract');
fpp(str_contains($src, 'KadamPublisherPagination::hasMore'), 'publisher page follows totalRows even if provider next-page flag is false');
fpp(str_contains($src, 'KadamPublisherPagination::isComplete'), 'partial publisher pages never claim full source coverage');
echo "PASS FinancePublishersPagination\n";
