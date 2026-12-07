<?php
declare(strict_types=1);
/** MyBid REST reader using the same admin credentials/source as dashboard.php. */
function mybid_rest_revenue_by_date(array $cfg, string $from, string $to): array
{
  $token = trim((string)($cfg['token'] ?? ''));
  $base = trim((string)($cfg['base_url'] ?? ''));
  if ($token === '' || $base === '') return [];

  $out = [];
  $limit = 1000;
  for ($offset = 0, $iter = 0; $iter < 50; $iter++, $offset += $limit) {
    $params = [
      'token' => $token,
      'date1' => $from,
      'date2' => $to,
      'fields' => 'date,country,impressions,clicks,money',
      'orderBy' => '-money',
      'limit' => $limit,
      'offset' => $offset,
    ];
    $url = rtrim($base, '/') . '?' . http_build_query($params, '', '&');
    $ch = curl_init($url);
    curl_setopt_array($ch, [
      CURLOPT_RETURNTRANSFER => true,
      CURLOPT_TIMEOUT => 15,
      CURLOPT_CONNECTTIMEOUT => 5,
      CURLOPT_HTTPHEADER => ['Accept: application/json'],
    ]);
    $raw = curl_exec($ch);
    $http = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);
    if ($raw === false || $http < 200 || $http >= 300) return $out;
    $j = json_decode((string)$raw, true);
    if (!is_array($j)) return $out;
    $rows = is_array($j['data'] ?? null) ? $j['data'] : (is_array($j) ? $j : []);
    $count = 0;
    foreach ($rows as $r) {
      if (!is_array($r)) continue;
      $count++;
      $day = (string)($r['date'] ?? '');
      if ($day === '') continue;
      $out[$day] = ($out[$day] ?? 0.0) + (float)($r['money'] ?? 0);
    }
    if ($count < $limit) break;
  }
  ksort($out);
  return $out;
}
