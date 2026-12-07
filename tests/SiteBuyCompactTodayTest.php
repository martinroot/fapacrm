<?php
declare(strict_types=1);
function sbct_assert(bool $ok, string $msg): void { if (!$ok) { echo "FAIL {$msg}\n"; exit(1); } }
$s = file_get_contents(__DIR__ . '/../site-tools/campaign-buy-v2.php');
sbct_assert(is_string($s), 'campaign page exists');
foreach (['Клики сегодня','Лимит кликов','Статус сегодня','compact-buy-table'] as $needle) {
  sbct_assert(str_contains($s, $needle), 'campaign page has ' . $needle);
}
foreach (['<th class="text-end">Impr14</th>','<th class="text-end">Rev14</th>','<th class="text-end">eCPM14</th>',
          'не в Kadam','в Kadam</div>','small text-muted"><?=h((string)($r[\'reason\']'] as $bad) {
  sbct_assert(!str_contains($s, $bad), 'campaign page removed ' . $bad);
}
echo "PASS SiteBuyCompactToday\n";
