<?php
declare(strict_types=1);
function psr_assert(bool $ok, string $msg): void { if (!$ok) { echo "FAIL {$msg}\n"; exit(1); } }
require_once __DIR__ . '/../site-tools/publisher-mode.php';
$h = file_get_contents(__DIR__ . '/../site-tools/publisher-mode.php');
psr_assert(is_string($h) && str_contains($h, 'publisher_min_clicks') && str_contains($h, 'publisher_cr_pct'), 'helper stores publisher rules');
$s = file_get_contents(__DIR__ . '/../site-tools/admin-publishers.php');
psr_assert(is_string($s), 'publishers page exists');
foreach (['save_publisher_rules','Сохранить правила','publisher_min_clicks','publisher_cr_pct','pp_save_rules','pp_rule_value'] as $needle) {
  psr_assert(str_contains($s, $needle), 'publishers page has ' . $needle);
}
echo "PASS SitePublishersRulesSave\n";
