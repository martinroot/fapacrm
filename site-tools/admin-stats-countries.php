<?php
declare(strict_types=1);
require_once __DIR__ . '/../config.php';
require_once __DIR__ . '/../../site-tools/admin-stats-common.php';

try {
  [$from, $to] = stats_dates();
  $rows = stats_rows(db_connect(), $from, $to, 'country');
  stats_render('🌍 Статистика — по странам', 'stats_countries', 'Страна', $rows, $from, $to);
} catch (Throwable $e) {
  echo '<div class="alert alert-danger"><b>ОШИБКА СТРАНИЦЫ</b><br>' . h($e->getMessage()) . '</div>';
}
