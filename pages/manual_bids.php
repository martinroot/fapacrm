<?php
declare(strict_types=1);
/** pages/manual_bids.php — ручной ввод CPC по странам; нулевой CPC не сохраняется. */
csrf_check();
$db = db_connect();
$mh = static function ($v): string { return htmlspecialchars((string)$v, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'); };

$targets = [];
$q = $db->query("SELECT d.id, d.domain, c.campaign_id FROM crm_domains d
                 JOIN crm_buy_campaigns c ON c.domain_id=d.id AND c.is_enabled=1
                 ORDER BY d.domain");
while ($q && ($x = $q->fetch_assoc())) $targets[] = $x;
?>
<div class="card shadow-sm mb-3">
  <div class="card-header d-flex flex-wrap align-items-center gap-2">
    <b>✍️ Ручные ставки по гео</b>
    <select id="mbDays" class="form-select form-select-sm" style="width:110px">
      <option value="1">1 день</option><option value="3">3 дня</option>
      <option value="7" selected>7 дней</option><option value="14">2 недели</option><option value="30">30 дней</option>
    </select>
    <label class="small mb-0">РК:</label>
    <select id="mbCid" class="form-select form-select-sm" style="width:260px">
      <?php foreach ($targets as $t): ?>
        <option value="<?= (int)$t['campaign_id'] ?>" data-domain-id="<?= (int)$t['id'] ?>"><?= $mh($t['domain']) ?> · <?= (int)$t['campaign_id'] ?></option>
      <?php endforeach; ?>
    </select>
    <label class="small text-secondary mb-0">EPM &gt;</label>
    <input id="mbMinEpm" type="number" step="0.001" min="0" class="form-control form-control-sm" style="width:95px" value="0" title="0 = без фильтра" onchange="mbLoad(1)">
    <input id="mbBulkCpc" type="number" step="0.0001" min="0" class="form-control form-control-sm" style="width:110px" value="0.0001" title="ставка для всех стран">
    <button class="btn btn-sm btn-outline-secondary" onclick="mbFillAll()" title="Только заполняет поле CPC, ничего не сохраняет">Заполнить всех</button>
    <select id="mbSort" class="form-select form-select-sm" style="width:135px" onchange="mbRender()">
      <option value="impressions">по показам</option>
      <option value="clicks">по кликам</option>
      <option value="money">по доходу</option>
      <option value="epm">по EPM</option>
    </select>
    <button class="btn btn-sm btn-outline-primary" onclick="mbLoad(1)">⟳ Загрузить гео</button>
    <button class="btn btn-sm btn-primary" onclick="mbApply()" title="CPC = 0.0000 — строка пропускается">✅ Применить и на модерацию</button>
    <span class="small text-secondary" id="mbMeta"></span>
  </div>
  <div class="card-body p-2">
    <div class="alert alert-light border small mb-2">
      Введи CPC вручную. Строки с <b>CPC = 0.0000</b> пропускаются и никуда не сохраняются. Остальные — в Kadam через
      <code>validate → PUT /campaigns/{id}/update → activate</code>, с бэкапом и записью в журнал. Статистика слева — из MyBid/Kadam за период.
    </div>
    <div id="mbMsg"></div>
    <div class="table-responsive">
      <table class="table table-sm table-striped mb-0">
        <thead class="table-light"><tr>
          <th>Страна</th><th class="text-end">Дни</th><th class="text-end">Клики</th>
          <th class="text-end">Показы</th><th class="text-end">Доход $</th>
          <th class="text-end">EPM $</th><th class="text-end">EPC $</th><th class="text-end">CPC, ввод</th>
        </tr></thead>
        <tbody id="mbBody"><tr><td colspan="8" class="text-center text-secondary">загрузка…</td></tr></tbody>
      </table>
    </div>
  </div>
</div>
<script>
const MB_API = 'api_buy_console.php';
let MB_CSRF = '', MB_ROWS = [], MB_CPC = {};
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
async function mbLoad(fresh) {
  try {
    const days = document.getElementById('mbDays').value;
    const r = await mbFetch(MB_API + '?action=account_geo&days=' + days + '&min_epm=' + encodeURIComponent(document.getElementById('mbMinEpm').value) + '&fresh=' + (fresh ? 1 : 0));
    if (!r.success) throw new Error(r.error || 'account_geo');
    MB_CSRF = r.csrf || MB_CSRF;
    MB_ROWS = r.countries || [];
    MB_CPC = {};
    mbRender();
    document.getElementById('mbMeta').textContent = r.from + '…' + r.to + ' · стран ' + MB_ROWS.length + ' · EPM>' + document.getElementById('mbMinEpm').value;
  } catch (e) { mbMsg('Ошибка загрузки: ' + e.message, false); }
}
function mbRender() {
  const mode = document.getElementById('mbSort').value;
  const key = v => mode === 'epm' ? (v.epm === null ? -1 : Number(v.epm))
    : mode === 'money' ? Number(v.money) : mode === 'clicks' ? Number(v.clicks) : Number(v.impressions);
  const rows = [...MB_ROWS].sort((a, b) => key(b) - key(a));
  document.getElementById('mbBody').innerHTML = rows.map(x =>
    '<tr><td><b>' + mbEsc(x.cc) + '</b></td><td class="text-end">' + Number(x.days).toFixed(0) +
    '</td><td class="text-end">' + Number(x.clicks).toFixed(0) +
    '</td><td class="text-end">' + Number(x.impressions).toFixed(0) +
    '</td><td class="text-end">$' + Number(x.money).toFixed(4) +
    '</td><td class="text-end">' + (x.epm === null ? 'н/д' : '$' + Number(x.epm).toFixed(4)) +
    '</td><td class="text-end">$' + Number(x.epc).toFixed(6) +
    '</td><td class="text-end"><input type="number" step="0.0001" min="0" class="form-control form-control-sm mb-cpc" style="width:115px" data-cc="' + mbEsc(x.cc) + '" value="' + mbEsc(MB_CPC[x.cc] || '0.0000') + '" oninput="MB_CPC[this.dataset.cc]=this.value"></td></tr>').join('') ||
    '<tr><td colspan="8" class="text-center text-secondary">нет стран с доходом</td></tr>';
}
function mbFillAll() {
  const v = document.getElementById('mbBulkCpc').value;
  MB_ROWS.forEach(x => { MB_CPC[x.cc] = v; });
  document.querySelectorAll('.mb-cpc').forEach(el => { el.value = v; });
  mbMsg('CPC ' + v + ' выставлен во всех строках. Сохранения нет — нажми «Применить».', true);
}

async function mbApply() {
  const geos = [...document.querySelectorAll('.mb-cpc')]
    .map(el => ({cc: el.dataset.cc, cpc: Number(el.value || 0)}))
    .filter(x => x.cpc > 0);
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
