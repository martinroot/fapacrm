<?php
declare(strict_types=1);

/** Buy-only gate; display filters alone never authorize a publisher write. */
final class BuyPublisherEligibility
{
  /** @return array{eligible:bool,reason:string} */
  public static function evaluate(array $row, array $criteria): array
  {
    if (($row['source_status'] ?? '') !== 'ok')
      return ['eligible'=>false,'reason'=>'source_incomplete'];
    if (empty($row['mapping_verified']))
      return ['eligible'=>false,'reason'=>'publisher_mapping_unverified'];

    $js = $row['js_pct_exact'] ?? null;
    $views = $row['views_user_exact'] ?? null;
    if (!is_numeric($js) || !is_numeric($views))
      return ['eligible'=>false,'reason'=>'quality_unknown'];
    if ((float)$js <= (float)($criteria['min_js_pct'] ?? 15.0))
      return ['eligible'=>false,'reason'=>'js_not_above_threshold'];
    $minViews = (float)($criteria['min_views_user'] ?? 3.0);
    $maxViews = (float)($criteria['max_views_user'] ?? 4.0);
    if ((float)$views < $minViews || (float)$views > $maxViews)
      return ['eligible'=>false,'reason'=>'views_user_out_of_range'];

    if (empty($row['cost_known']) || empty($row['revenue_known'])
        || !isset($row['our_cost'], $row['our_revenue'])
        || !is_numeric($row['our_cost']) || !is_numeric($row['our_revenue']))
      return ['eligible'=>false,'reason'=>'profit_unknown'];
    if ((float)$row['our_revenue'] <= (float)$row['our_cost'])
      return ['eligible'=>false,'reason'=>'not_profitable'];
    return ['eligible'=>true,'reason'=>'profitable_quality_qualified'];
  }
}
