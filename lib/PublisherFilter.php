<?php
declare(strict_types=1);

/** Чистая проверка паблишера по сохранённым критериям качества. */
final class PublisherFilter
{
  /** @return string[] причины, почему строка не проходит (пусто = проходит) */
  public static function fails(array $row, array $c): array
  {
    $why = [];
    if ((int)$c['min_clicks'] > 0 && (float)($row['k_clicks'] ?? 0) < (int)$c['min_clicks'])
      $why[] = 'мало кликов';
    if (isset($c['max_roi_pct']) && $c['max_roi_pct'] !== '' && (float)($row['k_roi'] ?? $row['roi'] ?? 0) < (float)$c['max_roi_pct'])
      $why[] = 'ROI ниже порога';
    if (isset($c['min_js_pct']) && $c['min_js_pct'] !== '' && (float)($row['js_pct'] ?? 0) < (float)$c['min_js_pct'])
      $why[] = 'JS ниже порога';
    if (isset($c['min_watch10']) && $c['min_watch10'] !== '' && (float)($row['w10'] ?? 0) < (float)$c['min_watch10'])
      $why[] = 'мало 10s+';
    if (isset($c['min_views_user']) && $c['min_views_user'] !== '' && (float)($row['views_user_exact'] ?? $row['views_user'] ?? 0) < (float)$c['min_views_user'])
      $why[] = 'мало views/user';
    if (isset($c['max_views_user']) && $c['max_views_user'] !== '' && (float)($row['views_user_exact'] ?? $row['views_user'] ?? 0) > (float)$c['max_views_user'])
      $why[] = 'слишком много views/user';
    if (!empty($c['blacklist_only']) && empty($row['bl']))
      $why[] = 'не в BL';
    return $why;
  }

  /** Значения по умолчанию (все критерии мягкие, ничего не скрываем). */
  public static function defaults(): array
  {
    return [
      'min_clicks' => 0, 'max_roi_pct' => null, 'min_js_pct' => null,
      'min_watch10' => null, 'min_views_user' => null, 'max_views_user' => null,
      'blacklist_only' => 0, 'hide_failing' => 0,
    ];
  }
}
