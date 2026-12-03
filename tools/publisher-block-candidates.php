<?php
declare(strict_types=1);
/** Fast operator tool: list Kadam zones with proven mapping, JS < 70% and depth < 3. */
require_once __DIR__ . '/../lib/BuyPublisherEligibility.php';
require_once __DIR__ . '/../lib/BuyDataSnapshot.php';

$config = getenv('FAPACRM_CONFIG') ?: '/var/www/pornfluxx.ru/fapacrm/config.php';
require_once $config;

function pbc_arg(string $name, string $default = ''): string {
  $args = $GLOBALS['argv'] ?? $_SERVER['argv'] ?? [];
  foreach (array_slice($args, 1) as $arg) {
    if (str_starts_with($arg, '--' . $name . '=')) return substr($arg, strlen($name) + 3);
  }
  return $default;
}
function pbc_json(string $url, string $token, ?array $body = null): array {
  $ch = curl_init($url);
  $headers = ['Authorization: Bearer ' . $token, 'Accept: application/json', 'User-Agent: curl/8.5.0'];
  $opt = [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 60, CURLOPT_CONNECTTIMEOUT => 10, CURLOPT_ENCODING => '', CURLOPT_HTTPHEADER => $headers];
  if ($body !== null) {
    $headers[] = 'Content-Type: application/json';
    $opt[CURLOPT_HTTPHEADER] = $headers;
    $opt[CURLOPT_CUSTOMREQUEST] = 'POST';
    $opt[CURLOPT_POSTFIELDS] = json_encode($body, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
  }
  curl_setopt_array($ch, $opt);
  $raw = curl_exec($ch); curl_close($ch);
  $j = json_decode((string)$raw, true);
  return is_array($j) ? $j : [];
}

$did = (int)pbc_arg('domain', '58');
$cid = (int)pbc_arg('campaign', '948645');
$from = pbc_arg('from'); $to = pbc_arg('to');
if ($from === '' || $to === '') { fwrite(STDERR, "usage: --domain=58 --campaign=948645 --from=YYYY-MM-DD --to=YYYY-MM-DD\n"); exit(2); }
try { $window = BuyDataSnapshot::requestedWindow($from, $to, 1, 'UTC+03:00'); }
catch (Throwable $e) { fwrite(STDERR, "invalid window\n"); exit(2); }

$db = db_connect();
$q = $db->query('SELECT db_name FROM crm_domains WHERE id=' . $did . " AND status='live' LIMIT 1");
$x = $q ? $q->fetch_row() : null;
if (!$x) { fwrite(STDERR, "domain not found\n"); exit(2); }
$dbName = (string)$x[0];
if (!preg_match('/^[A-Za-z0-9_]+$/', $dbName)) { fwrite(STDERR, "bad db\n"); exit(2); }

$q = $db->query("SELECT params_json FROM crm_cron_jobs WHERE connector='kadam_cost_v1' AND domain_id=" . $did . " AND is_enabled=1 ORDER BY updated_at DESC LIMIT 1");
$x = $q ? $q->fetch_row() : null;
$token = $x ? (string)(json_decode((string)$x[0], true)['bearer'] ?? '') : '';
if ($token === '') { fwrite(STDERR, "no bearer\n"); exit(2); }

$sites = []; $page = 1; $ok = true;
do {
  $r = pbc_json('https://partners.kadam.net/api/v1/stats/sites', $token, [
    'page' => $page, 'perPage' => 500,
    'filters' => ['campaignIds' => [$cid], 'view' => 'all',
      'dateFrom' => $window['from'], 'dateTo' => BuyDataSnapshot::providerInclusiveEnd($window),
      'timezone' => BuyDataSnapshot::timezoneOffsetHours($window['timezone'])],
  ]);
  if (empty($r['success']) || !isset($r['data']['rows'])) { $ok = false; break; }
  foreach ($r['data']['rows'] as $row) $sites[(string)($row['macrosId'] ?? '')] = !empty($row['isInBlackList']);
  $page++;
} while (!empty($r['data']['isHasNextPage']) && $page <= 20);
if (!$ok) { echo json_encode(['success'=>false,'error'=>'KADAM_SITES_FAILED'], JSON_UNESCAPED_UNICODE), "\n"; exit(1); }

$critRow = [];
$q = $db->query('SELECT min_clicks,min_js_pct,min_views_user,max_views_user FROM crm_publisher_filter WHERE domain_id=' . $did . ' LIMIT 1');
if ($q && ($x = $q->fetch_assoc())) $critRow = $x;
$criteria = [
  'block_js_pct' => is_numeric($critRow['min_js_pct'] ?? null) ? (float)$critRow['min_js_pct'] : 70.0,
  'block_max_depth' => is_numeric($critRow['min_views_user'] ?? null) ? (float)$critRow['min_views_user'] : 3.0,
  'block_min_clicks' => (int)pbc_arg('min-clicks', (string)(int)($critRow['min_clicks'] ?? 20)),
];

$st = $db->prepare("SELECT c1, COUNT(DISTINCT click_id) visitors, SUM(js>0) js_unique, SUM(page_views) page_views "
  . "FROM `$dbName`.clicks WHERE campaign_id=? AND c1<>'' AND click_id<>'' AND ts>=? AND ts<? AND ts>=? GROUP BY c1");
$fromTs = $window['from'] . ' 00:00:00'; $toTs = $window['to_exclusive'] . ' 00:00:00';
$since = pbc_arg('since', '2026-12-03 13:10:00'); // JS depth tracking fix went live at this time
$st->bind_param('isss', $cid, $fromTs, $toTs, $since);
$st->execute(); $res = $st->get_result();
$candidates = [];
while ($row = $res->fetch_assoc()) {
  $zone = (string)$row['c1'];
  if (!array_key_exists($zone, $sites)) continue;
  $visitors = (int)$row['visitors'];
  $jsPct = $visitors > 0 ? (int)$row['js_unique'] / $visitors * 100 : null;
  $depth = $visitors > 0 ? (int)$row['page_views'] / $visitors : null;
  $decision = BuyPublisherEligibility::blockDecision([
    'source_status' => 'ok', 'mapping_verified' => true, 'bl' => $sites[$zone],
    'visitors' => $visitors, 'js_pct_exact' => $jsPct, 'views_user_exact' => $depth,
  ], $criteria);
  if (!$decision['block']) continue;
  $candidates[] = ['zone' => $zone, 'visitors' => $visitors, 'js_pct' => round((float)$jsPct, 1), 'views_user' => round((float)$depth, 2)];
}
usort($candidates, static fn($a, $b) => $b['visitors'] <=> $a['visitors']);
echo json_encode(['success'=>true,'domain_id'=>$did,'campaign_id'=>$cid,'window'=>$window,'since'=>$since,
  'criteria'=>$criteria,'count'=>count($candidates),'candidates'=>$candidates], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), "\n";
