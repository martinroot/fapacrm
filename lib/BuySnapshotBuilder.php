<?php
declare(strict_types=1);

require_once __DIR__ . '/BuySuggest.php';

/** Merge same-window campaign sources without conflating their counters. */
final class BuySnapshotBuilder
{
  public static function campaignCountries(array $kadamRows, array $moneyByCc, array $clicksByCc, array $cfg): array
  {
    $kadam = [];
    foreach ($kadamRows as $row) {
      $cc = strtoupper(trim((string)($row['cc'] ?? '')));
      if (!preg_match('/^[A-Z]{2}$/', $cc)) continue;
      $kadam[$cc] = $row;
    }
    $countries = array_unique(array_merge(array_keys($kadam), array_keys($moneyByCc), array_keys($clicksByCc)));
    sort($countries, SORT_STRING);

    $out = [];
    foreach ($countries as $cc) {
      $k = $kadam[$cc] ?? null;
      $m = $moneyByCc[$cc] ?? null;
      $c = $clicksByCc[$cc] ?? null;
      $kClicks = (float)($k['clicks'] ?? 0);
      $kSpend = $k !== null && isset($k['spend']) && is_numeric($k['spend']) ? (float)$k['spend'] : null;
      $money = $m !== null ? (float)($m['money'] ?? 0) : null;
      $impressions = $m !== null ? (float)($m['impressions'] ?? 0) : null;
      $moneyClicks = $m !== null ? (float)($m['clicks'] ?? 0) : null;
      $jsUnique = (int)($c['js_unique'] ?? 0);
      $eligible = $k !== null && $m !== null && $c !== null
        && $kClicks > 0 && $kSpend !== null && $kSpend > 0
        && $money !== null && $money > $kSpend
        && $impressions !== null && $impressions > 0
        && $moneyClicks !== null && $moneyClicks > 0
        && $jsUnique > 0;
      $suggestion = $eligible ? BuySuggest::make([
        'money'=>$money, 'impressions'=>$impressions, 'clicks'=>$moneyClicks, 'visitors'=>$jsUnique,
      ], $cfg) : null;

      $out[$cc] = [
        'cc'=>$cc,
        'kadam_id'=>(int)($k['kid'] ?? 0),
        'title'=>(string)($k['title'] ?? $cc),
        'kadam_clicks'=>$kClicks,
        'kadam_spend'=>$kSpend,
        'kadam_views'=>(float)($k['views'] ?? 0),
        'current_bid'=>isset($k['current_bid']) ? (float)$k['current_bid'] : null,
        'money'=>$money,
        'country_profit'=>$money !== null && $kSpend !== null ? round($money - $kSpend, 6) : null,
        'country_roi_pct'=>$money !== null && $kSpend !== null && $kSpend > 0 ? round(($money - $kSpend) / $kSpend * 100, 4) : null,
        'max_profitable_cpc'=>$money !== null && $kClicks > 0 ? $money / $kClicks : null,
        'impressions'=>$impressions === null ? null : (int)$impressions,
        'money_clicks'=>$moneyClicks === null ? null : (int)$moneyClicks,
        'epm'=>$money !== null && $impressions !== null && $impressions > 0 ? round($money / $impressions * 1000, 6) : null,
        'epc'=>$money !== null && $moneyClicks !== null && $moneyClicks > 0 ? round($money / $moneyClicks, 6) : null,
        'click_rows'=>(int)($c['click_rows'] ?? 0),
        'visitors'=>(int)($c['visitors'] ?? 0),
        'js_unique'=>$jsUnique,
        'js_pct'=>(float)($c['js_pct'] ?? 0),
        'watch10_unique'=>(int)($c['watch10_unique'] ?? 0),
        'page_views'=>(int)($c['page_views'] ?? 0),
        'views_user'=>$c['views_user'] ?? null,
        'our_cost'=>$c['cost'] ?? null,
        'direct_revenue'=>$c['revenue'] ?? null,
        'ads_per_js_user'=>$suggestion['ads_per_user'] ?? null,
        'ads_per_user'=>$suggestion['ads_per_user'] ?? null,
        'ads_overload'=>$suggestion['ads_overload'] ?? false,
        'suggested_bid'=>$suggestion['suggested_bid'] ?? null,
        'recommendation_status'=>$eligible ? 'shadow_candidate' : 'insufficient_data',
        'hold_reason'=>$eligible ? null : self::holdReason($k, $m, $c),
      ];
    }
    return $out;
  }

  private static function holdReason(?array $kadam, ?array $money, ?array $clicks): string
  {
    if ($kadam === null || (float)($kadam['clicks'] ?? 0) <= 0) return 'no_kadam_sample';
    if ($money === null || (float)($money['money'] ?? 0) <= 0
        || (float)($money['impressions'] ?? 0) <= 0 || (float)($money['clicks'] ?? 0) <= 0) {
      return 'no_direct_monetization_sample';
    }
    if (!isset($kadam['spend']) || !is_numeric($kadam['spend']) || (float)$kadam['spend'] <= 0)
      return 'country_spend_unknown';
    if ((float)$money['money'] <= (float)$kadam['spend']) return 'country_not_profitable';
    if ($clicks === null || (int)($clicks['js_unique'] ?? 0) <= 0) return 'no_js_confirmed_click_ids';
    return 'incomplete_sources';
  }
}
