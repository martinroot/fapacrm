<?php
declare(strict_types=1);
function setro(bool $ok, string $message): void { if (!$ok) { fwrite(STDERR, "FAIL $message\n"); exit(1); } }
$root = __DIR__ . '/..';
$mvp = (string)file_get_contents($root . '/pages/mvp_buy_gen.php');
$gen2 = (string)file_get_contents($root . '/pages/buy_gen2.php');
$cron = (string)file_get_contents($root . '/pages/deploy/12_cron_seed.php');

setro(str_contains($mvp, 'SITE_BUY_ENGINE_READ_ONLY'), 'mvp generator marks the site engine read-only');
setro(!str_contains($mvp, "'https://api.kadam.net/ads.campaigns.update'"), 'mvp generator has no Kadam campaign write endpoint');
setro(!str_contains($mvp, '$upd=$apply ? kadam_update($countryTarget) : null;'), 'mvp generator never calls kadam_update on apply');
setro(str_contains($gen2, 'SITE_BUY_ENGINE_READ_ONLY'), 'buy_gen2 marks the site engine read-only');
setro(!str_contains($gen2, "'https://api.kadam.net/ads.campaigns.update'"), 'buy_gen2 has no Kadam campaign write endpoint');
setro(!str_contains($gen2, '$kadamUpdateResult = kadam_post_update_campaign($payload, 30);'), 'buy_gen2 never pushes campaign updates');
setro(!str_contains($cron, 'page=campaign_851694&cron=1&apply=1'), 'cron seed does not apply site-engine bids');
setro(str_contains($cron, 'page=campaign_851694&cron=1'), 'cron seed keeps only read/report polling');
setro(file_exists($root . '/tools/disable-site-buy-engine.py'), 'deploy/rollback tool is in the repository');
$tool = (string)file_get_contents($root . '/tools/disable-site-buy-engine.py');
setro(str_contains($tool, "'--apply'") && str_contains($tool, "'--rollback'"), 'tool exposes apply and rollback modes');
echo "PASS SiteEngineReadOnly\n";
