<?php
declare(strict_types=1);

/** Aggregate tracker rows into campaign-country click-ID facts. */
final class BuyClickMetrics
{
  /** @return array<string,array<string,int|float|null>> keyed by ISO country */
  public static function byCountry(array $rows): array
  {
    $by = [];
    foreach ($rows as $row) {
      $cc = strtoupper(trim((string)($row['cc'] ?? '')));
      $clickId = trim((string)($row['click_id'] ?? ''));
      if (!preg_match('/^[A-Z]{2}$/', $cc)) continue;
      $by[$cc] ??= [];
      if ($clickId === '') continue;
      $by[$cc][$clickId] ??= [
        'rows'=>0,'js'=>0,'page_views'=>0,'watch10'=>0,'watch_sec'=>0,
        'cost'=>null,'revenue'=>null,
      ];
      $click = &$by[$cc][$clickId];
      $click['rows']++;
      $click['js'] = max((int)$click['js'], (int)($row['js'] ?? 0) > 0 ? 1 : 0);
      $click['page_views'] = max((int)$click['page_views'], (int)($row['page_views'] ?? 0));
      $click['watch10'] = max((int)$click['watch10'], (int)($row['watch10'] ?? 0) > 0 ? 1 : 0);
      $click['watch_sec'] = max((int)$click['watch_sec'], (int)($row['watch_sec'] ?? 0));
      foreach (['cost','revenue'] as $moneyKey) {
        if (!array_key_exists($moneyKey, $row) || $row[$moneyKey] === null || $row[$moneyKey] === '') continue;
        $value = (float)$row[$moneyKey];
        $click[$moneyKey] = $click[$moneyKey] === null ? $value : max((float)$click[$moneyKey], $value);
      }
      unset($click);
    }

    $out = [];
    foreach ($by as $cc => $ids) {
      $rawRows = 0; $js = 0; $watch10 = 0; $pageViews = 0;
      $cost = 0.0; $costKnown = false; $revenue = 0.0; $revenueKnown = false;
      foreach ($ids as $click) {
        $rawRows += (int)$click['rows'];
        $js += (int)$click['js'];
        $watch10 += (int)$click['watch10'];
        $pageViews += (int)$click['page_views'];
        if ($click['cost'] !== null) { $cost += (float)$click['cost']; $costKnown = true; }
        if ($click['revenue'] !== null) { $revenue += (float)$click['revenue']; $revenueKnown = true; }
      }
      $visitors = count($ids);
      $out[$cc] = [
        'click_rows'=>$rawRows,
        'visitors'=>$visitors,
        'js_unique'=>$js,
        'js_pct'=>$visitors > 0 ? round($js / $visitors * 100, 1) : 0.0,
        'watch10_unique'=>$watch10,
        'page_views'=>$pageViews,
        'views_user'=>$visitors > 0 ? round($pageViews / $visitors, 1) : null,
        'cost'=>$costKnown ? round($cost, 6) : null,
        'revenue'=>$revenueKnown ? round($revenue, 6) : null,
      ];
    }
    ksort($out, SORT_STRING);
    return $out;
  }
}
