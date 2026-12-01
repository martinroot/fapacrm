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

// Список РК для аккаунтного режима: применяем выбранное гео к конкретной кампании.
$targetCampaigns = [];
$q = $db->query("SELECT d.id, d.domain, c.campaign_id FROM crm_domains d
                 JOIN crm_buy_campaigns c ON c.domain_id=d.id AND c.is_enabled=1
                 ORDER BY d.domain");
while ($q && ($tc = $q->fetch_assoc())) $targetCampaigns[] = $tc;

$day = gmdate('Y-m-d');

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

$domain = null;
if ($domainId > 0) {
  $q = $db->query('SELECT id, domain, db_name FROM crm_domains WHERE id=' . (int)$domainId . ' LIMIT 1');
  if ($q) $domain = $q->fetch_assoc();
}
if (!$domain) { echo '<div class="alert alert-warning m-3">Домен не найден.</div>'; return; }

$cid = 0;
$q = $db->query('SELECT campaign_id FROM crm_buy_campaigns WHERE domain_id=' . (int)$domainId . ' AND is_enabled=1 LIMIT 1');
if ($q && ($x = $q->fetch_row())) $cid = (int)$x[0];
if ($cid <= 0) { echo '<div class="alert alert-warning m-3">Активная РК домена в реестре не найдена.</div>'; return; }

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
  'filters' => ['dateFrom' => $day, 'dateTo' => $day, 'timezone' => 0],
]);

// Паблишеры (site/placement) из Kadam — для второй вкладки.
$sitesResp = fg_curl_json($api . '/stats/sites', $token, [
  'page' => 1, 'perPage' => 100, 'filters' => ['campaignIds' => [$cid], 'view' => 'all'],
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
    'our_clicks' => 0, 'our_cost' => 0.0, 'our_live' => 0,
    'taco_rev' => 0.0, 'taco_imp' => 0,
  ];
}

// Наши клики: код страны хранится в `country`, fallback — c3 (макрос Kadam)
$clone = (string)$domain['db_name'];
$cloneClickErr = false;
if ($clone !== '' && preg_match('/^[A-Za-z0-9_]+$/', $clone)) {
  try {
    $q = $db->query("SELECT UPPER(COALESCE(NULLIF(country,''),c3)) cc, COUNT(*) n,
                            ROUND(SUM(cost),6) cost, SUM(js>0) live
                       FROM `$clone`.clicks
                      WHERE ts >= UTC_DATE() AND campaign_id='" . $db->real_escape_string((string)$cid) . "'
                      GROUP BY cc");
  } catch (Throwable $e) { $q = false; $cloneClickErr = true; }
  if ($q) while ($x = $q->fetch_assoc()) {
    $cc = strtoupper(trim((string)$x['cc']));
    if ($cc === '') continue;
    if (!isset($rows[$cc])) $rows[$cc] = [
      'cc'=>$cc,'kid'=>(int)($ccToId[$cc] ?? 0),'title'=>$cc,'k_views'=>0,'k_clicks'=>0,
      'k_spend'=>0.0,'k_roi'=>0.0,'k_ctr'=>0.0,'our_clicks'=>0,'our_cost'=>0.0,'our_live'=>0,
      'taco_rev'=>0.0,'taco_imp'=>0,
    ];
    $rows[$cc]['our_clicks'] = (int)$x['n'];
    $rows[$cc]['our_cost'] = (float)$x['cost'];
    $rows[$cc]['our_live'] = (int)$x['live'];
  }
}

// Метрики по паблишерам из наших кликов: c1 = site_id из макроса Kadam.
$pubOur = [];
if ($clone !== '' && preg_match('/^[A-Za-z0-9_]+$/', $clone)) {
  try {
    $q = $db->query("SELECT c1, COUNT(*) n, SUM(js>0) js_ok, ROUND(SUM(cost),6) cost,
                            ROUND(SUM(revenue),6) rev
                       FROM `$clone`.clicks
                      WHERE ts >= UTC_DATE() AND campaign_id='" . $db->real_escape_string((string)$cid) . "'
                        AND c1<>'' GROUP BY c1");
  } catch (Throwable $e) { $q = false; }
  if ($q) while ($x = $q->fetch_assoc()) {
    $pubOur[(string)$x['c1']] = [
      'clicks' => (int)$x['n'], 'js_ok' => (int)$x['js_ok'],
      'js_pct' => (int)$x['n'] > 0 ? round((int)$x['js_ok'] / (int)$x['n'] * 100, 1) : 0.0,
      'cost' => (float)$x['cost'], 'rev' => (float)$x['rev'],
    ];
  }
}

// События входной страницы: JS-ready, 10s+ видео, просмотры на пользователя.
$landBySite = []; $landWatch = 0; $landUsers = 0; $landViews = 0;
if ($clone !== '' && preg_match('/^[A-Za-z0-9_]+$/', $clone)) {
  try {
    $q = $db->query("SELECT site_ref, SUM(event_type='video_watch10') w10,
                            COUNT(DISTINCT uiq) users,
                            SUM(CASE WHEN event_type='page_view' THEN views ELSE 0 END) views
                       FROM `$clone`.landing_events WHERE ts >= UTC_DATE() GROUP BY site_ref");
    if ($q) while ($x = $q->fetch_assoc()) {
      $landBySite[(string)$x['site_ref']] = [
        'w10' => (int)$x['w10'], 'users' => (int)$x['users'], 'views' => (int)$x['views'],
      ];
      $landWatch += (int)$x['w10']; $landUsers += (int)$x['users']; $landViews += (int)$x['views'];
    }
  } catch (Throwable $e) { /* таблицы нет — метрики н/д */ }
}
$viewsPerUser = $landUsers > 0 ? $landViews / $landUsers : null;

// Глубина: VibeMetrics считает её по домену, связи паблишер↔сессия нет.
$vmDepth = null;
$q = $db->query("SELECT meta_json FROM crm_finance_ticks WHERE domain_id=" . (int)$domainId
              . " AND kind='metric' AND connector='vibemetrics_today' ORDER BY ts DESC LIMIT 1");
if ($q && ($x = $q->fetch_row())) {
  $vmMeta = json_decode((string)$x[0], true);
  if (is_array($vmMeta)) $vmDepth = $vmMeta['depth'] ?? null;
}

// Доход по стране: Takoloco отдаёт Code2; MyBid MCP — country.
$q = $db->query("SELECT params_json FROM crm_cron_jobs WHERE connector='tacoloco_revenue'
                  AND domain_id=" . (int)$domainId . " AND is_enabled=1 LIMIT 1");
$tacoOn = false;
if ($q && ($x = $q->fetch_row())) {
  $tp = json_decode((string)$x[0], true);
  $ttoken = (string)($tp['token'] ?? '');
  $base = rtrim((string)($tp['base_url'] ?? 'https://api.tacolo.co'), '/');
  if ($ttoken !== '') {
    $tacoOn = true;
    $u = $base . '/publisher/v1/statistics/push/country?' . http_build_query(
      ['startDate' => $day, 'endDate' => $day, 'token' => $ttoken], '', '&', PHP_QUERY_RFC3986);
    $t = fg_curl_json($u, '', null);
    foreach ((array)($t['json']['data'] ?? $t['json'] ?? []) as $one) {
      if (!is_array($one)) continue;
      $cc = strtoupper((string)($one['Code2'] ?? ''));
      if ($cc === '' || !isset($rows[$cc])) continue;
      $rows[$cc]['taco_rev'] += (float)($one['Revenue'] ?? 0);
      $rows[$cc]['taco_imp'] += (int)($one['Impressions'] ?? 0);
    }
  }
}

// Доход по стране из MyBid MCP: реальный money по tag_id и разрезу country.
$mybidByCc = []; $mybidImprByCc = [];
$q = $db->query("SELECT params_json FROM crm_cron_jobs WHERE connector='mybid_revenue_tag'
                  AND domain_id=" . (int)$domainId . " AND is_enabled=1 LIMIT 1");
if ($q && ($x = $q->fetch_row()) && MyBidMcp::available()) {
  $mp = json_decode((string)$x[0], true);
  $tagId = MyBidMcp::tagId((string)($mp['tag_name'] ?? ''));
  if ($tagId > 0) {
    try {
      $rep = MyBidMcp::report($tagId, $day, ['country']);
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
$domainRev = 0.0;
$q = $db->query("SELECT ROUND(SUM(amount),6) FROM crm_finance_daily
                  WHERE domain_id=" . (int)$domainId . " AND kind='revenue' AND d='" . $day . "'");
if ($q && ($x = $q->fetch_row())) $domainRev = (float)$x[0];

$guardState = [];
$rawState = @file_get_contents('/var/lib/kadam-buy-guard-v1.json');
if ($rawState !== false) { $gs = json_decode($rawState, true); if (is_array($gs)) $guardState = $gs[(string)$cid] ?? []; }

$kTotalSpend = 0.0; $kTotalClicks = 0.0; $kTotalViews = 0.0;
$ourTotalClicks = 0; $ourTotalCost = 0.0;
foreach ($rows as $r) {
  $kTotalSpend += $r['k_spend']; $kTotalClicks += $r['k_clicks']; $kTotalViews += $r['k_views'];
  $ourTotalClicks += $r['our_clicks']; $ourTotalCost += $r['our_cost'];
}
uasort($rows, static function ($a, $b) {
  $c = ($b['k_clicks'] ?? 0) <=> ($a['k_clicks'] ?? 0);
  if ($c !== 0) return $c;
  return ($b['our_clicks'] ?? 0) <=> ($a['our_clicks'] ?? 0);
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
    <?= fg_badge('доход $' . fg_num($domainRev, 4), $domainRev > 0 ? 'success' : 'danger') ?>
    <?= fg_badge('JS ' . ($clkAll = array_sum(array_column($pubOur, 'js_ok'))) . '/' . (int)array_sum(array_column($pubOur, 'clicks')), 'info') ?>
    <a class="btn btn-sm btn-outline-secondary" href="menu.php?page=finance">← Finance</a>
    <span class="small text-secondary" id="gcUpdated"></span>
  </div>
  <div class="card-body p-2">
    <div class="row g-2 small align-items-end">
      <div class="col-auto">
        <label class="form-label mb-0">Период</label>
        <select id="gcDays" class="form-select form-select-sm" style="width:110px">
          <option value="1">1 день</option><option value="3">3 дня</option>
          <option value="7" selected>7 дней</option><option value="14">2 недели</option><option value="30">30 дней</option>
        </select>
      </div>
      <div class="col-auto"><label class="form-label mb-0">коэф. CPC</label><input id="gcCoefCpc" class="form-control form-control-sm" style="width:85px" value="0.5"></div>
      <div class="col-auto"><label class="form-label mb-0">коэф. EPM</label><input id="gcCoefEpm" class="form-control form-control-sm" style="width:85px" value="1"></div>
      <div class="col-auto"><label class="form-label mb-0">реклам/юзер</label><input id="gcMaxAds" class="form-control form-control-sm" style="width:95px" value="20"></div>
      <div class="col-auto"><label class="form-label mb-0">мин. расход $</label><input id="gcMinSpend" class="form-control form-control-sm" style="width:95px" value="0.20"></div>
      <div class="col-auto"><label class="form-label mb-0">макс. убыток %</label><input id="gcMaxLoss" class="form-control form-control-sm" style="width:100px" value="0"></div>
      <div class="col-auto"><label class="form-label mb-0">топ стран</label><input id="gcTopN" class="form-control form-control-sm" style="width:80px" value="10"></div>
    </div>
    <div class="row g-2 small mt-1">
      <div class="col-auto"><label class="form-label mb-0">Тест: расход $</label><input id="gcTestSpend" class="form-control form-control-sm" style="width:95px" value="0.50"></div>
      <div class="col-auto"><label class="form-label mb-0">мин. кликов</label><input id="gcTestClicks" class="form-control form-control-sm" style="width:95px" value="100"></div>
      <div class="col-auto"><label class="form-label mb-0">порог ROI %</label><input id="gcTestRoi" class="form-control form-control-sm" style="width:95px" value="-100"></div>
      <div class="col-auto"><label class="form-label mb-0">часов</label><input id="gcTestHours" class="form-control form-control-sm" style="width:75px" value="24"></div>
    </div>
    <div class="mt-2 d-flex flex-wrap gap-1">
      <button class="btn btn-sm btn-outline-primary" onclick="geoRefresh(1)">⟳ Kadam + MyBid</button>
      <button id="gcAccountBtn" class="btn btn-sm btn-outline-dark" onclick="geoToggleAccount()">🌐 Весь аккаунт</button>
      <label class="small text-secondary align-self-center mb-0">EPM &gt;</label>
      <input id="gcMinEpm" class="form-control form-control-sm" style="width:85px" value="0" title="только строки с EPM больше порога; 0 = без фильтра" onchange="geoRefresh(1)">
      <label class="small text-secondary align-self-center mb-0">CPC &gt;</label>
      <input id="gcMinCpc" class="form-control form-control-sm" style="width:95px" value="0.0001" title="нижняя граница CPC при применении">
      <label class="small text-secondary align-self-center mb-0">CPC &lt;</label>
      <input id="gcMaxCpc" class="form-control form-control-sm" style="width:95px" value="0.0002" title="верхняя граница CPC при применении">
      <span id="gcMode" class="small text-secondary align-self-center"></span>
      <button class="btn btn-sm btn-outline-info geo-domain-only" onclick="geoApplySettings()">💾 Алгоритм</button>
      <button class="btn btn-sm btn-warning geo-domain-only" onclick="geoTest('on')">🧪 Тест</button>
      <button class="btn btn-sm btn-outline-warning geo-domain-only" onclick="geoTest('off')">✕ Снять тест</button>
      <button class="btn btn-sm btn-success geo-domain-only" onclick="geoApplyBids()">✅ Применить ставки</button>
      <button class="btn btn-sm btn-outline-success geo-domain-only" onclick="geoAct('campaign_activate')">📤 На модерацию</button>
    </div>
    <div id="gcMsg" class="mt-2 small"></div>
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
        <th></th><th>Страна</th><th class="text-end">Дни</th><th class="text-end">Клики</th>
        <th class="text-end">Показы</th><th class="text-end">Доход $</th>
        <th class="text-end">EPM $</th><th class="text-end">EPC $</th><th class="text-end">Ставка $</th>
      </tr></thead>
      <tbody id="accCountryBody"><tr><td colspan="9" class="text-center text-secondary">загрузка…</td></tr></tbody>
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
  <div class="p-2 d-flex flex-wrap align-items-center gap-1" id="accActions">
    <label class="small mb-0">Применить к РК:</label>
    <select id="gcTargetCid" class="form-select form-select-sm" style="width:260px">
      <?php foreach ($targetCampaigns as $tc): ?>
        <option value="<?= (int)$tc['campaign_id'] ?>"><?= fg_h($tc['domain']) ?> · <?= (int)$tc['campaign_id'] ?></option>
      <?php endforeach; ?>
    </select>
    <button class="btn btn-sm btn-outline-secondary" onclick="accSelectAll(true)">✓ Выделить все</button>
    <button class="btn btn-sm btn-outline-secondary" onclick="accSelectAll(false)">✗ Снять все</button>
    <button class="btn btn-sm btn-primary" onclick="accApply()" title="CPC = EPC/2, минимум $0.0001; сохранить алгоритм и отправить на модерацию">✅ Применить + модерация</button>
  </div>
</div>

<div class="alert alert-light border small" id="geoAlert">
  <b>Алгоритм закупа:</b> активная РК с расходом ≥ $0.20 и отрицательным ROI → гард ставит на паузу;
  на следующий день — retest. Сейчас:
  <?php if ($guardState): ?>
    off_day=<b><?= fg_h($guardState['off_day'] ?? '—') ?></b>,
    spend_at_off=$<?= fg_num($guardState['cost'] ?? 0, 4) ?>,
    rev=$<?= fg_num($guardState['rev'] ?? 0, 4) ?>,
    resume_spend=$<?= fg_num($guardState['resume_spend'] ?? 0, 4) ?>.
  <?php else: ?>состояние гарда для этой РК пустое (пауз не было).<?php endif; ?>
  Лимиты: день $<?= fg_num($campData['dayMoneyLimit'] ?? 0, 2) ?>,
  всего $<?= fg_num($campData['commonMoneyLimit'] ?? 0, 2) ?>,
  кликов/день <?= fg_num($campData['dayClickLimit'] ?? 0, 0) ?>.
</div>

<ul class="nav nav-tabs mb-3" role="tablist">
  <li class="nav-item" role="presentation">
    <button class="nav-link active" data-bs-toggle="tab" data-bs-target="#tabCountries" type="button">Страны</button>
  </li>
  <li class="nav-item" role="presentation">
    <button class="nav-link" data-bs-toggle="tab" data-bs-target="#tabPublishers" type="button">
      Паблишеры <span class="badge text-bg-secondary"><?= (int)$siteTotal ?></span>
    </button>
  </li>
</ul>
<div class="tab-content" id="geoTabs">
<div class="tab-pane fade show active" id="tabCountries" role="tabpanel">
<div class="table-responsive">
<table class="table table-sm table-striped table-hover align-middle">
<thead class="table-light">
<tr>
  <th>Страна</th><th>Ставка Kadam</th><th>Расчёт CPC</th><th>Реклам/юзер</th><th>✓</th><th>Показы</th><th>Клики Kadam</th>
  <th>Расход Kadam</th><th>ROI Kadam</th><th>Наши клики</th><th>Наш расход</th>
  <th>JS-живые</th><th>Доход по стране</th>
  <th title="spend / показы Kadam × 1000">CPM $</th>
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
<?php $sumRev = 0.0; $sumMonImpr = 0.0; foreach ($rows as $cc => $r):
  $bid = null;
  if ($r['kid'] > 0 && isset($bidByCountry[$r['kid']])) $bid = $bidByCountry[$r['kid']];
  elseif ($cc !== '' ) foreach ($bidByCountry as $bd) { /* ставки без id страны не привязать */ break; }
  $signals = [];
  if ($r['k_spend'] >= 0.2 && $r['k_roi'] < 0) $signals[] = fg_badge('убыточно', 'danger');
  if ($bid !== null && $bid['bid'] > 0 && $bid['bid'] < 0.0001) $signals[] = fg_badge('ниже порога аукциона', 'warning');
  if ($r['our_clicks'] > 0 && $r['our_live'] === 0) $signals[] = fg_badge('JS не сработал', 'danger');
  if (!$signals) $signals[] = fg_badge('норма', 'success');
  $mbRev = $mybidByCc[$r['cc']] ?? null;
  $revCountry = (float)($r['taco_rev'] ?? 0) + (float)($mbRev ?? 0);
  $revSrc = ($tacoOn ? 'Taco ' : '') . ($mbRev !== null ? 'MyBid' : '');
  $hasRev = ($mbRev !== null || $tacoOn);
  if ($r['our_clicks'] > 0 && !$hasRev) $signals[] = fg_badge('нет geo-дохода', 'secondary');
  $monImpr = (int)($mybidImprByCc[$r['cc']] ?? 0);
  if ($monImpr <= 0) $monImpr = (float)$r['k_views'];
  $cpm = $r['k_views'] > 0 ? $r['k_spend'] / $r['k_views'] * 1000 : 0.0;
  $epm = $monImpr > 0 ? $revCountry / $monImpr * 1000 : 0.0;
  $profit = $revCountry - $r['k_spend'];
  $roi = $r['k_spend'] > 0 ? $profit / $r['k_spend'] * 100 : null;
  $sumRev += $revCountry; $sumMonImpr += $monImpr;
?>
<tr data-cc="<?= fg_h(strtoupper($r['cc'])) ?>" data-kid="<?= (int)$r['kid'] ?>">
  <td title="<?= fg_h($r['title']) ?>"><b><?= fg_h($r['cc'] !== '' ? $r['cc'] : ('K' . $r['kid'])) ?></b></td>
  <td><?= $bid !== null ? '$' . fg_num($bid['bid'], 6) . ' <span class="text-secondary small">lead $' . fg_num($bid['lead'], 4) . '</span>' : '<span class="text-secondary">—</span>' ?></td>
  <td data-suggest class="text-secondary">—</td>
  <td data-ads-user class="text-secondary">—</td>
  <td><input type="checkbox" class="geo-pick" checked data-kid="<?= (int)$r['kid'] ?>"></td>
  <td><?= fg_num($r['k_views'], 0) ?></td>
  <td><?= fg_num($r['k_clicks'], 0) ?></td>
  <td>$<?= fg_num($r['k_spend'], 4) ?></td>
  <td style="<?= $r['k_roi'] < 0 ? 'color:#b00;font-weight:700' : 'color:#080' ?>"><?= fg_num($r['k_roi'], 1) ?>%</td>
  <td><?= (int)$r['our_clicks'] ?></td>
  <td>$<?= fg_num($r['our_cost'], 4) ?></td>
  <td><?= (int)$r['our_live'] ?></td>
  <td><?= $hasRev ? '$' . fg_num($revCountry, 4) . ' <span class="text-secondary small">' . fg_h($revSrc) . '</span>' : '<span class="text-secondary" title="нет geo-атрибуции ни из MyBid, ни из Takoloco">н/д</span>' ?></td>
  <td>$<?= fg_num($cpm, 4) ?></td>
  <td>$<?= fg_num($epm, 4) ?></td>
  <td style="color:<?= $profit < 0 ? '#b00' : '#080' ?>"><?= $profit < 0 ? '−' : '' ?>$<?= fg_num(abs($profit), 4) ?></td>
  <td style="color:<?= $roi !== null && $roi < 0 ? '#b00' : '#080' ?>"><?= $roi === null ? '—' : fg_num($roi, 1) . '%' ?></td>
  <td><?= implode(' ', $signals) ?></td>
</tr>
<?php endforeach; ?>
</tbody>
<tfoot class="table-light">
<tr><th>ИТОГО</th><th></th><th></th><th></th><th></th><th></th><th><?= fg_num($kTotalClicks, 0) ?></th>
<th>$<?= fg_num($kTotalSpend, 4) ?></th><th></th><th><?= (int)$ourTotalClicks ?></th>
<th>$<?= fg_num($ourTotalCost, 4) ?></th><th></th>
<th>$<?= fg_num($domainRev, 4) ?> <span class="text-secondary small">весь домен, без geo</span></th>
<th>$<?= fg_num($kTotalViews > 0 ? $kTotalSpend / $kTotalViews * 1000 : 0, 4) ?></th>
<th>$<?= fg_num($sumMonImpr > 0 ? $sumRev / $sumMonImpr * 1000 : 0, 4) ?></th>
<th style="color:<?= $sumRev - $kTotalSpend < 0 ? '#b00' : '#080' ?>"><?= $sumRev - $kTotalSpend < 0 ? '−' : '' ?>$<?= fg_num(abs($sumRev - $kTotalSpend), 4) ?></th>
<th><?= $kTotalSpend > 0 ? fg_num(($sumRev - $kTotalSpend) / $kTotalSpend * 100, 1) . '%' : '—' ?></th>
<th></th></tr>
</tfoot>
</table>
</div><!-- /table-responsive -->
</div><!-- /tabCountries -->

<div class="tab-pane fade" id="tabPublishers" role="tabpanel">
  <div class="alert alert-light border small">
    <b>Метрики паблишера:</b> Kadam — показы/клики/расход/ROI/CPM и статус BL; наши клики — <code>c1 = site_id</code>, доля кликов с JS и доход по ним.
    Глубина: <b><?= $vmDepth !== null ? (int)$vmDepth . '%' : 'н/д' ?></b> — это значение VibeMetrics по всему домену; связи паблишер↔сессия нет, поэтому в строках честно «н/д».
  </div>
  <div class="table-responsive">
  <table class="table table-sm table-striped table-hover align-middle">
    <thead class="table-light"><tr>
      <th>macrosId (site)</th><th>BL</th><th>Показы</th><th>Клики Kadam</th><th>Расход</th>
      <th>ROI</th><th>CPM</th><th>Наши клики</th><th title="доля кликов, где сработал JS">JS %</th>
      <th>Наш расход</th><th>Наш доход</th><th>Глубина</th><th>10s+</th>
      <th title="просмотров на уникального юзера входной страницы">Views/user</th>
      <th title="доход домена, распределённый пропорционально кликам паблишера, минус расход Kadam">≈Profit</th>
      <th>≈ROI</th><th>Ставка</th>
    </tr></thead>
    <tbody>
    <?php $sumSiteClicks = array_sum(array_column($siteRows, 'clicks')); ?>
    <?php if (!$siteRows): ?><tr><td colspan="17" class="text-center text-secondary">Нет данных /stats/sites</td></tr><?php endif; ?>
    <?php foreach ($siteRows as $s):
      $o = $pubOur[$s['zone']] ?? null;
      $land = $landBySite[$s['zone']] ?? null;
      $approxRev = $o ? (float)$o['rev'] : ($sumSiteClicks > 0 ? $domainRev * $s['clicks'] / $sumSiteClicks : 0.0);
      $pProfit = $approxRev - $s['spend'];
      $pRoi = $s['spend'] > 0 ? $pProfit / $s['spend'] * 100 : null;
    ?>
      <tr>
        <td><code><?= fg_h($s['zone']) ?></code></td>
        <td><?= $s['bl'] ? fg_badge('BL', 'danger') : '—' ?></td>
        <td><?= fg_num($s['views'], 0) ?></td>
        <td><?= fg_num($s['clicks'], 0) ?></td>
        <td>$<?= fg_num($s['spend'], 4) ?></td>
        <td style="color:<?= $s['roi'] < 0 ? '#b00' : '#080' ?>"><?= fg_num($s['roi'], 1) ?>%</td>
        <td>$<?= fg_num($s['cpm'], 4) ?></td>
        <td><?= $o ? (int)$o['clicks'] : '—' ?></td>
        <td style="color:<?= $o && $o['js_pct'] == 0 ? '#b00' : '#080' ?>"><?= $o ? fg_num($o['js_pct'], 1) . '%' : '—' ?></td>
        <td><?= $o ? '$' . fg_num($o['cost'], 4) : '—' ?></td>
        <td><?= $o ? '$' . fg_num($o['rev'], 4) : '—' ?></td>
        <td>н/д</td>
        <td><?= $land ? (int)$land['w10'] : '—' ?></td>
        <td><?= $land && $land['users'] > 0 ? fg_num($land['views'] / $land['users'], 1) : '—' ?></td>
        <td style="color:<?= $pProfit < 0 ? '#b00' : '#080' ?>"><?= $pProfit < 0 ? '−' : '' ?>$<?= fg_num(abs($pProfit), 4) ?></td>
        <td style="color:<?= $pRoi !== null && $pRoi < 0 ? '#b00' : '#080' ?>"><?= $pRoi === null ? '—' : fg_num($pRoi, 1) . '%' ?></td>
        <td><?= $s['bid'] !== null ? '$' . fg_num((float)$s['bid'], 6) : '—' ?></td>
      </tr>
    <?php endforeach; ?>
    </tbody>
  </table>
  </div>
</div>
</div><!-- /tab-content -->

<?php if ($cloneClickErr): ?>
<div class="alert alert-warning m-3">Наши клики по этой БД недоступны CRM-пользователю — показываем только данные Kadam.</div>
<?php endif; ?>
<div class="small text-secondary px-3 pb-3">
  Расход Kadam — из <code>/stats/extended pathIds=[130]</code>, UTC. Наши клики и расход — из <code><?= fg_h($clone) ?>.clicks</code> с макросов <code>country/c3</code> и <code>c4(cpc)</code>.
  Доход по стране: MyBid MCP (`run_report` с разрезами tag_id + country) и Takoloco, где есть зоны. Где geo-атрибуции нет — честно «н/д».
  Kadam округляет суммы в country-срезе до $0.01, поэтому итог по строкам может отличаться от general-итога РК.
</div>

<script>
const GEO_API = 'api_buy_console.php';
const GEO_DID = <?= (int)$domainId ?>;
const GEO_CID = <?= (int)$cid ?>;
let GEO_CSRF = '', GEO_ROWS = [], GEO_ACCOUNT = false;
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
function geoPost(action, extra) {
  const fd = new FormData();
  fd.set('action', action); fd.set('domain_id', String(GEO_DID)); fd.set('campaign_id', String(GEO_CID));
  fd.set('_csrf', GEO_CSRF);
  Object.entries(extra || {}).forEach(([k,v]) => fd.set(k, String(v)));
  return geoFetch(GEO_API, {method:'POST', body:fd});
}
function geoToggleAccount() {
  GEO_ACCOUNT = !GEO_ACCOUNT;
  document.getElementById('accountGeo').classList.toggle('d-none', !GEO_ACCOUNT);
  document.getElementById('geoTabs').classList.toggle('d-none', GEO_ACCOUNT);
  document.getElementById('geoAlert').classList.toggle('d-none', GEO_ACCOUNT);
  document.querySelectorAll('.geo-domain-only').forEach(b => { b.disabled = GEO_ACCOUNT; });
  document.getElementById('gcAccountBtn').textContent = GEO_ACCOUNT ? '↩ К домену' : '🌐 Весь аккаунт';
  document.getElementById('gcMode').textContent = GEO_ACCOUNT ? 'аккаунт: все кампании и теги' : '';
  geoRefresh(1);
}
async function geoLoadAccount(fresh) {
  const days = document.getElementById('gcDays').value;
  const r = await geoFetch(GEO_API + '?action=account_geo&days=' + days + '&min_epm=' + encodeURIComponent(document.getElementById('gcMinEpm').value) + '&fresh=' + (fresh ? 1 : 0));
  if (!r.success) throw new Error(r.error || 'account_geo');
  const countryBody = document.getElementById('accCountryBody');
  countryBody.innerHTML = (r.countries || []).map(x =>
    '<tr><td><input type="checkbox" class="acc-pick" checked data-cc="' + geoEsc(x.cc) +
      '" data-epc="' + Number(x.epc || 0) + '" data-bid="' + Number(x.suggested_bid || 0.0001) + '"></td>' +
    '<td><b>' + geoEsc(x.cc) + '</b></td>' +
    '<td class="text-end">' + Number(x.days).toFixed(0) + '</td>' +
    '<td class="text-end">' + Number(x.clicks).toFixed(0) + '</td>' +
    '<td class="text-end">' + Number(x.impressions).toFixed(0) + '</td>' +
    '<td class="text-end">$' + Number(x.money).toFixed(4) + '</td>' +
    '<td class="text-end">' + (x.epm === null ? 'н/д' : '$' + Number(x.epm).toFixed(4)) + '</td>' +
    '<td class="text-end">$' + Number(x.epc).toFixed(6) + '</td>' +
    '<td class="text-end">$' + Number(x.suggested_bid).toFixed(6) + '</td></tr>').join('') ||
    '<tr><td colspan="9" class="text-center text-secondary">нет данных</td></tr>';
  const body = document.getElementById('accBody');
  body.innerHTML = (r.rows || []).map(x =>
    '<tr><td>' + geoEsc(x.date) + '</td><td><b>' + geoEsc(x.cc) + '</b></td>' +
    '<td class="text-end">' + Number(x.clicks).toFixed(0) + '</td>' +
    '<td class="text-end">' + Number(x.impressions).toFixed(0) + '</td>' +
    '<td class="text-end">$' + Number(x.money).toFixed(4) + '</td>' +
    '<td class="text-end">' + (x.epm === null ? 'н/д' : '$' + Number(x.epm).toFixed(4)) + '</td>' +
    '<td class="text-end">$' + Number(x.epc).toFixed(6) + '</td></tr>').join('') ||
    '<tr><td colspan="7" class="text-center text-secondary">нет данных</td></tr>';
  document.getElementById('accMeta').textContent = r.from + '…' + r.to + ' · кампаний ' + r.campaigns +
    ' · стран ' + (r.countries || []).length + ' · EPM>' + r.min_epm + (r.cached ? ' · кэш' : '');
  const k = (r.kadam || []).slice(0, 25);
  document.getElementById('accKadam').innerHTML = '<b>Kadam, гео за период (без даты):</b> ' +
    k.map(x => geoEsc(x.cc) + ' ' + Number(x.clicks).toFixed(0) + 'кл/$' + Number(x.spend).toFixed(2)).join(' · ');
  document.getElementById('gcUpdated').textContent = 'аккаунт обновлён ' + new Date().toISOString().slice(11, 19) + ' UTC';
  geoMsg('Загружено дата×гео: ' + (r.rows || []).length, true);
}
async function geoRefresh(fresh) {
  try {
    if (GEO_ACCOUNT) { await geoLoadAccount(fresh); return; }
    const alg = await geoFetch(GEO_API + '?action=algorithm&domain_id=' + GEO_DID);
    if (!alg.success) throw new Error(alg.error || 'algorithm');
    GEO_CSRF = alg.csrf || GEO_CSRF;
    const s = alg.data || {};
    const set = (id, val) => { if (val !== undefined && val !== null && val !== '') document.getElementById(id).value = val; };
    set('gcCoefCpc', s.coef_cpc); set('gcCoefEpm', s.coef_epm); set('gcMaxAds', s.max_ads_per_user);
    set('gcMinSpend', s.min_spend); set('gcMaxLoss', s.max_loss_pct); set('gcTopN', s.top_countries_limit);
    const days = document.getElementById('gcDays').value;
    const top = await geoFetch(GEO_API + '?action=top_countries&domain_id=' + GEO_DID + '&days=' + days + '&fresh=' + (fresh ? 1 : 0));
    if (!top.success) throw new Error(top.error || 'top_countries');
    GEO_ROWS = top.rows || [];
    document.getElementById('gcUpdated').textContent = 'данные ' + top.from + '…' + top.to + ' UTC · посетителей ' + Number(top.visitors).toFixed(0);
    document.querySelectorAll('#tabCountries tbody tr[data-cc]').forEach(tr => {
      const cc = (tr.dataset.cc || '').toUpperCase();
      const r = GEO_ROWS.find(x => x.cc === cc);
      const s1 = tr.querySelector('[data-suggest]'), s2 = tr.querySelector('[data-ads-user]');
      if (r && s1) { s1.textContent = Number(r.suggested_bid).toFixed(6); s1.className = r.ads_overload ? 'text-danger' : 'text-success'; }
      if (r && s2) s2.textContent = r.ads_per_user > 0 ? Number(r.ads_per_user).toFixed(1) : 'н/д';
    });
    geoMsg('Загружено стран: ' + GEO_ROWS.length, true);
  } catch (e) { geoMsg('Ошибка загрузки: ' + e.message, false); }
}
async function geoApplySettings() {
  const fd = {
    min_spend: document.getElementById('gcMinSpend').value,
    max_loss_pct: document.getElementById('gcMaxLoss').value,
    top_countries_limit: document.getElementById('gcTopN').value,
    coef_cpc: document.getElementById('gcCoefCpc').value,
    coef_epm: document.getElementById('gcCoefEpm').value,
    max_ads_per_user: document.getElementById('gcMaxAds').value,
  };
  try { const r = await geoPost('save_algorithm', fd); geoMsg(r.success ? 'Алгоритм сохранён' : r.error, r.success); }
  catch (e) { geoMsg(e.message, false); }
}
async function geoTest(mode) {
  if (mode === 'on') {
    const fd = {
      hours: document.getElementById('gcTestHours').value,
      max_spend: document.getElementById('gcTestSpend').value,
      min_clicks: document.getElementById('gcTestClicks').value,
      max_roi_pct: document.getElementById('gcTestRoi').value,
      reason: 'тест из GEO',
    };
    try { const r = await geoPost('test_on', fd); geoMsg(r.success ? 'Тест включён' : r.error, r.success); }
    catch (e) { geoMsg(e.message, false); }
  } else {
    try { const r = await geoPost('test_off', {}); geoMsg(r.success ? 'Тест снят' : r.error, r.success); }
    catch (e) { geoMsg(e.message, false); }
  }
}

function accSelectAll(on) {
  document.querySelectorAll('.acc-pick').forEach(el => { el.checked = !!on; });
}
async function accApply() {
  const picks = [...document.querySelectorAll('.acc-pick:checked')].map(el => ({
    cc: el.dataset.cc, epc: Number(el.dataset.epc || 0)
  }));
  if (!picks.length) { geoMsg('Выбери хотя бы одно гео', false); return; }
  const cid = document.getElementById('gcTargetCid').value;
  if (!cid || !confirm('Применить ' + picks.length + ' гео к РК ' + cid + '? Ставка = EPC/2, минимум $0.0001. Будет сохранён алгоритм и отправка на модерацию.')) return;
  const extra = {
    campaign_id: cid,
    geos: JSON.stringify(picks),
    min_spend: document.getElementById('gcMinSpend').value,
    max_loss_pct: document.getElementById('gcMaxLoss').value,
    top_countries_limit: document.getElementById('gcTopN').value,
    coef_cpc: document.getElementById('gcCoefCpc').value,
    coef_epm: document.getElementById('gcCoefEpm').value,
    min_cpc: document.getElementById('gcMinCpc').value,
    max_cpc: document.getElementById('gcMaxCpc').value,
    max_ads_per_user: document.getElementById('gcMaxAds').value,
  };
  try {
    const r = await geoPost('apply_account_geo', extra);
    geoMsg(r.success
      ? ('РК ' + r.campaign_id + ': ' + r.geos + ' гео в CPC [' + r.cpc_range[0] + '..' + r.cpc_range[1] + ']; вне коридора ' + (r.out_of_range || []).length + '; backup=' + r.backup + '; status=' + r.status)
      : (r.error + ((r.out_of_range || []).length ? '; вне коридора ' + r.out_of_range.length : '')), r.success);
    if (r.success) geoRefresh(0);
  } catch (e) { geoMsg(e.message, false); }
}

async function geoAct(action) {
  try { const r = await geoPost(action, {}); geoMsg(r.success ? ('Статус: ' + r.status) : r.error, r.success); }
  catch (e) { geoMsg(e.message, false); }
}
async function geoApplyBids() {
  const picks = [...document.querySelectorAll('.geo-pick:checked')].map(el => {
    const r = GEO_ROWS.find(x => String(x.kadam_id) === el.dataset.kid);
    return r ? {kid:r.kadam_id, bid:r.suggested_bid} : null;
  }).filter(Boolean);
  if (!picks.length) { geoMsg('Выбери страны', false); return; }
  if (!confirm('Применить ставки для ' + picks.length + ' стран?')) return;
  try {
    const r = await geoPost('apply_bids', {bids: JSON.stringify(picks)});
    geoMsg(r.success ? ('Ставки применены, backup=' + r.backup + ', status=' + r.status) : r.error, r.success);
    if (r.success) geoRefresh(0);
  } catch (e) { geoMsg(e.message, false); }
}
geoRefresh(0);
</script>
