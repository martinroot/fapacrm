<?php
declare(strict_types=1);
/** Minimal MyBid MCP reader for the site admin; token stays in a protected file. */
final class MyBidMcpSite
{
  private const MCP = 'https://agent.mybid.io/mcp';
  private const TOKEN_FILE = '/var/www/pornfluxx.ru/fapacrm/var/mybid_mcp.token';
  private const CACHE_DIR = '/var/www/babeporntube.ru/site-tools/cache';
  private static ?string $token = null;

  public static function available(): bool
  {
    return is_file(self::TOKEN_FILE) && trim((string)@file_get_contents(self::TOKEN_FILE)) !== '';
  }

  private static function token(): string
  {
    if (self::$token === null) self::$token = trim((string)@file_get_contents(self::TOKEN_FILE));
    if (self::$token === '') throw new RuntimeException('MyBid MCP token unavailable');
    return self::$token;
  }

  private static function days(string $from, string $to): int
  {
    $re = '/^\d{4}-\d{2}-\d{2}$/';
    if (!preg_match($re, $from) || !preg_match($re, $to)) throw new InvalidArgumentException('bad MyBid date');
    $a = DateTimeImmutable::createFromFormat('!Y-m-d', $from, new DateTimeZone('UTC'));
    $b = DateTimeImmutable::createFromFormat('!Y-m-d', $to, new DateTimeZone('UTC'));
    if ($a === false || $b === false) throw new InvalidArgumentException('bad MyBid date');
    if ($b < $a) throw new InvalidArgumentException('reversed MyBid range');
    $n = (int)$a->diff($b)->format('%a') + 1;
    if ($n < 1 || $n > 32) throw new RuntimeException('MyBid range must be 1..32 days');
    return $n;
  }

  private static function request(string $tool, array $arguments): array
  {
    $payload = [
      'jsonrpc' => '2.0', 'id' => random_int(1, 1000000), 'method' => 'tools/call',
      'params' => ['name' => $tool, 'arguments' => (object)$arguments],
    ];
    $ch = curl_init(self::MCP);
    curl_setopt_array($ch, [
      CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 120, CURLOPT_CONNECTTIMEOUT => 10,
      CURLOPT_HTTPHEADER => ['Authorization: Bearer ' . self::token(), 'Content-Type: application/json', 'Accept: application/json, text/event-stream'],
      CURLOPT_POST => true, CURLOPT_POSTFIELDS => json_encode($payload, JSON_UNESCAPED_SLASHES),
    ]);
    $raw = curl_exec($ch);
    $http = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);
    if ($raw === false || $http < 200 || $http >= 300) throw new RuntimeException('MyBid MCP HTTP ' . $http);
    $j = json_decode((string)$raw, true);
    $res = $j['result']['structuredContent'] ?? $j['structuredContent'] ?? [];
    if (!is_array($res) && isset($j['result']['content'][0]['text'])) {
      $res = json_decode((string)$j['result']['content'][0]['text'], true);
    }
    if (!is_array($res)) throw new RuntimeException('MyBid MCP bad payload');
    return $res;
  }

  public static function tags(bool $fresh = false): array
  {
    $file = self::CACHE_DIR . '/mybid_site_tags.json';
    if (!$fresh && is_file($file) && time() - (int)filemtime($file) < 300) {
      $c = json_decode((string)file_get_contents($file), true);
      if (is_array($c)) { $c['cached'] = true; return $c; }
    }
    $res = self::request('list_tags', []);
    $tags = is_array($res['tags'] ?? null) ? $res['tags'] : [];
    $out = ['tags' => $tags, 'count' => (int)($res['count'] ?? count($tags)),
            'cached' => false, 'fetched_at' => gmdate(DATE_ATOM)];
    if (!is_dir(self::CACHE_DIR)) @mkdir(self::CACHE_DIR, 0770, true);
    @file_put_contents($file, json_encode($out, JSON_UNESCAPED_UNICODE), LOCK_EX);
    @chmod($file, 0660);
    return $out;
  }

  public static function range(int $tagId, string $from, string $to, array $dims = ['country'], bool $fresh = false): array
  {
    self::days($from, $to);
    $key = md5($tagId . '|' . $from . '|' . $to . '|' . implode(',', $dims));
    $file = self::CACHE_DIR . '/mybid_site_' . $key . '.json';
    if (!$fresh && is_file($file) && time() - (int)filemtime($file) < 300) {
      $c = json_decode((string)file_get_contents($file), true);
      if (is_array($c)) { $c['cached'] = true; $c['fetched_at'] = gmdate(DATE_ATOM, (int)filemtime($file)); return $c; }
    }
    $res = self::request('run_report', [
      'date_from' => $from, 'date_to' => $to,
      'metrics' => ['money', 'impressions', 'clicks', 'ctr', 'cpm', 'cpc'],
      'filters' => ['tag_id' => [(string)$tagId]],
      'dimensions' => $dims, 'limit' => 300,
    ]);
    $out = ['rows' => $res['rows'] ?? [], 'totals' => $res['totals'] ?? null,
            'row_count' => (int)($res['row_count'] ?? 0), 'truncated' => !empty($res['truncated']),
            'cached' => false, 'fetched_at' => gmdate(DATE_ATOM)];
    if (!is_dir(self::CACHE_DIR)) @mkdir(self::CACHE_DIR, 0770, true);
    @file_put_contents($file, json_encode($out, JSON_UNESCAPED_UNICODE), LOCK_EX);
    @chmod($file, 0660);
    return $out;
  }
}
