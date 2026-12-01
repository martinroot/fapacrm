<?php
declare(strict_types=1);

/**
 * pages/finance_geo.php — GEO-разрез одной РК для кнопки GEO в finance.
 *
 * Источники (только живые, без выдуманных чисел):
 *  - Kadam v1 GET /campaigns/{id}  -> статус, ставки по странам, лимиты
 *  - Kadam v1 POST /stats/extended с pathIds:[130] -> показы/клики/расход/ROI по стране
 *  - db_<domain>.clicks -> НАШИ клики/расход(c4)/JS по коду страны
 *  - Takoloco /statistics/push/country -> доход по стране (только где есть зоны)
 *  - crm_finance_daily -> доход домена целиком (MyBid и др.; без geo-атрибуции)
 *
 * День считается по UTC (timezone=0), чтобы совпадать с кабинетом Kadam.
 * Изменения ставок/гео здесь не применяются — только визуализация.
 */

csrf_check();
$db = db_connect();
require_once __DIR__ . '/../lib/connectors/MyBidMcp.php';
require_once __DIR__ . '/../lib/BuyDataSnapshot.php';
require_once __DIR__ . '/../lib/BuyClickMetrics.php';
require_once __DIR__ . '/../lib/PublisherMetrics.php';

if (!function_exists('fg_h')) {
  function fg_h($v): string { return htmlspecialchars((string)$v, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'); }
}
function fg_num($v, int $d = 2): string { return number_format((float)$v, $d, '.', ' '); }
function fg_curl_json(string $url, string $token, ?array $body = null): array {
  $ch = curl_init($url);
  $headers = ['Authorization: Bearer ' . $token, 'Accept: application/json', 'User-Agent: curl/8.5.0'];
  $opt = [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 45, CURLOPT_CONNECTTIMEOUT => 10,
          CURLOPT_ENCODING => '', CURLOPT_HTTPHEADER => $headers];
  if ($body !== null) {
    $headers[] = 'Content-Type: application/json';
    $opt[CURLOPT_HTTPHEADER] = $headers;
    $opt[CURLOPT_CUSTOMREQUEST] = 'POST';
    $opt[CURLOPT_POSTFIELDS] = json_encode($body, JSON_UNESCAPED_SLASHES);
  }
  curl_setopt_array($ch, $opt);
  $raw = curl_exec($ch);
  $http = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
  curl_close($ch);
  $j = json_decode((string)$raw, true);
  return ['http' => $http, 'json' => is_array($j) ? $j : []];
}

$domainId = req_int('domain_id', 0);
$campaignId = req_int('campaign_id', 0);
$days = min(30, max(1, req_int('days', 7)));
$requestedFrom = req_str('from', ''); $requestedTo = req_str('to', '');
try { $window = BuyDataSnapshot::requestedWindow($requestedFrom, $requestedTo, $days, 'UTC+03:00'); } catch (InvalidArgumentException $e) { echo '<div class="alert alert-warning m-3">' . fg_h($e->getMessage()) . '</div>'; return; }
$days = (int)(new DateTimeImmutable($window['from'], new DateTimeZone('UTC')))->diff(new DateTimeImmutable($window['to_exclusive'], new DateTimeZone('UTC')))->days;
$day = $window['from'];
$toInclusive = BuyDataSnapshot::providerInclusiveEnd($window);

if ($domainId <= 0) {
  // Открываем сразу конечную страницу первого домена с активной РК.
  $q0 = $db->query("SELECT d.id FROM crm_domains d "
                 . "JOIN crm_buy_campaigns c ON c.domain_id=d.id AND c.is_enabled=1 "
                 . "ORDER BY (d.domain = 'velvetflux.click') DESC, d.domain LIMIT 1");
  if ($q0 && ($x0 = $q0->fetch_row())) $domainId = (int)$x0[0];
}
if ($domainId <= 0) {
  echo '<div class="alert alert-warning m-3">В реестре нет доменов с активной РК.</div>';
  return;
}

$registry = db_all($db, "SELECT d.id AS domain_id,c.campaign_id
                          FROM crm_domains d JOIN crm_buy_campaigns c ON c.domain_id=d.id
                          WHERE d.status='live' AND c.is_enabled=1");
try {
  $scope = BuyDataSnapshot::resolveCampaignScope($domainId, $campaignId, $registry);
} catch (InvalidArgumentException $e) {
  echo '<div class="alert alert-warning m-3">' . fg_h($e->getMessage()) . '</div>'; return;
}
$domainId = (int)$scope['domain_id'];
$cid = (int)$scope['campaign_id'];
$q = $db->query('SELECT id,domain,db_name FROM crm_domains WHERE id=' . $domainId . " AND status='live' LIMIT 1");
$domain = $q ? $q->fetch_assoc() : null;
if (!$domain) { echo '<div class="alert alert-warning m-3">Домен не найден.</div>'; return; }
$algorithmSettings = [
  'min_spend'=>0.20,'max_loss_pct'=>0.00,'retest_enabled'=>1,'top_countries_limit'=>10,
  'coef_cpc'=>0.5,'coef_epm'=>1.0,'max_ads_per_user'=>20,'max_loss_usd'=>null,'max_bid_override'=>null,
];
$settingsStmt = $db->prepare('SELECT min_spend,max_loss_pct,retest_enabled,top_countries_limit,coef_cpc,coef_epm,max_ads_per_user,max_loss_usd,max_bid_override FROM crm_buy_algorithm_settings WHERE campaign_id=? AND domain_id=? LIMIT 1');
if ($settingsStmt) {
  $settingsStmt->bind_param('ii', $cid, $domainId);
  if ($settingsStmt->execute() && ($settingsRow = $settingsStmt->get_result()->fetch_assoc()))
    $algorithmSettings = array_merge($algorithmSettings, $settingsRow);
  $settingsStmt->close();
}

$token = '';
$q = $db->query("SELECT params_json FROM crm_cron_jobs WHERE connector='kadam_cost_v1' AND is_enabled=1 ORDER BY updated_at DESC LIMIT 1");
if ($q && ($x = $q->fetch_row())) {
  $p = json_decode((string)$x[0], true);
  $token = (string)($p['bearer'] ?? ($p['api_key'] ?? ''));
}
if ($token === '') { echo '<div class="alert alert-warning m-3">Нет bearer Kadam в CRM.</div>'; return; }

$api = 'https://partners.kadam.net/api/v1';
$camp = fg_curl_json($api . '/campaigns/' . $cid, $token);
$stats = fg_curl_json($api . '/stats/extended', $token, [
  'campaignIds' => [$cid], 'perPage' => 500, 'pathIds' => [130],
  'filters' => ['dateFrom' => $window['from'], 'dateTo' => $toInclusive, 'timezone' => BuyDataSnapshot::timezoneOffsetHours($window['timezone'])],
]);

// Паблишеры (site/placement) из Kadam — для второй вкладки.
$sitesResp = fg_curl_json($api . '/stats/sites', $token, [
  'page' => 1, 'perPage' => 100, 'filters' => [
    'campaignIds' => [$cid], 'view' => 'all',
    'dateFrom' => $window['from'], 'dateTo' => $toInclusive,
    'timezone' => BuyDataSnapshot::timezoneOffsetHours($window['timezone']),
  ],
]);
$sitesData = $sitesResp['json']['data'] ?? [];
$siteRows = [];
foreach ((array)($sitesData['rows'] ?? []) as $s) {
  $siteRows[] = [
    'zone' => (string)($s['macrosId'] ?? ''),
    'bl' => !empty($s['isInBlackList']),
    'views' => (float)str_replace(' ', '', (string)($s['views'] ?? 0)),
    'clicks' => (float)str_replace(' ', '', (string)($s['clicks'] ?? 0)),
    'spend' => (float)str_replace([' ', '$'], '', (string)($s['spending'] ?? 0)),
    'roi' => (float)str_replace([' ', '%'], '', (string)($s['ROI'] ?? 0)),
    'cpm' => (float)str_replace(' ', '', (string)($s['CPM'] ?? 0)),
    'bid' => $s['bid'] ?? null,
  ];
}
usort($siteRows, static fn($a, $b) => $b['clicks'] <=> $a['clicks']);
$siteTotal = (int)($sitesData['totalRows'] ?? count($siteRows));

$campData = $camp['json']['data'] ?? [];
$status = (int)($campData['status'] ?? -1);
$statusLabel = [0=>'пауза',10=>'активна',20=>'ожидает оплаты',120=>'нет средств',140=>'блокирована',200=>'модерация'][$status] ?? 'неизвестно';

// Ставки Kadam: один или несколько наборов {bid, leadCost, countries:[id,...]}
$bidByCountry = [];
foreach ((array)($campData['bids'] ?? []) as $b) {
  $bid = (float)($b['bid'] ?? 0);
  $lead = (float)($b['leadCost'] ?? 0);
  foreach ((array)($b['countries'] ?? []) as $kid) {
    $bidByCountry[(int)$kid] = ['bid' => $bid, 'lead' => $lead];
  }
}

// Соответствие id страны Kadam -> ISO-код
$ccById = [];
$q = $db->query("SELECT kadam_id, cc FROM fapacrm.kadam_geolist WHERE kadam_id>0 AND cc<>''");
if ($q) while ($x = $q->fetch_assoc()) $ccById[(int)$x['kadam_id']] = strtoupper((string)$x['cc']);
$ccToId = array_flip($ccById);

// Kadam: разбивка по странам (slice_value из pathIds[130])
$rows = [];
foreach ((array)($stats['json']['data']['rows'] ?? []) as $r) {
  $name = (array)($r['name'] ?? []);
  if (($name['type'] ?? '') !== 'slice_value') continue;
  $kid = (int)($name['id'] ?? 0);
  $cc = $ccById[$kid] ?? '';
  $key = $cc !== '' ? $cc : ('K' . $kid);
  $rows[$key] = [
    'cc' => $cc, 'kid' => $kid, 'title' => (string)($name['title'] ?? $cc),
    'k_views' => (float)str_replace(' ', '', (string)($r['views'] ?? 0)),
    'k_clicks' => (float)str_replace(' ', '', (string)($r['clicks'] ?? 0)),
    'k_spend' => (float)str_replace([' ', '$'], '', (string)($r['spending'] ?? 0)),
    'k_roi' => (float)($r['ROI'] ?? 0),
    'k_ctr' => (float)($r['CTR'] ?? 0),
    'our_clicks' => 0, 'our_visitors' => 0, 'our_js' => 0, 'our_cost' => null,
    'taco_rev' => 0.0, 'taco_imp' => 0,
  ];
}

// Наши клики за тот же UTC+03 window: один источник clicks, метрики агрегируются по click_id.
$clone = (string)$domain['db_name'];
$cloneClickErr = false; $clickRows = []; $clickMeta = ['status'=>'missing','fetched_at'=>gmdate(DATE_ATOM),'coverage'=>0.0];
if ($clone !== '' && preg_match('/^[A-Za-z0-9_]+$/', $clone)) {
  $bounds = BuyDataSnapshot::epochWindow($window);
  try {
    $q = $db->query("SELECT c1,UPPER(COALESCE(NULLIF(country,''),NULLIF(c3,''))) cc,
                            click_id,js,page_views,watch10,watch_sec,cost,revenue
                       FROM `$clone`.clicks
                      WHERE ts>=FROM_UNIXTIME(" . (int)$bounds['from'] . ")
                        AND ts<FROM_UNIXTIME(" . (int)$bounds['to_exclusive'] . ")
                        AND campaign_id='" . $db->real_escape_string((string)$cid) . "'");
    if ($q === false) { $cloneClickErr = true; $clickMeta['status']='error'; $clickMeta['error_code']='CLICK_QUERY_FAILED'; }
    else {
      while ($x = $q->fetch_assoc()) $clickRows[] = $x;
      $clickMeta = ['status'=>'ok','fetched_at'=>gmdate(DATE_ATOM),'coverage'=>1.0];
    }
  } catch (Throwable $e) { $cloneClickErr = true; $clickMeta['status']='error'; $clickMeta['error_code']='CLICK_QUERY_FAILED'; }
}
$clickByCountry = BuyClickMetrics::byCountry($clickRows);
foreach ($clickByCountry as $cc=>$m) {
  if (!isset($rows[$cc])) $rows[$cc] = [
    'cc'=>$cc,'kid'=>(int)($ccToId[$cc] ?? 0),'title'=>$cc,'k_views'=>0,'k_clicks'=>0,
    'k_spend'=>0.0,'k_roi'=>0.0,'k_ctr'=>0.0,'our_clicks'=>0,'our_visitors'=>0,'our_js'=>0,'our_cost'=>null,
    'taco_rev'=>0.0,'taco_imp'=>0,
  ];
  $rows[$cc]['our_clicks'] = (int)$m['click_rows'];
  $rows[$cc]['our_visitors'] = (int)$m['visitors'];
  $rows[$cc]['our_js'] = (int)$m['js_unique'];
  $rows[$cc]['our_cost'] = $m['cost'];
}
$pubOur = PublisherMetrics::byPublisher($clickRows);

// Глубина: VibeMetrics считает её по домену, связи паблишер↔сессия нет.
$vmDepth = null;
$q = $db->query("SELECT meta_json FROM crm_finance_ticks WHERE domain_id=" . (int)$domainId
              . " AND kind='metric' AND connector='vibemetrics_today' ORDER BY ts DESC LIMIT 1");
if ($q && ($x = $q->fetch_row())) {
  $vmMeta = json_decode((string)$x[0], true);
  if (is_array($vmMeta)) $vmDepth = $vmMeta['depth'] ?? null;
}

// Доход по стране за то же UTC+03 window: MyBid tag домена + Takoloco zone.
$tacoByCc = [];
$q = $db->query("SELECT params_json FROM crm_cron_jobs WHERE connector='tacoloco_revenue'
                  AND domain_id=" . (int)$domainId . " AND is_enabled=1 LIMIT 1");
if ($q && ($x = $q->fetch_row())) {
  $tp = json_decode((string)$x[0], true);
  $ttoken = (string)($tp['token'] ?? '');
  $base = rtrim((string)($tp['base_url'] ?? 'https://api.tacolo.co'), '/');
  if ($ttoken !== '') {
    $u = $base . '/publisher/v1/statistics/push/country?' . http_build_query(
      ['startDate' => $window['from'], 'endDate' => $toInclusive, 'token' => $ttoken], '', '&', PHP_QUERY_RFC3986);
    $t = fg_curl_json($u, '', null);
    if ($t['http'] >= 200 && $t['http'] < 300) {
      foreach ((array)($t['json']['data'] ?? $t['json'] ?? []) as $one) {
        if (!is_array($one)) continue;
        $cc = strtoupper((string)($one['Code2'] ?? ''));
        if ($cc === '') continue;
        if (!isset($rows[$cc])) $rows[$cc] = [
          'cc'=>$cc,'kid'=>(int)($ccToId[$cc] ?? 0),'title'=>$cc,'k_views'=>0,'k_clicks'=>0,
          'k_spend'=>0.0,'k_roi'=>0.0,'k_ctr'=>0.0,'our_clicks'=>0,'our_visitors'=>0,'our_js'=>0,'our_cost'=>null,
          'taco_rev'=>0.0,'taco_imp'=>0,
        ];
        $rows[$cc]['taco_rev'] += (float)($one['Revenue'] ?? 0);
        $rows[$cc]['taco_imp'] += (int)($one['Impressions'] ?? 0);
        $tacoByCc[$cc] = true;
      }
    }
  }
}

$mybidByCc = []; $mybidImprByCc = [];
if (MyBidMcp::available()) {
  $tagId = MyBidMcp::tagId(strtolower((string)$domain['domain']));
  if ($tagId !== null) {
    try {
      $rep = MyBidMcp::reportRange($tagId, $window['from'], $toInclusive, ['country']);
      foreach (($rep['rows'] ?? []) as $row) {
        $cc = strtoupper((string)($row['country'] ?? ''));
        if ($cc !== '') {
          $mybidByCc[$cc] = ($mybidByCc[$cc] ?? 0.0) + (float)($row['money'] ?? 0);
          $mybidImprByCc[$cc] = ($mybidImprByCc[$cc] ?? 0) + (int)($row['impressions'] ?? 0);
        }
      }
    } catch (Throwable $e) { /* срез недоступен — покажем н/д */ }
  }
}

// Доход домена целиком (MyBid и др.) — без разбивки по странам
$domainRev = null;
$q = $db->query("SELECT ROUND(SUM(amount),6),COUNT(*) FROM crm_finance_daily
                  WHERE domain_id=" . (int)$domainId . " AND kind='revenue' AND d>='" . $db->real_escape_string($window['from'])
                  . "' AND d<'" . $db->real_escape_string($window['to_exclusive']) . "'");
if ($q && ($x = $q->fetch_row()) && (int)$x[1] > 0) $domainRev = (float)$x[0];

$kTotalSpend = 0.0; $kTotalClicks = 0.0; $kTotalViews = 0.0;
$ourTotalVisitors = 0; $ourTotalJs = 0; $ourTotalCost = 0.0;
foreach ($rows as $r) {
  $kTotalSpend += $r['k_spend']; $kTotalClicks += $r['k_clicks']; $kTotalViews += $r['k_views'];
  $ourTotalVisitors += $r['our_visitors']; $ourTotalJs += $r['our_js']; $ourTotalCost += $r['our_cost'];
}
$sortBy = req_str('sort', 'views');
$sortKeys = [
  'views' => static fn($r) => (float)($r['k_views'] ?? 0),
  'clicks' => static fn($r) => (float)($r['k_clicks'] ?? 0),
  'spend' => static fn($r) => (float)($r['k_spend'] ?? 0),
  'visitors' => static fn($r) => (int)($r['our_visitors'] ?? 0),
  'js' => static fn($r) => (int)($r['our_js'] ?? 0),
];
if (!isset($sortKeys[$sortBy])) $sortBy = 'views';
$sortKey = $sortKeys[$sortBy];
uasort($rows, static function ($a, $b) use ($sortKey) {
  $c = $sortKey($b) <=> $sortKey($a);
  if ($c !== 0) return $c;
  return ($b['k_clicks'] ?? 0) <=> ($a['k_clicks'] ?? 0);
});

function fg_badge(string $text, string $cls = 'secondary'): string {
  return '<span class="badge text-bg-' . fg_h($cls) . '">' . fg_h($text) . '</span>';
}
?>
<div class="card shadow-sm mb-3">
  <div class="card-header d-flex flex-wrap align-items-center gap-2">
    <b>⚙️ Управление закупом · <?= fg_h($domain['domain']) ?> · РК <?= (int)$cid ?></b>
    <?= fg_badge($statusLabel, $status === 10 ? 'success' : 'warning') ?>
    <?= fg_badge('Kadam $' . fg_num($kTotalSpend, 4), 'primary') ?>
    <?= fg_badge('доход ' . ($domainRev === null ? 'н/д' : '$' . fg_num($domainRev, 4)), $domainRev !== null && $domainRev > 0 ? 'success' : 'secondary') ?>
    <?= fg_badge('JS-ID ' . array_sum(array_column($pubOur, 'js_unique')) . '/' . array_sum(array_column($pubOur, 'visitors')), 'info') ?>
    <a class="btn btn-sm btn-outline-secondary" href="menu.php?page=finance">← Finance</a>
    <span class="small text-secondary" id="gcUpdated"></span>
  </div>
  <div class="card-body p-2">
    <div class="row g-2 small align-items-end">
      <form method="get" action="menu.php" class="col-auto d-flex align-items-end gap-1">
        <input type="hidden" name="page" value="finance_geo"><input type="hidden" name="domain_id" value="<?= (int)$domainId ?>"><input type="hidden" name="campaign_id" value="<?= (int)$cid ?>"><input type="hidden" name="sort" value="<?= fg_h($sortBy) ?>">
        <label class="form-label mb-0">UTC+03 · from</label><input id="gcFrom" type="date" name="from" value="<?= fg_h($window['from']) ?>" class="form-control form-control-sm" style="width:145px">
        <label class="form-label mb-0">to</label><input id="gcTo" type="date" name="to" value="<?= fg_h($toInclusive) ?>" class="form-control form-control-sm" style="width:145px">
        <button class="btn btn-sm btn-outline-secondary">Применить</button>
      </form>
    </div>
    <div class="mt-1 small d-flex align-items-center gap-2">
      <label class="mb-0">Сортировка:</label>
      <select class="form-select form-select-sm" style="width:160px" onchange="location.href='menu.php?page=finance_geo&domain_id=<?= (int)$domainId ?>&campaign_id=<?= (int)$cid ?>&from=<?= fg_h($window['from']) ?>&to=<?= fg_h($toInclusive) ?>&sort='+this.value">
        <?php foreach (['views'=>'по показам','clicks'=>'по кликам Kadam','spend'=>'по расходу','visitors'=>'по посетителям','js'=>'по JS'] as $sk=>$sl): ?>
          <option value="<?= $sk ?>" <?= $sk === $sortBy ? 'selected' : '' ?>><?= $sl ?></option>
        <?php endforeach; ?>
      </select>
    </div>
    <div class="mt-2 d-flex flex-wrap gap-1">
      <button class="btn btn-sm btn-outline-primary" onclick="geoRefresh(1)">⟳ Kadam + MyBid</button>
      <button id="gcAccountBtn" class="btn btn-sm btn-outline-dark" onclick="geoToggleAccount()">🌐 Весь аккаунт</button>
      <label class="small text-secondary align-self-center mb-0">EPM &gt;</label>
      <input id="gcMinEpm" class="form-control form-control-sm" style="width:85px" value="0" title="только строки с EPM больше порога; 0 = без фильтра" onchange="geoRefresh(1)">
      <a class="btn btn-sm btn-outline-dark" href="menu.php?page=finance_publishers&domain_id=<?= (int)$domainId ?>&campaign_id=<?= (int)$cid ?>&from=<?= fg_h($window['from']) ?>&to=<?= fg_h($toInclusive) ?>">🎯 Паблишеры ↗</a>
      <span id="gcMode" class="small text-secondary align-self-center"></span>
      <a class="btn btn-sm btn-outline-dark" href="menu.php?page=manual_bids&domain_id=<?= (int)$domainId ?>&campaign_id=<?= (int)$cid ?>&from=<?= fg_h($window['from']) ?>&to=<?= fg_h($toInclusive) ?>">✍️ Ручные ставки</a>
    </div>
    <div id="gcMsg" class="mt-2 small"></div>
    <form id="gcCapsForm" class="mt-2 border-top pt-2" onsubmit="return false" data-max-loss-usd="<?= $algorithmSettings['max_loss_usd'] === null ? '' : fg_num($algorithmSettings['max_loss_usd'], 2, '.', '') ?>" data-max-bid-override="<?= $algorithmSettings['max_bid_override'] === null ? '' : fg_num($algorithmSettings['max_bid_override'], 6, '.', '') ?>">
      <input type="hidden" name="domain_id" value="<?= (int)$domainId ?>">
      <input type="hidden" name="campaign_id" value="<?= (int)$cid ?>">
      <input type="hidden" name="min_spend" value="<?= fg_num($algorithmSettings['min_spend'], 2, '.', '') ?>">
      <input type="hidden" name="max_loss_pct" value="<?= fg_num($algorithmSettings['max_loss_pct'], 2, '.', '') ?>">
      <input type="hidden" name="top_countries_limit" value="<?= (int)$algorithmSettings['top_countries_limit'] ?>">
      <input type="hidden" name="coef_cpc" value="<?= fg_num($algorithmSettings['coef_cpc'], 5, '.', '') ?>">
      <input type="hidden" name="coef_epm" value="<?= fg_num($algorithmSettings['coef_epm'], 5, '.', '') ?>">
      <input type="hidden" name="max_ads_per_user" value="<?= (int)$algorithmSettings['max_ads_per_user'] ?>">
      <input type="hidden" name="retest_enabled" value="<?= (int)$algorithmSettings['retest_enabled'] ?>">
      <div class="d-flex flex-wrap align-items-end gap-2 small">
        <div><label class="mb-0">Автостоп: дневной net loss $ (UTC+03)</label><input name="max_loss_usd" type="number" min="0.01" max="1000" step="0.01" class="form-control form-control-sm" style="width:150px" value="<?= $algorithmSettings['max_loss_usd'] === null ? '' : fg_num($algorithmSettings['max_loss_usd'], 2, '.', '') ?>"></div>
        <div><label class="mb-0">Макс. CPC пилота $</label><input name="max_bid_override" type="number" min="0.000001" max="10" step="0.000001" class="form-control form-control-sm" style="width:150px" value="<?= $algorithmSettings['max_bid_override'] === null ? '' : fg_num($algorithmSettings['max_bid_override'], 6, '.', '') ?>"></div>
        <button type="button" class="btn btn-sm btn-outline-primary" onclick="geoSaveCaps()">Сохранить лимиты</button>
        <span class="text-secondary">CPC пилота: строго &gt;0.0001 и ≤0.0002; net loss = расход минус подтверждённый доход. Неполный доход → HOLD.</span>
      </div>
      <div id="gcCapMsg" class="small mt-1"></div>
    </form>
  </div>
</div>

<div id="accountGeo" class="card shadow-sm mb-3 d-none">
  <div class="card-header d-flex justify-content-between align-items-center">
    <b>🌐 Гео всего аккаунта — только дата и страна (без доменов/типов)</b>
    <span class="small text-secondary" id="accMeta"></span>
  </div>
  <div class="table-responsive p-2">
    <table class="table table-sm table-striped mb-0">
      <thead class="table-light"><tr>
        <th>Страна</th><th class="text-end">Дни</th><th class="text-end">Клики</th>
        <th class="text-end">Показы</th><th class="text-end">Доход $</th>
        <th class="text-end">EPM $</th><th class="text-end">EPC $</th><th class="text-end">Ставка $</th>
      </tr></thead>
      <tbody id="accCountryBody"><tr><td colspan="8" class="text-center text-secondary">загрузка…</td></tr></tbody>
    </table>
  </div>
  <div class="small text-secondary px-2 pb-1"><b>Одна строка на страну с доходом</b> — все дни периода собраны в итог; фильтры по умолчанию выключены. Ставка = EPC/2, минимум $0.0001.</div>
  <details class="px-2 pb-1">
    <summary class="small text-secondary">Детализация по дням и гео (для справки)</summary>
    <div class="table-responsive">
      <table class="table table-sm table-striped mb-0">
        <thead class="table-light"><tr><th>Дата</th><th>Гео</th><th class="text-end">Клики</th><th class="text-end">Показы</th><th class="text-end">Доход $</th><th class="text-end">EPM $</th><th class="text-end">EPC $</th></tr></thead>
        <tbody id="accBody"><tr><td colspan="7" class="text-center text-secondary">загрузка…</td></tr></tbody>
      </table>
    </div>
  </details>
  <div class="small text-secondary p-2" id="accKadam"></div>

</div>

<div class="alert alert-light border small" id="geoAlert">
  <b>Автостоп Kadam:</b>
  <?php if ($algorithmSettings['max_loss_usd'] !== null): ?>
    дневной чистый убыток ≥ <b>$<?= fg_num($algorithmSettings['max_loss_usd'], 2) ?></b> по UTC+03; требуется полный свежий доход.
  <?php else: ?>
    legacy: расход ≥ $0.20 и ROI<0 → пауза; на следующий день — retest.
  <?php endif; ?>
  Лимиты Kadam: день $<?= fg_num($campData['dayMoneyLimit'] ?? 0, 2) ?>, всего $<?= fg_num($campData['commonMoneyLimit'] ?? 0, 2) ?>, кликов/день <?= fg_num($campData['dayClickLimit'] ?? 0, 0) ?>.
</div>

<ul class="nav nav-tabs mb-3" role="tablist">
  <li class="nav-item" role="presentation">
    <button class="nav-link active" data-bs-toggle="tab" data-bs-target="#tabCountries" type="button">Страны</button>
  </li>
</ul>
<div class="tab-content" id="geoTabs">
<div class="tab-pane fade show active" id="tabCountries" role="tabpanel">
<div class="table-responsive">
<table class="table table-sm table-striped table-hover align-middle">
<thead class="table-light">
<tr>
  <th>Страна</th><th title="ставка Kadam — можно скорректировать">Ставка Kadam</th><th>Расчёт CPC</th><th>Реклам/юзер</th>
  <th title="уникальный click_id">Уник. посетители</th><th title="уникальный click_id с js=1">JS с click_id</th><th>Показы</th><th>Клики Kadam</th>
  <th>Расход Kadam</th><th>ROI Kadam</th><th>Наш расход</th><th>Доход по стране</th>
  <th title="спенд / клики Kadam">CPC $</th>
  <th title="CPC × 1000">CPM $</th>
  <th title="доход / показы монетизации × 1000">EPM $</th>
  <th title="доход − расход Kadam">Profit $</th>
  <th title="profit / расход Kadam × 100">ROI $</th>
  <th>Сигнал</th>
</tr>
</thead>
<tbody>
<?php if (!$rows): ?>
  <tr><td colspan="18" class="text-center text-secondary">Нет данных за <?= fg_h($day) ?> — проверь статус РК и API Kadam.</td></tr>
<?php endif; ?>
<?php $sumRev = 0.0; $sumMonImpr = 0.0; $geoRevenueComplete = true; foreach ($rows as $cc => $r):
  $bid = null;
  if ($r['kid'] > 0 && isset($bidByCountry[$r['kid']])) $bid = $bidByCountry[$r['kid']];
  elseif ($cc !== '' ) foreach ($bidByCountry as $bd) { /* ставки без id страны не привязать */ break; }
  $signals = [];
  if ($r['k_spend'] >= 0.2 && $r['k_roi'] < 0) $signals[] = fg_badge('убыточно', 'danger');
  if ($bid !== null && $bid['bid'] > 0 && $bid['bid'] < 0.0001) $signals[] = fg_badge('ниже порога аукциона', 'warning');
  if ($r['our_visitors'] > 0 && $r['our_js'] === 0) $signals[] = fg_badge('JS не сработал', 'danger');
  if (!$signals) $signals[] = fg_badge('норма', 'success');
  $rowRevenue = (float)($r['taco_rev'] ?? 0) + (float)($mybidByCc[$r['cc']] ?? 0);
  $hasRev = isset($tacoByCc[$r['cc']]) || array_key_exists($r['cc'], $mybidByCc);
  if ($r['k_spend'] > 0 && !$hasRev) $geoRevenueComplete = false;
  $revSrc = (isset($tacoByCc[$r['cc']]) ? 'Taco ' : '') . (array_key_exists($r['cc'], $mybidByCc) ? 'MyBid' : '');
  if ($r['k_spend'] > 0 && !$hasRev) $signals[] = fg_badge('нет geo-дохода', 'secondary');
  $monImpr = (int)($mybidImprByCc[$r['cc']] ?? 0);
  if ($monImpr <= 0) $monImpr = (float)$r['k_views'];
  $cpc = $r['k_clicks'] > 0 ? $r['k_spend'] / $r['k_clicks'] : 0.0;
  $cpm = $cpc * 1000;
  $epm = $hasRev && $monImpr > 0 ? $rowRevenue / $monImpr * 1000 : null;
  $profit = $hasRev ? $rowRevenue - $r['k_spend'] : null;
  $roi = $hasRev && $r['k_spend'] > 0 ? $profit / $r['k_spend'] * 100 : null;
  if ($hasRev) { $sumRev += $rowRevenue; $sumMonImpr += $monImpr; }
?>
<tr data-cc="<?= fg_h(strtoupper($r['cc'])) ?>" data-kid="<?= (int)$r['kid'] ?>">
  <td title="<?= fg_h($r['title']) ?>"><b><?= fg_h($r['cc'] !== '' ? $r['cc'] : ('K' . $r['kid'])) ?></b></td>
  <td><?php if ($bid !== null): ?>
    <?php $pilotMaxBid = $algorithmSettings['max_bid_override'] === null ? null : min(0.0002, (float)$algorithmSettings['max_bid_override']); ?>
    <input type="number" step="<?= $pilotMaxBid === null ? '0.0001' : '0.000001' ?>" min="<?= $pilotMaxBid === null ? '0.0001' : '0.000101' ?>" max="<?= $pilotMaxBid === null ? '0.0215' : fg_num($pilotMaxBid, 6, '.', '') ?>" class="form-control form-control-sm geo-bid" style="width:88px;display:inline-block;font-size:11px;padding:0 3px" value="<?= fg_num($bid['bid'], 6, '.', '') ?>" data-kid="<?= (int)$r['kid'] ?>" title="lead $<?= fg_num($bid['lead'], 4) ?> — CPC пилота строго >0.0001 и не выше заданного cap; сохранение пишет полную карту" onchange="geoSetBid(this)">
    <?php else: ?><span class="text-secondary">—</span><?php endif; ?></td>
  <td data-suggest class="text-secondary">—</td>
  <td data-ads-user class="text-secondary">—</td>
  <td title="сырых кликов: <?= (int)$r['our_clicks'] ?>"><?= (int)$r['our_visitors'] ?></td>
  <td><?= (int)$r['our_js'] ?></td>
  <td><?= fg_num($r['k_views'], 0) ?></td>
  <td><?= fg_num($r['k_clicks'], 0) ?></td>
  <td>$<?= fg_num($r['k_spend'], 4) ?></td>
  <td style="<?= $r['k_roi'] < 0 ? 'color:#b00;font-weight:700' : 'color:#080' ?>"><?= fg_num($r['k_roi'], 1) ?>%</td>
  <td><?= $r['our_cost'] !== null ? '$' . fg_num($r['our_cost'], 4) : '<span class="text-secondary">н/д</span>' ?></td>
  <td><?= $hasRev ? '$' . fg_num($rowRevenue, 4) . ' <span class="text-secondary small">' . fg_h($revSrc) . '</span>' : '<span class="text-secondary" title="нет прямой geo-атрибуции">н/д</span>' ?></td>
  <td>$<?= fg_num($cpc, 6) ?></td>
  <td>$<?= fg_num($cpm, 4) ?></td>
  <td><?= $epm === null ? '<span class="text-secondary">н/д</span>' : '$' . fg_num($epm, 4) ?></td>
  <td style="color:<?= $profit !== null && $profit < 0 ? '#b00' : '#080' ?>"><?= $profit === null ? '<span class="text-secondary">н/д</span>' : (($profit < 0 ? '−' : '') . '$' . fg_num(abs($profit), 4)) ?></td>
  <td style="color:<?= $roi !== null && $roi < 0 ? '#b00' : '#080' ?>"><?= $roi === null ? 'н/д' : fg_num($roi, 1) . '%' ?></td>
  <td><?= implode(' ', $signals) ?></td>
</tr>
<?php endforeach; ?>
</tbody>
<tfoot class="table-light">
<tr><th>ИТОГО</th><th></th><th></th><th></th><th><?= (int)$ourTotalVisitors ?></th><th><?= (int)$ourTotalJs ?></th><th><?= fg_num($kTotalViews, 0) ?></th><th><?= fg_num($kTotalClicks, 0) ?></th>
<th>$<?= fg_num($kTotalSpend, 4) ?></th><th></th><th>$<?= fg_num($ourTotalCost, 4) ?></th>
<th><?= $domainRev === null ? 'н/д' : '$' . fg_num($domainRev, 4) ?> <span class="text-secondary small">весь домен, без geo</span></th>
<th>$<?= fg_num($kTotalClicks > 0 ? $kTotalSpend / $kTotalClicks : 0, 6) ?></th>
<th>$<?= fg_num($kTotalClicks > 0 ? ($kTotalSpend / $kTotalClicks) * 1000 : 0, 4) ?></th>
  <th><?= $geoRevenueComplete && $sumMonImpr > 0 ? '$' . fg_num($sumRev / $sumMonImpr * 1000, 4) : 'н/д' ?></th>
  <th><?= $geoRevenueComplete ? (($sumRev - $kTotalSpend < 0 ? '−' : '') . '$' . fg_num(abs($sumRev - $kTotalSpend), 4)) : 'н/д' ?></th>
  <th><?= $geoRevenueComplete && $kTotalSpend > 0 ? fg_num(($sumRev - $kTotalSpend) / $kTotalSpend * 100, 1) . '%' : 'н/д' ?></th>
<th></th></tr>
</tfoot>
</table>
</div><!-- /table-responsive -->
</div><!-- /tabCountries -->


</div><!-- /tab-content -->

<?php if ($cloneClickErr): ?>
<div class="alert alert-warning m-3">Наши клики по этой БД недоступны CRM-пользователю — показываем только данные Kadam.</div>
<?php endif; ?>
<div class="small text-secondary px-3 pb-3">
  Расход Kadam — из <code>/stats/extended pathIds=[130]</code>, окно <?= fg_h($window['from']) ?>…<?= fg_h($toInclusive) ?> UTC+03. Наши клики и расход — из <code><?= fg_h($clone) ?>.clicks</code>, те же timestamp bounds, уникальные метрики по <code>click_id</code>.
  Доход по стране: MyBid MCP (`run_report` с разрезами tag_id + country) и Takoloco, где есть зоны. Где geo-атрибуции нет — честно «н/д».
  Kadam округляет суммы в country-срезе до $0.01, поэтому итог по строкам может отличаться от general-итога РК.
</div>

<script>
const GEO_API = 'api_buy_console.php';
const GEO_DID = <?= (int)$domainId ?>;
const GEO_CSRF = <?= json_encode(csrf_token()) ?>;
const GEO_CAP_FORM = document.getElementById('gcCapsForm');
const GEO_CAPS = {maxLossUsd:GEO_CAP_FORM?.dataset.maxLossUsd || null,maxBid:GEO_CAP_FORM?.dataset.maxBidOverride || null};
const GEO_CID = <?= (int)$cid ?>;
let GEO_ROWS = [], GEO_ACCOUNT = false;
const geoEsc = s => String(s ?? '').replace(/[&<>"']/g, c => ({'&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;',"'":'&#39;'}[c]));
async function geoFetch(url, opts) {
  const ctl = new AbortController(), timer = setTimeout(() => ctl.abort(), 30000);
  try {
    const r = await fetch(url, Object.assign({}, opts || {}, {signal: ctl.signal}));
    if (!r.ok) throw new Error('HTTP ' + r.status);
    return await r.json();
  } finally { clearTimeout(timer); }
}
function geoMsg(text, ok) {
  document.getElementById('gcMsg').innerHTML = '<div class="alert alert-' + (ok ? 'success' : 'danger') + ' py-1">' + geoEsc(text) + '</div>';
}
async function geoSetBid(input) {
  const kid = input.dataset.kid;
  const bid = Number(input.value);
  const pilotMax = GEO_CAPS.maxBid === null ? null : Math.min(0.0002, Number(GEO_CAPS.maxBid));
  const validBid = pilotMax === null ? (bid >= 0.0001 && bid <= 0.0215) : (Number.isFinite(bid) && bid > 0.0001 && bid <= pilotMax);
  if (!validBid) {
    geoMsg(pilotMax === null ? 'ставка вне диапазона 0.0001..0.0215' : 'для пилота CPC должен быть >0.0001 и ≤' + pilotMax, false);
    input.style.borderColor = '#dc2626';
    return;
  }
  input.style.borderColor = '#999';
  const fd = new FormData();
  fd.set('action', 'set_bid'); fd.set('domain_id', String(GEO_DID));
  fd.set('campaign_id', String(GEO_CID)); fd.set('countries', String(kid));
  fd.set('bid', String(bid)); fd.set('_csrf', GEO_CSRF);
  try {
    const r = await geoFetch(GEO_API, {method:'POST', body:fd});
    input.style.borderColor = r.success ? '#16a34a' : '#dc2626';
    geoMsg(r.success ? ('Страна ' + kid + ': ставка ' + bid + ' сохранена, backup=' + r.backup) : r.error, r.success);
    if (r.success) setTimeout(() => { input.style.borderColor = ''; }, 2500);
  } catch (e) { input.style.borderColor = '#dc2626'; geoMsg(e.message, false); }
}
async function geoSaveCaps() {
  const form = document.getElementById('gcCapsForm');
  const fd = new FormData(form);
  fd.set('action', 'save_algorithm');
  fd.set('domain_id', String(GEO_DID));
  fd.set('campaign_id', String(GEO_CID));
  fd.set('_csrf', GEO_CSRF);
  const msg = document.getElementById('gcCapMsg');
  try {
    const r = await geoFetch(GEO_API, {method:'POST', body:fd});
    msg.textContent = r.success ? 'лимиты сохранены для CID ' + GEO_CID : (r.error || 'ошибка сохранения');
    msg.className = 'small mt-1 ' + (r.success ? 'text-success' : 'text-danger');
    if (r.success) setTimeout(() => location.reload(), 500);
  } catch (e) {
    msg.textContent = e.message;
    msg.className = 'small mt-1 text-danger';
  }
}

function geoToggleAccount() {
  GEO_ACCOUNT = !GEO_ACCOUNT;
  document.getElementById('accountGeo').classList.toggle('d-none', !GEO_ACCOUNT);
  document.getElementById('geoTabs').classList.toggle('d-none', GEO_ACCOUNT);
  document.getElementById('geoAlert').classList.toggle('d-none', GEO_ACCOUNT);
  document.getElementById('gcAccountBtn').textContent = GEO_ACCOUNT ? '↩ К домену' : '🌐 Весь аккаунт';
  document.getElementById('gcMode').textContent = GEO_ACCOUNT ? 'аккаунт: все кампании и теги' : '';
  geoRefresh(1);
}
async function geoLoadAccount(fresh) {
  const from = document.getElementById('gcFrom').value;
  const to = document.getElementById('gcTo').value;
  const r = await geoFetch(GEO_API + '?action=account_geo&from=' + encodeURIComponent(from) + '&to=' + encodeURIComponent(to) + '&min_epm=' + encodeURIComponent(document.getElementById('gcMinEpm').value) + '&fresh=' + (fresh ? 1 : 0));
  if (!r.success) throw new Error(r.error || 'account_geo');
  const countryBody = document.getElementById('accCountryBody');
  countryBody.innerHTML = (r.countries || []).map(x =>
    '<tr><td><b>' + geoEsc(x.cc) + '</b></td>' +
    '<td class="text-end">' + Number(x.days).toFixed(0) + '</td>' +
    '<td class="text-end">' + Number(x.clicks).toFixed(0) + '</td>' +
    '<td class="text-end">' + Number(x.impressions).toFixed(0) + '</td>' +
    '<td class="text-end">$' + Number(x.money).toFixed(4) + '</td>' +
    '<td class="text-end">' + (x.epm === null ? 'н/д' : '$' + Number(x.epm).toFixed(4)) + '</td>' +
    '<td class="text-end">$' + Number(x.epc).toFixed(6) + '</td>' +
    '<td class="text-end">$' + Number(x.suggested_bid).toFixed(6) + '</td></tr>').join('') ||
    '<tr><td colspan="8" class="text-center text-secondary">нет данных</td></tr>';
  const body = document.getElementById('accBody');
  body.innerHTML = (r.rows || []).map(x =>
    '<tr><td>' + geoEsc(x.date) + '</td><td><b>' + geoEsc(x.cc) + '</b></td>' +
    '<td class="text-end">' + Number(x.clicks).toFixed(0) + '</td>' +
    '<td class="text-end">' + Number(x.impressions).toFixed(0) + '</td>' +
    '<td class="text-end">$' + Number(x.money).toFixed(4) + '</td>' +
    '<td class="text-end">' + (x.epm === null ? 'н/д' : '$' + Number(x.epm).toFixed(4)) + '</td>' +
    '<td class="text-end">$' + Number(x.epc).toFixed(6) + '</td></tr>').join('') ||
    '<tr><td colspan="7" class="text-center text-secondary">нет данных</td></tr>';
  const src = r.snapshot?.sources || {};
  const srcText = ['kadam','mybid'].map(k => k + ':' + (src[k]?.status || 'unknown') + (src[k]?.fetched_at ? '@' + src[k].fetched_at : '')).join(' · ');
  document.getElementById('accMeta').textContent = r.from + '…' + r.to + ' UTC+03 · кампаний ' + r.campaigns +
    ' · стран ' + (r.countries || []).length + ' · EPM>' + r.min_epm + ' · ' + srcText + (r.cached ? ' · кэш' : '');
  const k = (r.kadam || []).slice(0, 25);
  document.getElementById('accKadam').innerHTML = '<b>Kadam, geo UTC+03 window:</b> ' +
    k.map(x => geoEsc(x.cc) + ' ' + Number(x.clicks).toFixed(0) + 'кл/$' + Number(x.spend).toFixed(2)).join(' · ');
  document.getElementById('gcUpdated').textContent = 'аккаунт обновлён ' + new Date().toISOString().slice(11, 19) + ' UTC';
  geoMsg('Загружено дата×гео: ' + (r.rows || []).length, true);
}
async function geoRefresh(fresh) {
  try {
    if (GEO_ACCOUNT) { await geoLoadAccount(fresh); return; }
    const from = document.getElementById('gcFrom').value;
    const to = document.getElementById('gcTo').value;
    const top = await geoFetch(GEO_API + '?action=top_countries&domain_id=' + GEO_DID + '&campaign_id=' + GEO_CID + '&from=' + encodeURIComponent(from) + '&to=' + encodeURIComponent(to) + '&fresh=' + (fresh ? 1 : 0));
    if (!top.success) throw new Error(top.error || 'top_countries');
    GEO_ROWS = top.rows || [];
    const src = top.snapshot?.sources || {};
    const srcText = ['kadam','mybid','clicks'].map(k => k + ':' + (src[k]?.status || 'unknown') + (src[k]?.fetched_at ? '@' + src[k].fetched_at : '')).join(' · ');
    document.getElementById('gcUpdated').textContent = 'окно ' + top.from + '…' + top.to + ' UTC+03 · JS-ID ' + Number(top.visitors).toFixed(0) + ' · ' + srcText + ' · ' + String(top.snapshot?.snapshot_id || '').slice(0,12);
    document.querySelectorAll('#tabCountries tbody tr[data-cc]').forEach(tr => {
      const cc = (tr.dataset.cc || '').toUpperCase();
      const r = GEO_ROWS.find(x => x.cc === cc);
      const decision = (top.decisions || []).find(x => x.scope?.country_cc === cc);
      const s1 = tr.querySelector('[data-suggest]'), s2 = tr.querySelector('[data-ads-user]');
      if (r && s1) {
        if (!decision || decision.decision !== 'shadow_candidate') {
          s1.textContent = 'HOLD'; s1.className = 'text-secondary';
          s1.title = decision?.reason_code || r.hold_reason || 'недостаточно данных';
        } else {
          s1.textContent = 'SHADOW ' + Number(decision.recommended_bid).toFixed(6);
          s1.className = 'text-primary';
          s1.title = decision.algorithm_version + ' · ' + decision.reason_code + ' · ' + decision.applied_state;
        }
      }
      if (r && s2) s2.textContent = r.ads_per_user === null || r.ads_per_user === undefined ? 'н/д' : Number(r.ads_per_user).toFixed(1);
    });
    geoMsg('Загружено стран: ' + GEO_ROWS.length, true);
  } catch (e) { geoMsg('Ошибка загрузки: ' + e.message, false); }
}
geoRefresh(0);
</script>
