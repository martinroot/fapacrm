<?php
declare(strict_types=1);
require_once __DIR__ . '/../lib/KadamPublisherPagination.php';
function kpt(bool $ok, string $msg): void { if (!$ok) { fwrite(STDERR, "FAIL $msg\n"); exit(1); } }
kpt(KadamPublisherPagination::hasMore(['totalRows'=>714,'isHasNextPage'=>false],200,200,200), 'totalRows overrides an unreliable false next-page flag');
kpt(!KadamPublisherPagination::hasMore(['totalRows'=>714],714,114,200), 'stop after expected rows are collected');
kpt(KadamPublisherPagination::isComplete(['totalRows'=>714],714,114,200), 'complete inventory requires totalRows coverage');
kpt(!KadamPublisherPagination::isComplete(['totalRows'=>714],200,200,200), 'partial inventory is not marked complete');
kpt(!KadamPublisherPagination::isComplete(['isHasNextPage'=>false],200,200,200), 'full-sized page without totalRows is not proof of completeness');
kpt(KadamPublisherPagination::isComplete(['isHasNextPage'=>false],17,17,200), 'short final page with explicit end is complete');
echo "PASS KadamPublisherPagination\n";
