<?php
declare(strict_types=1);
require_once __DIR__ . '/config.php';
/** Backward-compatible deep link: old buy_console URL -> finance#buy. */
$db = db_connect();
$did = req_int('domain_id', 0);
$cid = req_int('campaign_id', 0);
if ($cid > 0 && $did <= 0) {
  $q = db_all($db, 'SELECT domain_id FROM crm_buy_campaigns WHERE campaign_id=' . $cid . ' LIMIT 1');
  if ($q) $did = (int)$q[0]['domain_id'];
}
$url = 'menu.php?page=finance' . ($did > 0 ? '&domain_id=' . $did : '') . '#buy';
header('Location: ' . $url, true, 302);
echo '<a href="' . h($url) . '">Продолжить в Финансах</a>';
exit;
