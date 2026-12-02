<?php
declare(strict_types=1);
/** pages/manual_bids.php — ручной ввод CPC по странам; нулевой CPC не сохраняется. */
csrf_check();
require_once __DIR__ . '/../lib/BuyDataSnapshot.php';
$db = db_connect();
$mh = static function ($v): string { return htmlspecialchars((string)$v, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'); };
$days = min(30, max(1, req_int('days', 7)));
$requestedFrom = req_str('from', ''); $requestedTo = req_str('to', '');
try { $window = BuyDataSnapshot::requestedWindow($requestedFrom, $requestedTo, $days, 'UTC+03:00'); }
catch (InvalidArgumentException $e) { echo '<div class="alert alert-warning">' . $mh($e->getMessage()) . '</div>'; return; }
$windowDays = (int)(new DateTimeImmutable($window['from'], new DateTimeZone('UTC')))->diff(new DateTimeImmutable($window['to_exclusive'], new DateTimeZone('UTC')))->days;
$requestedDomainId = req_int('domain_id', 0); $requestedCampaignId = req_int('campaign_id', 0);
$minEpmRaw = req_str('min_epm', '0');
$minEpm = is_numeric($minEpmRaw) ? max(0.0, (float)$minEpmRaw) : 0.0;
$sort = req_str('sort', 'impressions');
if (!in_array($sort, ['impressions', 'clicks', 'money', 'epm'], true)) $sort = 'impressions';
$bulkCpcRaw = req_str('bulk_cpc', '0.0001');
$bulkCpc = is_numeric($bulkCpcRaw) ? (float)$bulkCpcRaw : 0.0001;
$freqRaw = req_str('freq', '3.5');
$freq = is_numeric($freqRaw) ? max(3.0, min(4.0, (float)$freqRaw)) : 3.5;

$targets = [];
$q = $db->query("SELECT d.id, d.domain, c.campaign_id FROM crm_domains d
                 JOIN crm_buy_campaigns c ON c.domain_id=d.id AND c.is_enabled=1
                 WHERE d.status='live' ORDER BY d.domain");
while ($q && ($x = $q->fetch_assoc())) $targets[] = $x;
$selectedCid = 0; $selectedDid = 0; $domainMatches = [];
foreach ($targets as $t) {
  $did = (int)$t['id']; $cid = (int)$t['campaign_id'];
  if ($requestedCampaignId > 0 && $cid === $requestedCampaignId && ($requestedDomainId === 0 || $did === $requestedDomainId)) {
    $selectedCid = $cid; $selectedDid = $did; break;
  }
  if ($requestedCampaignId === 0 && $requestedDomainId > 0 && $did === $requestedDomainId) $domainMatches[] = [$cid,$did];
}
if ($requestedCampaignId === 0 && count($domainMatches) === 1) [$selectedCid,$selectedDid] = $domainMatches[0];
?>
<div class="card shadow-sm mb-3">
  <div class="card-header d-flex flex-wrap align-items-center gap-2">
    <b>✍️ Ручные ставки по гео</b>
    <label class="small mb-0">UTC+03 · from</label><input id="mbFrom" type="date" class="form-control form-control-sm" style="width:145px" value="<?= $mh($window['from']) ?>">
    <label class="small mb-0">to</label><input id="mbTo" type="date" class="form-control form-control-sm" style="width:145px" value="<?= $mh(BuyDataSnapshot::providerInclusiveEnd($window)) ?>">
    <button class="btn btn-sm btn-outline-secondary" onclick="mbSetWindow()">Применить окно</button>
    <label class="small mb-0">РК:</label>
    <select id="mbCid" class="form-select form-select-sm" style="width:260px" onchange="mbLoad(1)">
      <option value="" data-domain-id="">— выбери кампанию —</option>
      <?php foreach ($targets as $t): ?>
        <option value="<?= (int)$t['campaign_id'] ?>" data-domain-id="<?= (int)$t['id'] ?>" <?= $selectedCid === (int)$t['campaign_id'] ? 'selected' : '' ?>><?= $mh($t['domain']) ?> · <?= (int)$t['campaign_id'] ?></option>
      <?php endforeach; ?>
    </select>
    <label class="small mb-0">Показов/юзер:</label>
    <select id="mbFreq" class="form-select form-select-sm" style="width:100px" onchange="mbLoad(1)">
      <option value="3" <?= abs($freq - 3.0) < 0.01 ? 'selected' : '' ?>>3</option>
      <option value="3.5" <?= abs($freq - 3.5) < 0.01 ? 'selected' : '' ?>>3.5</option>
      <option value="4" <?= abs($freq - 4.0) < 0.01 ? 'selected' : '' ?>>4</option>
    </select>
    <label class="small text-secondary mb-0">EPM×freq &gt;</label>
    <input id="mbMinEpm" type="number" step="0.001" min="0" class="form-control form-control-sm" style="width:95px" value="<?= $mh(number_format($minEpm, 3, '.', '')) ?>" title="0 = без фильтра" onchange="mbLoad(1)">
    <input id="mbBulkCpc" type="number" step="0.0001" min="0" class="form-control form-control-sm" style="width:110px" value="<?= $mh(number_format($bulkCpc, 6, '.', '')) ?>" title="ставка для всех стран">
    <button class="btn btn-sm btn-outline-secondary" onclick="mbFillAll()" title="Только заполняет поле CPC, ничего не сохраняет">Заполнить всех</button>
    <select id="mbSort" class="form-select form-select-sm" style="width:135px" onchange="mbRender()">
      <option value="impressions" <?= $sort === 'impressions' ? 'selected' : '' ?>>по показам</option>
      <option value="clicks" <?= $sort === 'clicks' ? 'selected' : '' ?>>по кликам</option>
      <option value="money" <?= $sort === 'money' ? 'selected' : '' ?>>по доходу</option>
      <option value="epm" <?= $sort === 'epm' ? 'selected' : '' ?>>по EPM</option>
    </select>
    <button class="btn btn-sm btn-outline-primary" onclick="mbLoad(1)">⟳ Загрузить гео</button>
    <button class="btn btn-sm btn-outline-info" onclick="mbReloadWithFilter()" title="Записать текущие фильтры в URL и перезагрузить страницу">🔗 Перезагрузить по фильтру</button>
    <button class="btn btn-sm btn-primary" onclick="mbApply()" title="CPC = 0.0000 — строка пропускается">✅ Применить и на модерацию</button>
    <span class="small text-secondary" id="mbMeta"></span>
  </div>
  <div class="card-body p-2">
    <div class="alert alert-light border small mb-2" id="mbSourceNote">
      Список — <b>топ-15 стран всего MyBid-аккаунта</b> с учётом <b>3–4 показов на пользователя</b>. Ставки применяются только к выбранной РК <b id="mbApplyCid"></b>. CPC 0.0000 пропускается.
    </div>
    <div id="mbMsg"></div>
    <div class="table-responsive">
      <table class="table table-sm table-striped mb-0">
        <thead class="table-light"><tr>
          <th>Страна</th><th class="text-end">Дни</th><th class="text-end">Показы MyBid</th>
          <th class="text-end">Доход MyBid $</th><th class="text-end">EPM $</th><th class="text-end">EPM×freq $</th><th class="text-end">Макс CPC $</th><th class="text-end">CPC, ввод</th>
        </tr></thead>
        <tbody id="mbBody"><tr><td colspan="8" class="text-center text-secondary">загрузка…</td></tr></tbody>
      </table>
    </div>
  </div>
</div>
<script>
const MB_API = 'api_buy_console.php';
let MB_CSRF = '', MB_ROWS = [], MB_VISIBLE_ROWS = [], MB_CPC = {}, MB_CAP = null;
const mbEsc = s => String(s ?? '').replace(/[&<>"']/g, c => ({'&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;',"'":'&#39;'}[c]));
async function mbFetch(url, opts) {
  const ctl = new AbortController(), timer = setTimeout(() => ctl.abort(), 30000);
  try {
    const r = await fetch(url, Object.assign({}, opts || {}, {signal: ctl.signal}));
    if (!r.ok) throw new Error('HTTP ' + r.status);
    return await r.json();
  } finally { clearTimeout(timer); }
}
function mbMsg(text, ok) {
  document.getElementById('mbMsg').innerHTML = '<div class="alert alert-' + (ok ? 'success' : 'danger') + ' py-1">' + mbEsc(text) + '</div>';
}
function mbReloadWithFilter() {
  const select = document.getElementById('mbCid');
  const cid = select.value;
  const did = Number(select.selectedOptions[0]?.dataset.domainId || 0);
  const from = document.getElementById('mbFrom').value, to = document.getElementById('mbTo').value;
  if (!cid || !did || !from || !to) { mbMsg('Выбери кампанию и полный диапазон дат.', false); return; }
  const minEpm = document.getElementById('mbMinEpm').value;
  const sort = document.getElementById('mbSort').value;
  const bulk = document.getElementById('mbBulkCpc').value;
  const freq = document.getElementById('mbFreq').value;
  location.href = 'menu.php?page=manual_bids&domain_id=' + encodeURIComponent(did) +
    '&campaign_id=' + encodeURIComponent(cid) +
    '&from=' + encodeURIComponent(from) + '&to=' + encodeURIComponent(to) +
    '&freq=' + encodeURIComponent(freq) +
    '&min_epm=' + encodeURIComponent(minEpm) +
    '&sort=' + encodeURIComponent(sort) +
    '&bulk_cpc=' + encodeURIComponent(bulk);
}
function mbSetWindow() { mbReloadWithFilter(); }
async function mbLoad(fresh) {
  try {
    const from = document.getElementById('mbFrom').value;
    const to = document.getElementById('mbTo').value;
    const select = document.getElementById('mbCid');
    const cid = select.value;
    const did = Number(select.selectedOptions[0]?.dataset.domainId || 0);
    if (!cid || !did) { MB_ROWS=[]; mbRender(); document.getElementById('mbMeta').textContent='выбери campaign'; return; }
    if (!from || !to) throw new Error('укажи from и to');
    const minEpmValue = document.getElementById('mbMinEpm').value;
    const freq = Number(document.getElementById('mbFreq').value || 3.5);
    const setCap = (cap) => {
      MB_CAP = cap === null || cap === undefined || !Number.isFinite(Number(cap)) ? null : Math.min(0.0002, Number(cap));
      const bulk = document.getElementById('mbBulkCpc');
      if (MB_CAP !== null) {
        bulk.min = '0.000101'; bulk.max = String(MB_CAP); bulk.step = '0.000001';
        if (!(Number(bulk.value) > 0.0001 && Number(bulk.value) <= MB_CAP)) bulk.value = '';
      } else {
        bulk.min = '0'; bulk.removeAttribute('max'); bulk.step = '0.0001';
      }
    };
    const caps = await mbFetch(MB_API + '?action=algorithm&domain_id=' + did + '&campaign_id=' + cid);
    if (!caps.success) throw new Error(caps.error || 'campaign caps');
    MB_CSRF = caps.csrf || MB_CSRF;
    setCap(caps.data?.max_bid_override);
    const r = await mbFetch(MB_API + '?action=account_geo&from=' + encodeURIComponent(from) +
      '&to=' + encodeURIComponent(to) + '&min_epm=0&fresh=' + (fresh ? 1 : 0));
    if (!r.success) throw new Error(r.error || 'account geo');
    MB_CSRF = r.csrf || MB_CSRF;
    const all = (r.countries || []).map(x => {
      const epm = x.epm === null || x.epm === undefined ? null : Number(x.epm);
      const effEpm = epm === null ? null : epm * freq;
      return {
        cc: x.cc, days: Number(x.days || 0),
        impressions: Number(x.impressions || 0), money: Number(x.money || 0),
        epm, effEpm, maxCpc: effEpm === null ? null : effEpm / 1000 / 2
      };
    }).filter(x => x.effEpm !== null && x.effEpm >= Number(minEpmValue || 0));
    all.sort((a, b) => b.effEpm - a.effEpm || b.money - a.money);
    MB_ROWS = all.slice(0, 15);
    document.getElementById('mbApplyCid').textContent = cid;
    document.getElementById('mbSourceNote').innerHTML = 'Список — <b>топ-15 стран всего MyBid-аккаунта</b> с учётом <b>' + freq +
      ' показов на пользователя</b>. Применяется только к РК <b>' + mbEsc(cid) + '</b>. CPC 0.0000 пропускается.';
    const meta = r.from + '…' + r.to + ' UTC+03 · аккаунт ' + Number(r.campaigns || 0) + ' РК · ' +
      Number(minEpmValue || 0) + ' EPM×freq → ' + MB_ROWS.length + '/15 стран · apply → ' + cid;
    MB_CPC = {};
    mbRender();
    document.getElementById('mbMeta').textContent = meta;
  } catch (e) { mbMsg('Ошибка загрузки: ' + e.message, false); }
}
function mbRender() {
  const mode = document.getElementById('mbSort').value;
  const minEpm = Number(document.getElementById('mbMinEpm').value || 0);
  MB_VISIBLE_ROWS = MB_ROWS.filter(x => minEpm <= 0 || (x.effEpm !== null && Number(x.effEpm) >= minEpm));
  const key = v => mode === 'epm' ? (v.effEpm === null ? -1 : Number(v.effEpm))
    : mode === 'money' ? Number(v.money || 0) : mode === 'clicks' ? Number(v.impressions || 0) : Number(v.impressions || 0);
  const rows = [...MB_VISIBLE_ROWS].sort((a, b) => key(b) - key(a));
  const allEpm = MB_ROWS.filter(x => x.effEpm !== null && Number.isFinite(Number(x.effEpm))).map(x => Number(x.effEpm));
  const maxEpm = allEpm.length ? Math.max(...allEpm) : null;
  const emptyText = MB_ROWS.length === 0
    ? 'нет данных в аккаунте за выбранный период'
    : (minEpm > 0 && maxEpm !== null
      ? 'нет стран с EPM×freq ≥ ' + minEpm + '; максимум = ' + maxEpm.toFixed(4) + '. Снизь порог.'
      : 'нет данных после фильтра');
  const cpcAttrs = MB_CAP === null ? 'step="0.0001" min="0"' : 'step="0.000001" min="0.000101" max="' + Number(MB_CAP).toFixed(6) + '"';
  document.getElementById('mbBody').innerHTML = rows.map(x =>
    '<tr><td><b>' + mbEsc(x.cc) + '</b></td><td class="text-end">' + Number(x.days).toFixed(0) +
    '</td><td class="text-end">' + Number(x.impressions || 0).toFixed(0) +
    '</td><td class="text-end">' + (x.money === null ? 'н/д' : '$' + Number(x.money).toFixed(4)) +
    '</td><td class="text-end">' + (x.epm === null ? 'н/д' : '$' + Number(x.epm).toFixed(4)) +
    '</td><td class="text-end"><b>' + (x.effEpm === null ? 'н/д' : '$' + Number(x.effEpm).toFixed(4)) + '</b></td>' +
    '<td class="text-end">' + (x.maxCpc === null ? 'н/д' : '$' + Number(x.maxCpc).toFixed(6)) + '</td>' +
    '<td class="text-end"><input type="number" ' + cpcAttrs + ' class="form-control form-control-sm mb-cpc" style="width:115px" data-cc="' + mbEsc(x.cc) + '" value="' + mbEsc(MB_CPC[x.cc] || '0.0000') + '" oninput="MB_CPC[this.dataset.cc]=this.value"></td></tr>').join('') ||
    '<tr><td colspan="8" class="text-center text-secondary">' + mbEsc(emptyText) + '</td></tr>';
}
function mbFillAll() {
  const v = document.getElementById('mbBulkCpc').value;
  if (MB_CAP !== null && !(Number(v) > 0.0001 && Number(v) <= MB_CAP)) {
    mbMsg('для пилота CPC должен быть >0.0001 и ≤' + MB_CAP, false);
    return;
  }
  MB_VISIBLE_ROWS.forEach(x => { MB_CPC[x.cc] = v; });
  document.querySelectorAll('.mb-cpc').forEach(el => { el.value = v; });
  mbMsg('CPC ' + v + ' выставлен во всех видимых строках. Сохранения нет — нажми «Применить».', true);
}

async function mbApply() {
  const geos = [...document.querySelectorAll('.mb-cpc')]
    .map(el => ({cc: el.dataset.cc, cpc: Number(el.value || 0)}))
    .filter(x => x.cpc > 0);
  if (MB_CAP !== null && geos.some(x => !(x.cpc > 0.0001 && x.cpc <= MB_CAP))) {
    mbMsg('для пилота каждая CPC должна быть >0.0001 и ≤' + MB_CAP, false);
    return;
  }
  if (!geos.length) { mbMsg('CPC = 0.0000 у всех — ничего не сохранено', false); return; }
  const select = document.getElementById('mbCid');
  const cid = select.value;
  const did = Number(select.selectedOptions[0]?.dataset.domainId || 0);
  if (!cid || !did) { mbMsg('РК не связана с доменом в реестре', false); return; }
  if (!confirm('Применить ' + geos.length + ' стран к РК ' + cid + '?')) return;
  const fd = new FormData();
  fd.set('action', 'apply_manual_bids'); fd.set('campaign_id', cid);
  fd.set('domain_id', String(did)); fd.set('_csrf', MB_CSRF);
  fd.set('geos', JSON.stringify(geos));
  try {
    const r = await mbFetch(MB_API, {method:'POST', body:fd});
    mbMsg(r.success
      ? ('РК ' + r.campaign_id + ': применено ' + r.geos + ' стран; пропущено(0) ' + r.skipped.length + '; backup=' + r.backup + '; status=' + r.status)
      : (r.error || 'ошибка'), r.success);
  } catch (e) { mbMsg(e.message, false); }
}
mbLoad(0);
</script>
