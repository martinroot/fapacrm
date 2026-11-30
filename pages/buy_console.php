<?php
declare(strict_types=1);
/** pages/buy_console.php — единый интерфейс закупа: страны, паблишеры, ставки, стоп. */
csrf_check();
$db = db_connect();
$did = req_int('domain_id', 0);
$domains = $db->query("SELECT d.id, d.domain, c.campaign_id FROM crm_domains d
                        JOIN crm_buy_campaigns c ON c.domain_id=d.id AND c.is_enabled=1
                        ORDER BY d.domain");
$rows = [];
while ($domains && ($x = $domains->fetch_assoc())) $rows[] = $x;
if ($did <= 0 && $rows) $did = (int)$rows[0]['id'];
$token = csrf_token();
?>
<div class="d-flex flex-wrap align-items-center gap-2 mb-3">
  <h4 class="m-0">Единый закуп · country + publishers</h4>
  <select id="bcDomain" class="form-select" style="max-width:330px">
    <?php foreach ($rows as $r): ?>
      <option value="<?= (int)$r['id'] ?>" <?= (int)$r['id'] === $did ? 'selected' : '' ?>>
        <?= h($r['domain']) ?> · РК <?= (int)$r['campaign_id'] ?>
      </option>
    <?php endforeach; ?>
  </select>
  <a class="btn btn-sm btn-outline-secondary" href="menu.php?page=finance">← Finance</a>
  <span class="text-secondary small" id="bcUpdated"></span>
</div>

<div class="alert alert-light border small">
  <b>Алгоритм:</b> активная РК с расходом ≥ $0.20 и отрицательным ROI → гард в паузу, на новый день retest.
  Паблишер: за 90 дней кликов &gt; 200 и ROI &lt; 0 → блок; разблок только вручную.
  Ставки: минимум Kadam <b>$0.0001</b>, `$0.00001` API отвергает. Все записи идут с бэкапом `bids` и审计-логом.
</div>

<div id="bcMsg" class="mb-3"></div>
<div id="bcSummary" class="d-flex flex-wrap gap-2 mb-3"></div>

<div class="row g-3">
  <div class="col-xl-6">
    <div class="card shadow-sm">
      <div class="card-header d-flex justify-content-between align-items-center">
        <b>Страны (Kadam + CRM)</b>
        <div class="d-flex gap-1">
          <input id="bcBid" class="form-control form-control-sm" style="width:100px" value="0.0001" title="ставка $">
          <button class="btn btn-sm btn-primary" onclick="bcAction('set_bid')">Ставка</button>
          <button class="btn btn-sm btn-warning" onclick="bcAction('disable_countries')">Выключить</button>
          <button class="btn btn-sm btn-outline-danger" onclick="bcAction('only_us')">Только US @0.0001</button>
        </div>
      </div>
      <div class="card-body p-0 table-responsive">
        <table class="table table-sm table-striped mb-0">
          <thead class="table-light"><tr>
            <th></th><th>CC</th><th>Клики</th><th>Расход</th><th>ROI</th><th>Ставка</th><th>lead</th>
          </tr></thead>
          <tbody id="bcCountries"><tr><td colspan="7" class="text-center text-secondary">загрузка…</td></tr></tbody>
        </table>
      </div>
    </div>
  </div>
  <div class="col-xl-6">
    <div class="card shadow-sm">
      <div class="card-header d-flex justify-content-between align-items-center">
        <b>Паблишеры (sites)</b>
        <div class="d-flex gap-1">
          <input id="bcSiteBid" class="form-control form-control-sm" style="width:100px" value="0.0001" title="CPM/ставка сайта">
          <button class="btn btn-sm btn-primary" onclick="bcAction('site_bid')">CPM</button>
          <button class="btn btn-sm btn-danger" onclick="bcAction('site_block')">Блок</button>
          <button class="btn btn-sm btn-outline-success" onclick="bcAction('site_unblock')">Разблок</button>
        </div>
      </div>
      <div class="card-body p-0 table-responsive">
        <table class="table table-sm table-striped mb-0">
          <thead class="table-light"><tr>
            <th></th><th>macrosId</th><th>Клики</th><th>Расход</th><th>ROI</th><th>CPM</th><th>BL</th>
          </tr></thead>
          <tbody id="bcSites"><tr><td colspan="7" class="text-center text-secondary">загрузка…</td></tr></tbody>
        </table>
      </div>
    </div>
  </div>
</div>

<div class="card shadow-sm mt-3">
  <div class="card-header"><b>Управление РК</b></div>
  <div class="card-body d-flex flex-wrap gap-2">
    <button class="btn btn-sm btn-outline-success" onclick="bcAction('campaign_activate')">Активировать</button>
    <button class="btn btn-sm btn-outline-danger" onclick="bcAction('campaign_pause')">Пауза</button>
    <span class="text-secondary small align-self-center" id="bcGuard"></span>
  </div>
</div>

<script>
const BC_CSRF = <?= json_encode($token) ?>;
const bcEsc = s => String(s ?? '').replace(/[&<>"']/g, c => ({'&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;',"'":'&#39;'}[c]));
const bcDid = () => document.getElementById('bcDomain').value;
function bcMsg(text, ok) {
  document.getElementById('bcMsg').innerHTML = '<div class="alert alert-' + (ok ? 'success' : 'danger') + ' py-2">' + bcEsc(text) + '</div>';
}
function bcCheck(el) { return el ? (el.value === 'on') : false; }
async function bcLoad() {
  const r = await fetch('api_buy_console.php?action=status&domain_id=' + encodeURIComponent(bcDid()));
  const j = await r.json();
  if (!j.success) { bcMsg(j.error || 'ошибка загрузки', false); return; }
  const d = j.data;
  document.getElementById('bcUpdated').textContent = 'обновлено ' + new Date().toLocaleTimeString();
  document.getElementById('bcSummary').innerHTML = [
    ['РК', d.campaign.id], ['статус', d.campaign.status], ['расход Kadam', '$' + (d.countries.reduce((s,x)=>s+x.spend,0)).toFixed(4)],
    ['доход CRM', '$' + Number(d.crm_revenue_today).toFixed(4)], ['стран', d.countries.length], ['сайтов', d.sites.total],
    ['groups ставок', d.campaign.bids.length]
  ].map(([k,v]) => '<span class="badge text-bg-light border">' + bcEsc(k) + ': <b>' + bcEsc(v) + '</b></span>').join('');
  document.getElementById('bcCountries').innerHTML = d.countries.map(c =>
    '<tr><td><input type="checkbox" class="bcC" value="' + bcEsc(c.kid) + '"></td>' +
    '<td title="' + bcEsc(c.title) + '"><b>' + bcEsc(c.cc) + '</b></td>' +
    '<td>' + bcEsc(c.clicks) + '</td><td>$' + bcEsc(c.spend.toFixed(4)) + '</td>' +
    '<td style="color:' + (c.roi < 0 ? '#b00' : '#080') + '">' + bcEsc(c.roi) + '%</td>' +
    '<td>' + (c.bid == null ? '—' : '$' + bcEsc(c.bid)) + '</td><td>' + bcEsc(c.lead ?? '—') + '</td></tr>'
  ).join('') || '<tr><td colspan="7" class="text-center text-secondary">нет данных</td></tr>';
  document.getElementById('bcSites').innerHTML = d.sites.rows.map(s =>
    '<tr><td><input type="checkbox" class="bcZ" value="' + bcEsc(s.zone) + '"></td>' +
    '<td><code>' + bcEsc(s.zone) + '</code></td><td>' + bcEsc(s.clicks) + '</td>' +
    '<td>$' + bcEsc(s.spend.toFixed(4)) + '</td>' +
    '<td style="color:' + (s.roi < 0 ? '#b00' : '#080') + '">' + bcEsc(s.roi) + '%</td>' +
    '<td>' + bcEsc(s.cpm) + '</td><td>' + (s.bl ? '<span class="badge text-bg-danger">BL</span>' : '—') + '</td></tr>'
  ).join('') || '<tr><td colspan="7" class="text-center text-secondary">нет данных</td></tr>';
  const g = d.guard || {};
  document.getElementById('bcGuard').textContent = g.off_day
    ? ('гард: off_day=' + g.off_day + ', spend_at_off=$' + Number(g.cost || 0).toFixed(4) + ', resume_spend=$' + Number(g.resume_spend || 0).toFixed(4))
    : 'гард: пауз не было';
}
async function bcAction(action) {
  const f = new FormData();
  f.append('_csrf', BC_CSRF); f.append('action', action); f.append('domain_id', bcDid());
  f.append('countries', [...document.querySelectorAll('.bcC:checked')].map(x => x.value).join(','));
  f.append('zones', [...document.querySelectorAll('.bcZ:checked')].map(x => x.value).join(','));
  f.append('bid', (action === 'site_bid' ? document.getElementById('bcSiteBid') : document.getElementById('bcBid')).value);
  const r = await fetch('api_buy_console.php', {method: 'POST', body: f});
  const j = await r.json();
  bcMsg(j.success ? (action + ': ok' + (j.backup ? ', бэкап ' + j.backup : '')) : (j.error || action + ': ошибка'), !!j.success);
  await bcLoad();
}
document.getElementById('bcDomain').addEventListener('change', () => location.search = '?page=buy_console&domain_id=' + bcDid());
bcLoad();
</script>
