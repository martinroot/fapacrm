<?php
declare(strict_types=1);

/** Чистые формулы рекомендации ставки. Никаких API/БД/секретов. */
final class BuySuggest
{
  public const MIN_BID = 0.0001;




  /** Свернуть дата×гео в одну строку на страну за весь период. */
  public static function countryRows(array $rows): array
  {
    $by = [];
    foreach ($rows as $r) {
      $cc = strtoupper((string)($r['cc'] ?? ''));
      if ($cc === '' || (float)($r['money'] ?? 0) <= 0) continue;
      if (!isset($by[$cc])) $by[$cc] = [
        'cc' => $cc, 'clicks' => 0, 'impressions' => 0, 'money' => 0.0, 'dates' => [],
      ];
      $by[$cc]['clicks'] += (int)($r['clicks'] ?? 0);
      $by[$cc]['impressions'] += (int)($r['impressions'] ?? 0);
      $by[$cc]['money'] += (float)($r['money'] ?? 0);
      if (!empty($r['date'])) $by[$cc]['dates'][(string)$r['date']] = true;
    }
    $out = [];
    foreach ($by as $c) {
      $impr = $c['impressions']; $clicks = $c['clicks'];
      $epm = $impr > 0 ? $c['money'] / $impr * 1000 : 0.0;
      $epc = $clicks > 0 ? $c['money'] / $clicks : 0.0;
      $out[] = [
        'cc' => $c['cc'], 'days' => count($c['dates']),
        'clicks' => $clicks, 'impressions' => $impr, 'money' => round($c['money'], 6),
        'epm' => $c['impressions'] > 0 ? round($epm, 6) : null, 'epc' => round($epc, 6),
        'suggested_bid' => self::bidFromEpc($epc),
      ];
    }
    usort($out, static fn($a, $b) => ($b['impressions'] <=> $a['impressions']) ?: ($b['money'] <=> $a['money']));
    return $out;
  }

  /** Свернуть строки дата×гео в итоги по дням (для аккаунтного режима). */
  public static function dailyRows(array $rows): array
  {
    $by = [];
    foreach ($rows as $r) {
      $date = (string)($r['date'] ?? '');
      if ($date === '') continue;
      if (!isset($by[$date])) $by[$date] = [
        'date' => $date, 'clicks' => 0, 'impressions' => 0, 'money' => 0.0, 'geos' => [],
      ];
      $by[$date]['clicks'] += (int)($r['clicks'] ?? 0);
      $by[$date]['impressions'] += (int)($r['impressions'] ?? 0);
      $by[$date]['money'] += (float)($r['money'] ?? 0);
      $by[$date]['geos'][] = [
        'cc' => (string)($r['cc'] ?? ''),
        'impressions' => (int)($r['impressions'] ?? 0),
        'money' => (float)($r['money'] ?? 0),
      ];
    }
    $out = [];
    foreach ($by as $d) {
      usort($d['geos'], static fn($a, $b) => ($b['impressions'] <=> $a['impressions']) ?: ($b['money'] <=> $a['money']));
      $top = array_slice($d['geos'], 0, 8);
      $out[] = [
        'date' => $d['date'], 'clicks' => $d['clicks'], 'impressions' => $d['impressions'],
        'money' => round($d['money'], 6), 'countries' => count($d['geos']),
        'top_geos' => $top,
        'epm' => $d['impressions'] > 0 ? round($d['money'] / $d['impressions'] * 1000, 6) : 0.0,
        'epc' => $d['clicks'] > 0 ? round($d['money'] / $d['clicks'], 6) : 0.0,
      ];
    }
    usort($out, static fn($a, $b) => strcmp($b['date'], $a['date']));
    return $out;
  }

  /** Аккаунтный geo-срез: убрать 0 показов, опционально EPM > порога, сортировка по показам. */
  public static function accountRows(array $rows, float $minEpm): array
  {
    $out = [];
    foreach ($rows as $r) {
      $money = (float)($r['money'] ?? 0);
      if ($money <= 0) continue;
      $epm = (int)($r['impressions'] ?? 0) > 0 ? $money / (float)$r['impressions'] * 1000 : null;
      if ($minEpm > 0 && ($epm === null || $epm <= $minEpm)) continue;
      $r['epm'] = $epm === null ? null : round($epm, 6);
      $r['suggested_bid'] = self::bidFromEpc((float)($r['epc'] ?? 0));
      $out[] = $r;
    }
    usort($out, static function ($a, $b) {
      $i = (int)($b['impressions'] ?? 0) <=> (int)($a['impressions'] ?? 0);
      return $i ?: ((float)($b['money'] ?? 0) <=> (float)($a['money'] ?? 0));
    });
    return $out;
  }

  /** Kadam bid = EPC / 2, но не ниже минимума и не выше потолка аукциона. */
  public static function bidFromEpc(float $epc, float $maxBid = 0.0215): float
  {
    return self::clamp($epc / 2, self::MIN_BID, $maxBid);
  }


  /** Ручной ввод: CPC=0 означает «не сохранять», остальные клампим и группируем. */
  public static function manualBidGroups(array $geos, float $maxBid): array
  {
    $groups = []; $skipped = [];
    foreach ($geos as $g) {
      $cc = strtoupper((string)($g['cc'] ?? ''));
      $cpc = (float)($g['cpc'] ?? 0);
      if ($cc === '' || $cpc <= 0) { $skipped[] = ['cc'=>$cc, 'reason'=>'zero_cpc']; continue; }
      $bid = self::clamp($cpc, self::MIN_BID, $maxBid);
      $groups[(string)$bid][] = $cc;
    }
    return ['groups' => $groups, 'skipped' => $skipped];
  }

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
