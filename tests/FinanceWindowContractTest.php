<?php
declare(strict_types=1);
$source = file_get_contents(__DIR__ . '/../pages/finance.php');
function ftw(bool $ok, string $message): void {
  if (!$ok) { fwrite(STDERR, "FAIL $message\n"); exit(1); }
}
ftw(is_string($source) && $source !== '', 'finance page source readable');
ftw(str_contains($source, "BuyDataSnapshot::windowForDays(1, 'UTC+03:00')"), 'default dashboard date comes from business timezone');
ftw(str_contains($source, 'name="d"') && str_contains($source, 'UTC+03'), 'selected business date is visible and editable');
echo "PASS FinanceWindowContract\n";
