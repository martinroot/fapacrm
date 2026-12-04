<?php
declare(strict_types=1);
/** Kadam v1 API debug console for one campaign. Body is editable; response is shown. */
require_once __DIR__ . '/../config.php';

const KA_BASE = 'https://partners.kadam.net/api/v1';

function ka_bearer(mysqli $conn): string
{
  $q = $conn->query('SELECT bearer FROM fapacrm.v_babe_kadam_bearer LIMIT 1');
  $r = $q ? $q->fetch_assoc() : null;
  return trim((string)($r['bearer'] ?? ''));
}
function ka_campaign_id(mysqli $conn): int
{
  $q = $conn->query("SELECT setting_value FROM site_buy_settings WHERE setting_key='kadam_campaign_id' LIMIT 1");
  $r = $q ? $q->fetch_assoc() : null;
  return (int)($r['setting_value'] ?? 948645);
}
function ka_http(string $method, string $path, ?array $body, string $token): array
{
  $headers = ['Authorization: Bearer '.$token, 'Content-Type: application/json', 'Accept: application/json', 'User-Agent: curl/8.5.0'];
  $ch = curl_init(KA_BASE.$path);
  $opt = [CURLOPT_CUSTOMREQUEST=>$method, CURLOPT_RETURNTRANSFER=>true, CURLOPT_TIMEOUT=>90,
          CURLOPT_CONNECTTIMEOUT=>10, CURLOPT_HTTPHEADER=>$headers, CURLOPT_ENCODING=>''];
  if ($body !== null) $opt[CURLOPT_POSTFIELDS] = json_encode($body, JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES);
  curl_setopt_array($ch, $opt);
  $raw = curl_exec($ch);
  $http = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
  curl_close($ch);
  return ['http'=>$http, 'raw'=>$raw === false ? '' : (string)$raw];
}
function ka_allowed(string $method, string $path): bool
{
  $patterns = [
    'GET' => ['#^/campaigns/\d+$#', '#^/stats/extended/bids$#', '#^/stats/extended/campaign-restrictions/\d+$#',
              '#^/dictionaries/countries$#', '#^/campaigns/\d+/autorules$#'],
    'POST' => ['#^/campaigns/validate$#', '#^/stats/extended$#', '#^/stats/extended/bids/reset$#',
               '#^/campaigns/activate$#', '#^/campaigns/pause$#', '#^/campaigns/\d+/autorules$#'],
    'PUT' => ['#^/campaigns/\d+/bid$#', '#^/stats/extended/bids$#', '#^/campaigns/\d+/update$#', '#^/autorules/\d+/status$#'],
  ];
  foreach (($patterns[$method] ?? []) as $re) if (preg_match($re, $path)) return true;
  return false;
}
function ka_pretty(string $raw): string
{
  $j = json_decode($raw, true);
  return is_array($j) ? json_encode($j, JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES|JSON_PRETTY_PRINT) : $raw;
}

$msg = ''; $err = ''; $resp = null; $used = ['method'=>'PUT','path'=>'/campaigns/{id}/bid','body'=>''];
$history = [];
try {
  $conn = db_connect();
  $cid = ka_campaign_id($conn);
  $token = ka_bearer($conn);
  if ($token === '') throw new RuntimeException('Нет Kadam bearer');

  $cur = ka_http('GET', '/campaigns/'.$cid, null, $token);
  $curJson = json_decode($cur['raw'], true);
  $bids = (array)(($curJson['data']['bids'] ?? []));
  $defaultBody = json_encode(['bids'=>$bids], JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES|JSON_PRETTY_PRINT);

  $allIds = [];
  foreach ($bids as $grp) if (is_array($grp)) foreach ((array)($grp['countries'] ?? []) as $x) $allIds[(int)$x] = (int)$x;
  $allIds = array_values($allIds);
  $keepId = 119; // SA
  $offPathIds = [];
  foreach ($allIds as $id) if ($id !== $keepId) { $offPathIds[] = 130; $offPathIds[] = (int)$id; }
  $ops = [
    ['pathIds'=>$offPathIds, 'action'=>'off'],
    ['pathIds'=>[130,$keepId], 'action'=>'set', 'mode'=>'fixed', 'bid'=>'0.000100'],
  ];
  $offAllExceptSaBody = json_encode(['campaignIds'=>[$cid], 'bids'=>$ops], JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES|JSON_PRETTY_PRINT);

  if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'POST') {
    $used['method'] = 'PUT';
    $used['path'] = '/stats/extended/bids';
    $used['body'] = $offAllExceptSaBody;
  }

  if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST' && (string)($_POST['action'] ?? '') === 'debug_call') {
    $used['method'] = strtoupper(trim((string)($_POST['method'] ?? 'GET')));
    $used['path'] = trim((string)($_POST['path'] ?? ''));
    $used['body'] = (string)($_POST['body'] ?? '');
    if ((string)($_POST['confirm'] ?? '') !== '1') throw new RuntimeException('Нужно подтверждение отправки');
    $path = str_replace('{id}', (string)$cid, $used['path']);
    if (!ka_allowed($used['method'], $path)) throw new RuntimeException('Метод/path не разрешён: '.$used['method'].' '.$path);
    $body = null;
    if ($used['body'] !== '') {
      $body = json_decode($used['body'], true);
      if (!is_array($body)) throw new RuntimeException('Body должен быть JSON-объектом');
    }
    $resp = ka_http($used['method'], $path, $body, $token);
    $detail = json_encode(['method'=>$used['method'], 'path'=>$path, 'http'=>$resp['http'], 'campaign_id'=>$cid], JSON_UNESCAPED_UNICODE);
    $st = $conn->prepare("INSERT INTO site_buy_log(created_at,actor,action,algorithm,source_status,countries,detail,ok,error) VALUES(NOW(6),?,?,?,CAST(? AS JSON),?,CAST(? AS JSON),?,?)");
    $actor = (string)($_SERVER['PHP_AUTH_USER'] ?? 'admin'); $algo = 'kadam_api_debug';
    $src = json_encode(['kadam'=>'ok'], JSON_UNESCAPED_UNICODE); $cnt = 1;
    $ok = ($resp['http'] >= 200 && $resp['http'] < 300) ? 1 : 0; $error = $ok ? null : substr($resp['raw'],0,200);
    $st->bind_param('sssssisi', $actor, $algo, $algo, $src, $cnt, $detail, $ok, $error);
    $st->execute(); $st->close();
    $msg = 'Ответ получен: HTTP '.$resp['http'].'.';
  }

  $q = $conn->query("SELECT created_at,actor,detail,ok,LEFT(error,200) err FROM site_buy_log WHERE action='kadam_api_debug' ORDER BY id DESC LIMIT 20");
  if ($q) while ($r = $q->fetch_assoc()) $history[] = $r;
} catch (Throwable $e) {
  $err = $e->getMessage();
}
?>
<div class="d-flex justify-content-between align-items-center mb-3">
  <h3 class="mb-0">🧪 Kadam API debug — campaign <?=(int)($cid ?? 948645)?></h3>
  <a class="btn btn-sm btn-outline-secondary" href="menu.php?page=countries">← К странам</a>
</div>
<?php if ($msg !== ''): ?><div class="alert alert-success"><?=h($msg)?></div><?php endif; ?>
<?php if ($err !== ''): ?><div class="alert alert-danger"><?=h($err)?></div><?php endif; ?>

<div class="card mb-3">
  <div class="card-body">
    <div class="small text-muted mb-2">
      По умолчанию загружен запрос: <b>первый элемент bids — все страны OFF, второй — ставка SA</b>. Body редактируется вручную. Токен подставляется сервером и не показывается.
    </div>
    <form method="post" onsubmit="return confirm('Отправить запрос в Kadam?');">
      <input type="hidden" name="action" value="debug_call">
      <div class="row g-2">
        <div class="col-md-3">
          <label class="form-label small mb-0">Preset</label>
          <select class="form-select form-select-sm" id="preset">
            <option value="bid">PUT /campaigns/{id}/bid</option>
            <option value="bid_ext_off">PUT /stats/extended/bids — off</option>
            <option value="off_all_except_sa" selected>PUT /stats/extended/bids — всё OFF + ставка SA</option>
            <option value="bid_ext_on">PUT /stats/extended/bids — on</option>
            <option value="bid_ext_remove">PUT /stats/extended/bids — remove</option>
            <option value="bid_ext_get">GET /stats/extended/bids</option>
            <option value="campaign">GET /campaigns/{id}</option>
            <option value="validate">POST /campaigns/validate</option>
            <option value="stats">POST /stats/extended</option>
            <option value="countries">GET /dictionaries/countries</option>
            <option value="restr">GET /stats/extended/campaign-restrictions/{id}</option>
          </select>
        </div>
        <div class="col-md-2">
          <label class="form-label small mb-0">Method</label>
          <select class="form-select form-select-sm" name="method" id="method">
            <option>GET</option><option selected>PUT</option><option>POST</option>
          </select>
        </div>
        <div class="col-md-7">
          <label class="form-label small mb-0">Path</label>
          <input class="form-control form-control-sm" name="path" id="path" value="<?=h($used['path'])?>">
        </div>
        <div class="col-12">
          <label class="form-label small mb-0">Body (JSON)</label>
          <textarea class="form-control form-control-sm" name="body" id="body" rows="12"><?=h($used['body'] !== '' ? $used['body'] : $defaultBody)?></textarea>
        </div>
        <div class="col-12 mt-2">
          <label class="form-check"><input class="form-check-input" type="checkbox" name="confirm" value="1" required> <span class="form-check-label small">Я понимаю, что PUT/POST может изменить Kadam</span></label>
          <button class="btn btn-sm btn-warning ms-3" type="submit">Отправить</button>
        </div>
      </div>
    </form>
  </div>
</div>

<?php if ($resp !== null): ?>
<div class="card mb-3">
  <div class="card-header d-flex justify-content-between"><span>API response</span><span class="badge text-bg-secondary">HTTP <?=(int)$resp['http']?></span></div>
  <div class="card-body"><pre class="mb-0" style="max-height:500px;overflow:auto;background:#111;color:#eee;padding:12px;border-radius:6px;"><?=h(ka_pretty($resp['raw']))?></pre></div>
</div>
<?php endif; ?>

<div class="card">
  <div class="card-header">Последние debug-запросы</div>
  <div class="table-responsive">
    <table class="table table-sm table-striped mb-0">
      <thead><tr><th>Время</th><th>Кто</th><th>OK</th><th>Детали</th><th>Ошибка</th></tr></thead>
      <tbody>
      <?php if (!$history): ?><tr><td colspan="5" class="text-center text-muted">Пока нет.</td></tr><?php endif; ?>
      <?php foreach ($history as $h): ?>
        <tr><td><?=h((string)$h['created_at'])?></td><td><?=h((string)$h['actor'])?></td><td><?=((int)$h['ok']===1?'✅':'❌')?></td><td><code><?=h((string)$h['detail'])?></code></td><td class="small"><?=h((string)($h['err'] ?? ''))?></td></tr>
      <?php endforeach; ?>
      </tbody>
    </table>
  </div>
</div>

<script>
(function(){
  var cid = <?=json_encode((int)($cid ?? 948645))?>;
  var allOffBody = <?=json_encode((string)($offAllExceptSaBody ?? ''), JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES)?>;
  var b = document.getElementById('body'), m = document.getElementById('method'), p = document.getElementById('path');
  var presets = {
    bid:{method:'PUT',path:'/campaigns/{id}/bid',body:JSON.stringify({bids:[{bid:0.0001,leadCost:0.01,countries:[119]}]},null,2)},
    bid_ext_off:{method:'PUT',path:'/stats/extended/bids',body:JSON.stringify({campaignIds:[cid],bids:[{pathIds:[130,131],action:'off'}]},null,2)},
    off_all_except_sa:{method:'PUT',path:'/stats/extended/bids',body:allOffBody},
    bid_ext_on:{method:'PUT',path:'/stats/extended/bids',body:JSON.stringify({campaignIds:[cid],bids:[{pathIds:[130,131],action:'on'}]},null,2)},
    bid_ext_remove:{method:'PUT',path:'/stats/extended/bids',body:JSON.stringify({campaignIds:[cid],bids:[{pathIds:[130,131],action:'remove'}]},null,2)},
    bid_ext_get:{method:'GET',path:'/stats/extended/bids?campaignIds%5B%5D='+cid+'&perPage=500',body:''},
    campaign:{method:'GET',path:'/campaigns/{id}',body:''},
    validate:{method:'POST',path:'/campaigns/validate',body:JSON.stringify({cpType:0,type:40,name:'babeporntube.ru',countries:[119]},null,2)},
    stats:{method:'POST',path:'/stats/extended',body:JSON.stringify({campaignIds:[cid],perPage:20,filters:{dateFrom:'2026-12-04',dateTo:'2026-12-04',timezone:3}},null,2)},
    countries:{method:'GET',path:'/dictionaries/countries',body:''},
    restr:{method:'GET',path:'/stats/extended/campaign-restrictions/{id}',body:''}
  };
  document.getElementById('preset').addEventListener('change',function(){
    var x=presets[this.value]; if(!x)return;
    m.value=x.method; p.value=x.path.replace('{id}',cid); b.value=x.body;
  });
})();
</script>
