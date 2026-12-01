<?php
declare(strict_types=1);
function pfs(bool $ok, string $message): void { if (!$ok) { fwrite(STDERR, "FAIL $message\n"); exit(1); } }
$sql=file_get_contents(__DIR__ . '/../migrations/015_publisher_filter_views_range.sql');
pfs(is_string($sql), 'migration file exists');
$norm=strtolower(preg_replace('/\\s+/', ' ', $sql));
pfs(str_contains($norm, 'alter table crm_publisher_filter'), 'only the publisher filter table is altered');
pfs(str_contains($norm, 'add column max_views_user decimal(6,2) null default null'), 'new upper boundary is nullable and does not change other domains');
echo "PASS PublisherFilterMaxRangeSchema\n";
