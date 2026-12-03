<?php
declare(strict_types=1);

/** Scope-local pilot CPC guard; recommendations outside the approved band are HOLD. */
final class BuyCampaignBidPolicy
{
  public static function isAllowed(float $bid, float $minimumInclusive, float $maximumInclusive): bool
  {
    return is_finite($bid) && is_finite($minimumInclusive) && is_finite($maximumInclusive)
      && $maximumInclusive >= $minimumInclusive
      && $bid >= $minimumInclusive && $bid <= $maximumInclusive;
  }

  /** @return array{eligible:bool,reason:string} */
  public static function decision(?float $bid, bool $sourcesComplete, float $campaignMaxBid, ?float $maxProfitableBid): array
  {
    if (!$sourcesComplete) return ['eligible'=>false,'reason'=>'source_incomplete'];
    if ($bid === null || !is_finite($bid)) return ['eligible'=>false,'reason'=>'recommendation_unknown'];
    if ($maxProfitableBid === null || !is_finite($maxProfitableBid) || $bid >= $maxProfitableBid)
      return ['eligible'=>false,'reason'=>'cpc_not_profitable'];
    $cap = min(0.0002, $campaignMaxBid);
    if ($bid < 0.0001) return ['eligible'=>false,'reason'=>'below_pilot_floor'];
    if (!self::isAllowed($bid, 0.0001, $cap)) return ['eligible'=>false,'reason'=>'above_pilot_cap'];
    return ['eligible'=>true,'reason'=>'in_pilot_band'];
  }
}
