<?php
declare(strict_types=1);

/** Чистые формулы рекомендации ставки. Никаких API/БД/секретов. */
final class BuySuggest
{
  public const MIN_BID = 0.0001;

  public static function clamp(float $v, float $min, float $max): float
  {
    return round(max($min, min($max, $v)), 6);
  }

  /** @param array{money?:float,impressions?:float,clicks?:float,visitors?:float} $m
   *  @param array{coef_cpc?:float,coef_epm?:float,max_ads_per_user?:int,max_bid?:float} $cfg */
  public static function make(array $m, array $cfg): array
  {
    $money = max(0.0, (float)($m['money'] ?? 0));
    $impr  = max(0.0, (float)($m['impressions'] ?? 0));
    $clicks = max(0.0, (float)($m['clicks'] ?? 0));
    $visitors = max(0.0, (float)($m['visitors'] ?? 0));
    $epc = $clicks > 0 ? $money / $clicks : 0.0;
    $epm = $impr > 0 ? $money / $impr * 1000 : 0.0;
    $adsPerUser = $visitors > 0 ? $impr / $visitors : 0.0;
    $coefCpc = max(0.01, (float)($cfg['coef_cpc'] ?? 0.5));
    $coefEpm = max(0.01, (float)($cfg['coef_epm'] ?? 1.0));
    $maxAds = max(1, (int)($cfg['max_ads_per_user'] ?? 20));
    $maxBid = max(self::MIN_BID, (float)($cfg['max_bid'] ?? 0.0215));
    $cpcTarget = $epc * $coefCpc;
    $epmTarget = $epc * $coefEpm;
    $raw = $clicks > 0 && $impr > 0 ? min($cpcTarget, $epmTarget) : self::MIN_BID;
    $overload = $adsPerUser > $maxAds;
    if ($overload) $raw *= 0.5;
    return [
      'epc' => round($epc, 8), 'epm' => round($epm, 8),
      'ads_per_user' => round($adsPerUser, 2), 'ads_overload' => $overload,
      'cpc_target' => round($cpcTarget, 8), 'epm_target' => round($epmTarget, 8),
      'suggested_bid' => self::clamp($raw, self::MIN_BID, $maxBid),
    ];
  }
}
