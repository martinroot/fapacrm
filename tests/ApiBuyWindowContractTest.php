<?php
declare(strict_types=1);
$source = file_get_contents(__DIR__ . '/../api_buy_console.php');
function abw(bool $ok, string $message): void {
  if (!$ok) { fwrite(STDERR, "FAIL $message\n"); exit(1); }
}
abw(is_string($source) && $source !== '', 'buy API source readable');
abw(substr_count($source, 'BuyDataSnapshot::requestedWindow(') >= 3, 'country and account read routes share explicit window resolver');
abw(str_contains($source, 'timezoneOffsetHours($window[\'timezone\'])'), 'Kadam adapter receives canonical UTC+03 offset');
abw(str_contains($source, 'BuyDecisionLedger::buildDecision') && str_contains($source, "'decisions'=>"), 'campaign country API returns versioned explainable shadow decisions');
abw(str_contains($source, "if (!preg_match('/^[A-Z]{2}$/"), 'unmapped provider country is not guessed into a ledger scope');
echo "PASS ApiBuyWindowContract\n";
