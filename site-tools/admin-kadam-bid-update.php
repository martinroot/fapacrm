<?php
declare(strict_types=1);
/** Dedicated Kadam v1 PUT /campaigns/{id}/bid console. */
require_once __DIR__ . '/../config.php';

const KB_BASE = 'https://partners.kadam.net/api/v1';

function kb_bearer(mysqli $conn): string
{
  $q = $conn->query('SELECT bearer FROM fapacrm.v_babe_kadam_bearer LIMIT 1');
  $r = $q ? $q->fetch_assoc() : null;
  return trim((string)($r['bearer'] ?? ''));
}
function kb_campaign_id(mysqli $conn): int
{
  $q = $conn->query("SELECT setting_value FROM site_buy_settings WHERE setting_key='kadam_campaign_id' LIMIT 1");
  $r = $q ? $q->fetch_assoc() : null;
  return (int)($r['setting_value'] ?? 948645);
}
function kb_http(string $method, string $path, ?array $body, string $token): array
{
  $headers = ['Authorization: Bearer '.$token, 'Content-Type: application/json', 'Accept: application/json', 'User-Agent: curl/8.5.0'];
  $ch = curl_init(KB_BASE.$path);
  $opt = [CURLOPT_CUSTOMREQUEST=>$method, CURLOPT_RETURNTRANSFER=>true, CURLOPT_TIMEOUT=>90,
          CURLOPT_CONNECTTIMEOUT=>10, CURLOPT_HTTPHEADER=>$headers, CURLOPT_ENCODING=>''];
  if ($body !== null) $opt[CURLOPT_POSTFIELDS] = json_encode($body, JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES);
  curl_setopt_array($ch, $opt);
  $raw = curl_exec($ch); $http = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE); curl_close($ch);
  return ['http'=>$http, 'raw'=>$raw === false ? '' : (string)$raw];
}
function kb_pretty(string $raw): string
{
  $j = json_decode($raw, true);
  return is_array($j) ? json_encode($j, JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES|JSON_PRETTY_PRINT) : $raw;
}

$msg = ''; $err = ''; $resp = null; $bodyText = ''; $cid = 948645;
$history = [];
try {
  $conn = db_connect(); $cid = kb_campaign_id($conn); $token = kb_bearer($conn);
  if ($token === '') throw new RuntimeException('Нет Kadam bearer');

  $cur = kb_http('GET', '/campaigns/'.$cid, null, $token);
  $curJson = json_decode($cur['raw'], true);
  $bids = (array)(($curJson['data']['bids'] ?? []));
  $bodyText = json_encode(['bids'=>$bids], JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES|JSON_PRETTY_PRINT);

  if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST' && (string)($_POST['action'] ?? '') === 'debug_bid_update') {
    if ((string)($_POST['confirm'] ?? '') !== '1') throw new RuntimeException('Нужно подтверждение');
    $cid = (int)($_POST['campaign_id'] ?? $cid);
    if ($cid <= 0) throw new RuntimeException('campaign_id должен быть положительным');
    $bodyText = (string)($_POST['body'] ?? '');
    $payload = json_decode($bodyText, true);
    if (!is_array($payload) || !isset($payload['bids']) || !is_array($payload['bids'])) {
      throw new RuntimeException('Body должен быть JSON с полем bids (массив)');
    }
    $resp = kb_http('PUT', '/campaigns/'.$cid.'/bid', $payload, $token);
    $detail = json_encode(['method'=>'PUT','path'=>'/campaigns/'.$cid.'/bid','http'=>$resp['http'],'campaign_id'=>$cid], JSON_UNESCAPED_UNICODE);
    $st = $conn->prepare("INSERT INTO site_buy_log(created_at,actor,action,algorithm,source_status,countries,detail,ok,error) VALUES(NOW(6),?,?,?,CAST(? AS JSON),?,CAST(? AS JSON),?,?)");
    $actor = (string)($_SERVER['PHP_AUTH_USER'] ?? 'admin'); $algo = 'kadam_bid_update';
    $src = json_encode(['kadam'=>'ok'], JSON_UNESCAPED_UNICODE); $cnt = count($payload['bids']);
    $ok = ($resp['http'] >= 200 && $resp['http'] < 300) ? 1 : 0; $error = $ok ? null : substr($resp['raw'],0,200);
    $st->bind_param('ssssisis', $actor, $algo, $algo, $src, $cnt, $detail, $ok, $error);
    $st->execute();
    $st->close();
    $msg = 'PUT /bid отправлен, HTTP '.$resp['http'].'.';
  }

  $q = $conn->query("SELECT created_at,actor,detail,ok,LEFT(error,200) err FROM site_buy_log WHERE action='kadam_bid_update' ORDER BY id DESC LIMIT 20");
  if ($q) while ($r = $q->fetch_assoc()) $history[] = $r;
} catch (Throwable $e) {
  $err = $e->getMessage();
}
?>
<div class="d-flex justify-content-between align-items-center mb-3">
  <h3 class="mb-0">🧮 Kadam Bid update — PUT /campaigns/{id}/bid</h3>
  <a class="btn btn-sm btn-outline-secondary" href="menu.php?page=kadam_api_debug">← API debug</a>
</div>
<?php if ($msg !== ''): ?><div class="alert alert-success"><?=h($msg)?></div><?php endif; ?>
<?php if ($err !== ''): ?><div class="alert alert-danger"><?=h($err)?></div><?php endif; ?>

<div class="card mb-3">
  <div class="card-body">
    <div class="small text-muted mb-2">
      Endpoint: <code>PUT /campaigns/{id}/bid</code>. Body редактируется вручную. Токен подставляется сервером и не показывается.
      Формат: <code>{"bids":[{"bid":0.0001,"leadCost":0.01,"countries":[119]}]}</code>.
    </div>
    <form method="post" onsubmit="return confirm('Отправить PUT /campaigns/{id}/bid в Kadam?');">
      <input type="hidden" name="action" value="debug_bid_update">
      <div class="row g-2">
        <div class="col-md-3">
          <label class="form-label small mb-0">Campaign ID</label>
          <input class="form-control form-control-sm" type="number" name="campaign_id" value="<?=h((string)$cid)?>">
        </div>
        <div class="col-12">
          <label class="form-label small mb-0">Body JSON</label>
          <textarea class="form-control form-control-sm" name="body" rows="14"><?=h($bodyText)?></textarea>
        </div>
        <div class="col-12 mt-2">
          <label class="form-check"><input class="form-check-input" type="checkbox" name="confirm" value="1" required> <span class="form-check-label small">Я понимаю, что это меняет ставки Kadam</span></label>
          <button class="btn btn-sm btn-warning ms-3" type="submit">Отправить PUT /bid</button>
        </div>
      </div>
    </form>
  </div>
</div>

<?php if ($resp !== null): ?>
<div class="card mb-3">
  <div class="card-header d-flex justify-content-between"><span>API response</span><span class="badge text-bg-secondary">HTTP <?=(int)$resp['http']?></span></div>
  <div class="card-body"><pre class="mb-0" style="max-height:500px;overflow:auto;background:#111;color:#eee;padding:12px;border-radius:6px;"><?=h(kb_pretty($resp['raw']))?></pre></div>
</div>
<?php endif; ?>

<div class="card">
  <div class="card-header">История Bid update</div>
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
