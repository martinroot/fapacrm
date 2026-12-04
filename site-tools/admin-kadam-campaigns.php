<?php
declare(strict_types=1);
/** Kadam campaigns list with v1 start/stop actions. */
require_once __DIR__ . '/../config.php';

const KC_BASE = 'https://partners.kadam.net/api/v1';
const KC_TARGET_CAMPAIGN = 948645;
const KC_DOMAIN = 'babeporntube.ru';

function kc_bearer(): string
{
  static $tok;
  if (is_string($tok)) return $tok;
  $tok = '';
  $db = db_connect();
  $q = $db->query('SELECT bearer FROM fapacrm.v_babe_kadam_bearer LIMIT 1');
  if ($q && ($r = $q->fetch_assoc())) {
    $t = trim((string)($r['bearer'] ?? ''));
    if ($t !== '') $tok = $t;
  }
  return $tok;
}

function kc_http(string $path, string $method = 'GET', ?array $body = null): array
{
  $token = kc_bearer();
  $h = ['Authorization: Bearer ' . $token, 'Content-Type: application/json'];
  $c = curl_init(KC_BASE . $path);
  $opt = [
    CURLOPT_CUSTOMREQUEST => $method,
    CURLOPT_RETURNTRANSFER => 1,
    CURLOPT_TIMEOUT => 45,
    CURLOPT_CONNECTTIMEOUT => 10,
    CURLOPT_HTTPHEADER => $h,
    CURLOPT_ENCODING => '',
  ];
  if ($body !== null) $opt[CURLOPT_POSTFIELDS] = json_encode($body, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
  curl_setopt_array($c, $opt);
  $raw = curl_exec($c);
  $http = (int)curl_getinfo($c, CURLINFO_HTTP_CODE);
  curl_close($c);
  return ['http' => $http, 'raw' => $raw === false ? '' : (string)$raw];
}

function kc_campaign(int $cid): array
{
  $r = kc_http('/campaigns/' . $cid);
  $j = json_decode($r['raw'], true);
  return is_array($j) && !empty($j['success']) ? (array)($j['data'] ?? []) : [];
}

function kc_status(array $c): string
{
  $state = $c['state'] ?? null;
  if (is_array($state) && !empty($state['label'])) return (string)$state['label'];
  $map = [0 => 'Paused', 1 => 'Active', 10 => 'Active', 140 => 'Blocked', 200 => 'Moderation'];
  $s = (int)($c['status'] ?? -1);
  return $map[$s] ?? ('status ' . $s);
}

function kc_is_own_domain(array $c): bool
{
  $host = strtolower(trim((string)parse_url((string)($c['url'] ?? ''), PHP_URL_HOST)));
  $host = preg_replace('/^www\./', '', $host);
  if ($host === KC_DOMAIN) return true;
  return strtolower(trim((string)($c['name'] ?? ''))) === KC_DOMAIN;
}

$msg = '';
$err = '';
try {
  if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') {
    $cid = (int)($_POST['campaign_id'] ?? 0);
    $action = (string)($_POST['action'] ?? '');
    if ($cid <= 0 || !in_array($action, ['start', 'stop'], true)) {
      throw new RuntimeException('Некорректный запрос');
    }
    $path = $action === 'start' ? '/campaigns/activate' : '/campaigns/pause';
    $r = kc_http($path, 'POST', ['campaignIds' => [$cid]]);
    $j = json_decode($r['raw'], true);
    if ($r['http'] !== 200 || !is_array($j) || empty($j['success'])) {
      throw new RuntimeException('Kadam отклонил действие: HTTP ' . $r['http'] . ' ' . substr($r['raw'], 0, 300));
    }
    $rb = kc_campaign($cid);
    $msg = 'Кампания ' . $cid . ': ' . ($action === 'start' ? 'старт' : 'стоп') . ', readback — ' . kc_status($rb);
  }

  if (kc_bearer() === '') throw new RuntimeException('Нет Kadam bearer в CRM');
  $archive = (int)($_GET['archive'] ?? 0);
  $filters = ['archive' => $archive];
  $r = kc_http('/campaigns', 'POST', ['page' => 1, 'perPage' => 500, 'filters' => $filters]);
  $j = json_decode($r['raw'], true);
  if (!is_array($j) || empty($j['success'])) {
    throw new RuntimeException('Kadam list failed: HTTP ' . $r['http'] . ' ' . substr($r['raw'], 0, 300));
  }
  $data = (array)($j['data'] ?? []);
  $allRows = $data['items'] ?? $data['rows'] ?? [];
  if (!is_array($allRows)) $allRows = [];
  $rows = [];
  foreach ($allRows as $wrap) {
    $c = is_array($wrap) && isset($wrap['campaign']) && is_array($wrap['campaign']) ? $wrap['campaign'] : $wrap;
    if (is_array($c) && kc_is_own_domain($c)) $rows[] = $wrap;
  }
} catch (Throwable $e) {
  $err = $e->getMessage();
  $rows = [];
}
?>
<div class="d-flex justify-content-between align-items-center mb-3">
  <h3 class="mb-0">📣 Kadam — кампании <?=h(KC_DOMAIN)?></h3>
  <a class="btn btn-sm btn-outline-secondary" href="menu.php?page=dashboard">← Назад</a>
</div>

<?php if ($msg !== ''): ?><div class="alert alert-success"><?=h($msg)?></div><?php endif; ?>
<?php if ($err !== ''): ?><div class="alert alert-danger"><?=h($err)?></div><?php endif; ?>

<form class="row g-2 mb-3" method="get">
  <input type="hidden" name="page" value="kadam_campaigns">
  <div class="col-auto">
    <select class="form-select form-select-sm" name="archive">
      <option value="0" <?=(($archive ?? 0) === 0 ? 'selected' : '')?>>Активные</option>
      <option value="1" <?=(($archive ?? 0) === 1 ? 'selected' : '')?>>Архив</option>
    </select>
  </div>
  <div class="col-auto"><button class="btn btn-sm btn-primary" type="submit">Показать</button></div>
</form>

<div class="small text-muted mb-2">Найдено: <?=count($rows)?></div>

<div class="table-responsive">
  <table class="table table-sm table-striped align-middle">
    <thead><tr>
      <th>ID</th><th>Название</th><th>Статус</th><th>Тип</th><th>Ставка</th><th>URL</th><th style="width:150px">Действие</th>
    </tr></thead>
    <tbody>
    <?php foreach ($rows as $wrap): ?>
      <?php
        $c = is_array($wrap) && isset($wrap['campaign']) && is_array($wrap['campaign']) ? $wrap['campaign'] : $wrap;
        if (!is_array($c)) continue;
        $cid = (int)($c['id'] ?? 0);
        $cls = ($cid === KC_TARGET_CAMPAIGN) ? 'table-primary' : '';
        $type = $c['type'] ?? '';
        if (is_array($type)) {
          $type = $type['label'] ?? $type['name'] ?? $type['title'] ?? json_encode($type, JSON_UNESCAPED_UNICODE);
        }
        $bid = '-';
        if (!empty($c['bids']) && is_array($c['bids'])) {
          $b0 = reset($c['bids']);
          if (is_array($b0) && isset($b0['bid'])) $bid = (string)$b0['bid'];
        }
      ?>
      <tr class="<?=h($cls)?>">
        <td><?=$cid?></td>
        <td><?=h((string)($c['name'] ?? ''))?></td>
        <td><?=h(kc_status($c))?></td>
        <td><?=h((string)$type)?></td>
        <td><?=h($bid)?></td>
        <td class="small text-truncate" style="max-width:360px"><?=h((string)($c['url'] ?? ''))?></td>
        <td>
          <form method="post" class="d-inline" onsubmit="return confirm('Старт кампании <?=$cid?>?');">
            <input type="hidden" name="campaign_id" value="<?=$cid?>">
            <button class="btn btn-sm btn-success" name="action" value="start" type="submit">START</button>
          </form>
          <form method="post" class="d-inline" onsubmit="return confirm('СТОП кампании <?=$cid?>?');">
            <input type="hidden" name="campaign_id" value="<?=$cid?>">
            <button class="btn btn-sm btn-warning" name="action" value="stop" type="submit">STOP</button>
          </form>
        </td>
      </tr>
    <?php endforeach; ?>
    </tbody>
  </table>
</div>
