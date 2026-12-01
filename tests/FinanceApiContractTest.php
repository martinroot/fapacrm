<?php
declare(strict_types=1);
$source = file_get_contents(__DIR__ . '/../pages/finance.php');
function tfc(bool $ok, string $message): void {
  if (!$ok) { fwrite(STDERR, "FAIL $message\n"); exit(1); }
}
tfc(is_string($source) && $source !== '', 'finance source readable');
tfc(!str_contains($source, 'api.kadam.net/ads.campaigns.get'), 'no legacy Ads API for dashboard data');
tfc(!str_contains($source, 'KADAM_BEARER_OVERRIDE'), 'no embedded campaign bearer override');
tfc(!preg_match('/\$tgToken\s*=/', $source), 'no hardcoded Telegram token in page source');
tfc(str_contains($source, 'api_buy_console.php') && str_contains($source, '?action=list'), 'campaign status uses central v1 API');
tfc(substr_count($source, 'см. GEO') >= 2, 'bid display points to scoped GEO details, not an account-wide average');
tfc(!str_contains($source, 'function kadam_pause_campaigns') && !str_contains($source, 'function kadam_activate_campaigns'), 'finance page exposes no campaign write helper');
tfc(!str_contains($source, 'function tg_send'), 'finance page has no embedded Telegram sender');
tfc(!str_contains($source, '$kadam_state') && !str_contains($source, '/var/lib/kadam-sequence.json'), 'dashboard status has no legacy cache or sequence-state fallback');
echo "PASS FinanceApiContract\n";
