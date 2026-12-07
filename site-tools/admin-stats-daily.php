<?php
declare(strict_types=1);
require_once __DIR__ . '/../config.php';
require_once __DIR__ . '/../../site-tools/admin-stats-common.php';
require_once __DIR__ . '/admin-mybid-rest.php';
$mybidPath = __DIR__ . '/MyBidMcpSite.php';
if (!file_exists($mybidPath)) $mybidPath = __DIR__ . '/../../site-tools/MyBidMcpSite.php';
require_once $mybidPath;

try {
  global $CFG;
  [$from, $to] = stats_dates();
  $db = db_connect();
  $rows = stats_rows($db, $from, $to, 'day');

  $tagId = 451024;
  $q = $db->query("SELECT setting_value FROM site_buy_settings WHERE setting_key='mybid_tag_id' LIMIT 1");
  $r = $q ? $q->fetch_assoc() : null;
  if ($r && (int)($r['setting_value'] ?? 0) > 0) $tagId = (int)$r['setting_value'];

  $revenueByDate = mybid_rest_revenue_by_date((array)($CFG['MYBID'] ?? []), $from, $to);
  $revSource = $revenueByDate ? 'MyBid' : 'fallback';
  if (!$revenueByDate && MyBidMcpSite::available()) {
    try {
      $mb = MyBidMcpSite::range($tagId, $from, $to, ['date'], false);
      if (empty($mb['truncated'])) {
        foreach ((array)($mb['rows'] ?? []) as $m) {
          $day = (string)($m['date'] ?? '');
          if ($day === '') continue;
          $revenueByDate[$day] = (float)($m['money'] ?? 0);
        }
        if ($revenueByDate) $revSource = 'MyBid MCP';
      }
    } catch (Throwable $e) {
      // keep local clicks fallback
    }
  }

  foreach ($rows as &$row) {
    $day = (string)($row['label'] ?? '');
    if ($day !== '' && array_key_exists($day, $revenueByDate)) $row['revenue'] = $revenueByDate[$day];
  }
  unset($row);

  if ($revSource !== 'MyBid') {
    echo '<div class="alert alert-warning py-2 small">MyBid недоступен — в колонке «Доход» показаны локальные данные из <code>clicks.revenue</code>.</div>';
  }
  stats_render('📅 Статистика — по дням', 'stats_daily', 'Дата', $rows, $from, $to);
} catch (Throwable $e) {
  echo '<div class="alert alert-danger"><b>ОШИБКА СТРАНИЦЫ</b><br>' . h($e->getMessage()) . '</div>';
}
