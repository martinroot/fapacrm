<?php
declare(strict_types=1);
if (!function_exists('h')) {
  function h($v): string { return htmlspecialchars((string)$v, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'); }
}
$mcpPath = __DIR__ . '/MyBidMcpSite.php';
if (!file_exists($mcpPath)) $mcpPath = __DIR__ . '/../../site-tools/MyBidMcpSite.php';
require_once $mcpPath;

$date = gmdate('Y-m-d', time() + 3 * 3600);
$tagId = (int)($_GET['tag_id'] ?? 451024);
$fresh = (($_GET['fresh'] ?? '') === '1');
$error = '';
$tags = [];
$report = ['rows' => [], 'totals' => null, 'cached' => false, 'fetched_at' => ''];
try {
  $tagData = MyBidMcpSite::tags($fresh);
  $tags = is_array($tagData['tags'] ?? null) ? $tagData['tags'] : [];
  $report = MyBidMcpSite::range($tagId, $date, $date, ['adformat', 'spot_id', 'spot_name'], $fresh);
} catch (Throwable $e) {
  $error = 'MyBid MCP недоступен: ' . $e->getMessage();
}

$tag = null;
foreach ($tags as $t) {
  if ((int)($t['tag_id'] ?? 0) === $tagId) { $tag = $t; break; }
}
$expectedFormats = is_array($tag['adformats'] ?? null) ? $tag['adformats'] : [];

$formats = [];
foreach (($report['rows'] ?? []) as $r) {
  $fmt = (string)($r['adformat'] ?? '—');
  if (!isset($formats[$fmt])) $formats[$fmt] = ['impressions' => 0, 'clicks' => 0, 'money' => 0.0];
  $formats[$fmt]['impressions'] += (int)($r['impressions'] ?? 0);
  $formats[$fmt]['clicks'] += (int)($r['clicks'] ?? 0);
  $formats[$fmt]['money'] += (float)($r['money'] ?? 0);
}
ksort($formats);
$totals = is_array($report['totals'] ?? null) ? $report['totals'] : [];
$totalImpressions = (int)($totals['impressions'] ?? 0);
$totalClicks = (int)($totals['clicks'] ?? 0);
$totalMoney = (float)($totals['money'] ?? 0);
$totalCtr = $totalImpressions > 0 ? ($totalClicks / $totalImpressions * 100.0) : 0.0;
$totalCpm = $totalImpressions > 0 ? ($totalMoney / $totalImpressions * 1000.0) : 0.0;

function smb_norm(string $s): string { return strtolower(preg_replace('/[^a-z0-9]/i', '', $s) ?? ''); }
$seenNorm = [];
foreach (array_keys($formats) as $fmt) $seenNorm[smb_norm($fmt)] = true;
$missing = [];
foreach ($expectedFormats as $fmt) {
  $n = smb_norm((string)$fmt);
  if ($n === '' || isset($seenNorm[$n]) || isset($seenNorm[str_replace('inpage', 'inpage', $n)])) continue;
  $alias = ['inpagepush' => ['inpagepush', 'inpage'], 'push' => ['webpush', 'push'], 'instreamad' => ['instreamad', 'instream']];
  $ok = false;
  foreach (($alias[$n] ?? [$n]) as $a) if (isset($seenNorm[$a])) { $ok = true; break; }
  if (!$ok) $missing[] = (string)$fmt;
}
?>
<div class="d-flex flex-wrap align-items-center gap-2 mb-3">
  <h4 class="mb-0">MyBid — статистика за сегодня</h4>
  <span class="badge text-bg-secondary"><?=h($date)?> (UTC+3)</span>
  <?php if (!empty($report['cached'])): ?><span class="badge text-bg-light">кэш 5 мин</span><?php endif; ?>
</div>

<form method="get" class="row g-2 align-items-end mb-3">
  <input type="hidden" name="page" value="mybid_stats">
  <div class="col-12 col-md-5">
    <label class="form-label small mb-1">Сайт / Ad Code</label>
    <select name="tag_id" class="form-select form-select-sm">
      <?php foreach ($tags as $t): ?>
        <option value="<?=h((int)($t['tag_id'] ?? 0))?>" <?=((int)($t['tag_id'] ?? 0) === $tagId ? 'selected' : '')?>>
          <?=h(($t['tag_name'] ?? '?') . ' [' . (int)($t['tag_id'] ?? 0) . ']')?>
        </option>
      <?php endforeach; ?>
    </select>
  </div>
  <div class="col-auto"><button class="btn btn-sm btn-primary" type="submit">Показать</button></div>
  <div class="col-auto"><a class="btn btn-sm btn-outline-secondary" href="?page=mybid_stats&amp;tag_id=<?=$tagId?>&amp;fresh=1">Обновить</a></div>
</form>

<?php if ($error !== ''): ?>
  <div class="alert alert-warning"><?=h($error)?></div>
<?php else: ?>
  <div class="row g-2 mb-3">
    <div class="col-6 col-md-2"><div class="card"><div class="card-body p-2"><div class="small text-muted">Денег</div><div class="fs-5">$<?=number_format($totalMoney, 4)?></div></div></div></div>
    <div class="col-6 col-md-2"><div class="card"><div class="card-body p-2"><div class="small text-muted">Показов</div><div class="fs-5"><?=number_format($totalImpressions)?></div></div></div></div>
    <div class="col-6 col-md-2"><div class="card"><div class="card-body p-2"><div class="small text-muted">Кликов</div><div class="fs-5"><?=number_format($totalClicks)?></div></div></div></div>
    <div class="col-6 col-md-2"><div class="card"><div class="card-body p-2"><div class="small text-muted">CTR</div><div class="fs-5"><?=number_format($totalCtr, 2)?>%</div></div></div></div>
    <div class="col-6 col-md-2"><div class="card"><div class="card-body p-2"><div class="small text-muted">CPM</div><div class="fs-5">$<?=number_format($totalCpm, 4)?></div></div></div></div>
  </div>

  <?php if ($missing): ?>
    <div class="alert alert-danger small">
      Ожидаемые форматы без показов сегодня: <?=h(implode(', ', $missing))?>.
    </div>
  <?php endif; ?>

  <h5 class="mt-3">Форматы</h5>
  <table class="table table-sm table-striped">
    <thead><tr><th>Формат</th><th class="text-end">Показов</th><th class="text-end">Кликов</th><th class="text-end">CTR</th><th class="text-end">CPM</th><th class="text-end">Денег</th></tr></thead>
    <tbody>
      <?php if (!$formats): ?><tr><td colspan="6" class="text-muted">Спотов нет данных за сегодня</td></tr><?php endif; ?>
      <?php foreach ($formats as $fmt => $v): ?>
        <?php $ctr = $v['impressions'] > 0 ? ($v['clicks'] / $v['impressions'] * 100.0) : 0.0; ?>
        <?php $cpm = $v['impressions'] > 0 ? ($v['money'] / $v['impressions'] * 1000.0) : 0.0; ?>
        <tr class="<?=($v['impressions'] === 0 || $v['money'] <= 0) ? 'table-danger' : ''?>">
          <td><?=h($fmt)?></td>
          <td class="text-end"><?=number_format($v['impressions'])?></td>
          <td class="text-end"><?=number_format($v['clicks'])?></td>
          <td class="text-end"><?=number_format($ctr, 2)?>%</td>
          <td class="text-end">$<?=number_format($cpm, 4)?></td>
          <td class="text-end">$<?=number_format($v['money'], 4)?></td>
        </tr>
      <?php endforeach; ?>
    </tbody>
  </table>

  <h5 class="mt-4">Слоты</h5>
  <table class="table table-sm table-striped">
    <thead><tr><th>Формат</th><th>Слот</th><th class="text-end">Показов</th><th class="text-end">Кликов</th><th class="text-end">CTR</th><th class="text-end">Денег</th></tr></thead>
    <tbody>
      <?php if (!($report['rows'] ?? [])): ?><tr><td colspan="6" class="text-muted">Спотов нет данных за сегодня</td></tr><?php endif; ?>
      <?php foreach (($report['rows'] ?? []) as $r): ?>
        <tr>
          <td><?=h($r['adformat'] ?? '—')?></td>
          <td><?=h(($r['spot_name'] ?? '?') . ' [' . (int)($r['spot_id'] ?? 0) . ']')?></td>
          <td class="text-end"><?=number_format((int)($r['impressions'] ?? 0))?></td>
          <td class="text-end"><?=number_format((int)($r['clicks'] ?? 0))?></td>
          <td class="text-end"><?=number_format((float)($r['ctr'] ?? 0), 2)?>%</td>
          <td class="text-end">$<?=number_format((float)($r['money'] ?? 0), 4)?></td>
        </tr>
      <?php endforeach; ?>
    </tbody>
  </table>
<?php endif; ?>
