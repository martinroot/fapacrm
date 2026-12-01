<?php
declare(strict_types=1);

/** Aggregate click-table metrics once per publisher/click_id pair. */
final class PublisherMetrics
{
  /**
   * @param array<int,array<string,mixed>> $clickRows Raw clicks rows with c1, click_id and metrics.
   * @return array<string,array<string,int|float|bool|null>> Metrics keyed by macrosId (c1).
   */
  public static function byPublisher(array $clickRows): array
  {
    $clicks = [];
    foreach ($clickRows as $row) {
      $publisher = trim((string)($row['c1'] ?? ''));
      if ($publisher === '') continue;
      $clickId = trim((string)($row['click_id'] ?? ''));
      $clicks[$publisher] ??= [];
      if ($clickId === '') continue;

      $clicks[$publisher][$clickId] ??= [
        'js' => 0, 'page_views' => 0, 'watch10' => 0, 'watch_sec' => 0,
        'cost' => null, 'revenue' => null,
      ];
      $click = &$clicks[$publisher][$clickId];
      $click['js'] = max((int)$click['js'], (int)($row['js'] ?? 0) > 0 ? 1 : 0);
      $click['page_views'] = max((int)$click['page_views'], (int)($row['page_views'] ?? 0));
      $click['watch10'] = max((int)$click['watch10'], (int)($row['watch10'] ?? 0) > 0 ? 1 : 0);
      $click['watch_sec'] = max((int)$click['watch_sec'], (int)($row['watch_sec'] ?? 0));
      foreach (['cost', 'revenue'] as $moneyField) {
        if (!array_key_exists($moneyField, $row) || $row[$moneyField] === null || $row[$moneyField] === '') continue;
        $value = (float)$row[$moneyField];
        // A click ID is one paid event; repeated tracker rows must not multiply money.
        $click[$moneyField] = $click[$moneyField] === null ? $value : max((float)$click[$moneyField], $value);
      }
      unset($click);
    }

    $result = [];
    foreach ($clicks as $publisher => $ids) {
      $visitors = count($ids);
      $jsUnique = 0; $watch10Unique = 0; $pageViews = 0;
      $ourCost = 0.0; $costKnownIds = 0; $ourRevenue = 0.0; $revenueKnownIds = 0;
      foreach ($ids as $click) {
        $jsUnique += (int)$click['js'];
        $watch10Unique += (int)$click['watch10'];
        $pageViews += (int)$click['page_views'];
        if ($click['cost'] !== null) { $ourCost += (float)$click['cost']; $costKnownIds++; }
        if ($click['revenue'] !== null) { $ourRevenue += (float)$click['revenue']; $revenueKnownIds++; }
      }
      $costKnown = $visitors > 0 && $costKnownIds === $visitors;
      $revenueKnown = $visitors > 0 && $revenueKnownIds === $visitors;
      $result[$publisher] = [
        'visitors' => $visitors,
        'js_unique' => $jsUnique,
        'js_pct' => $visitors > 0 ? round($jsUnique / $visitors * 100, 1) : 0.0,
        'js_pct_exact' => $visitors > 0 ? $jsUnique / $visitors * 100 : 0.0,
        'watch10_unique' => $watch10Unique,
        'page_views' => $pageViews,
        'views_user' => $visitors > 0 ? round($pageViews / $visitors, 1) : null,
        'views_user_exact' => $visitors > 0 ? $pageViews / $visitors : null,
        'our_cost' => $costKnown ? round($ourCost, 6) : null,
        'cost_known' => $costKnown,
        'our_revenue' => $revenueKnown ? round($ourRevenue, 6) : null,
        'revenue_known' => $revenueKnown,
      ];
    }
    return $result;
  }
}
