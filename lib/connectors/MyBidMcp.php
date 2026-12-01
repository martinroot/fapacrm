<?php
declare(strict_types=1);

/**
 * MyBid MCP (agent.mybid.io/mcp) — честные срезы дохода по тегам/странам.
 *
 * Старый publishers.mybid.io/.../stats отдаёт кэшированную/account-wide
 * картину: на velvetflux он показывал $0.0027, хотя реальный money по тегу
 * 461781 за тот же день = $0.1023 (проверено run_report).
 *
 * Токен НЕ лежит в коде и не передаётся в параметрах джобов — только в
 * защищённом файле var/mybid_mcp.token (www-data:www-data, 0600).
 */
final class MyBidMcp
{
  private const MCP = 'https://agent.mybid.io/mcp';
  private const TOKEN_FILE = __DIR__ . '/../../var/mybid_mcp.token';
  private const CACHE_DIR = __DIR__ . '/../../var/cache';
  private static ?string $token = null;

  public static function validPeriod(int $days): bool
  {
    return $days >= 1 && $days <= 32; // list_report_fields.max_period_days = 32
  }

  /** Count inclusive ISO dates in UTC; never divide local timestamps by 86400. */
  public static function periodDays(string $from, string $to): int
  {
    if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $from) || !preg_match('/^\d{4}-\d{2}-\d{2}$/', $to)) {
      throw new InvalidArgumentException('MyBidMcp: dates must be YYYY-MM-DD');
    }
    $utc = new DateTimeZone('UTC');
    $start = DateTimeImmutable::createFromFormat('!Y-m-d', $from, $utc);
    $end = DateTimeImmutable::createFromFormat('!Y-m-d', $to, $utc);
    if ($start === false || $end === false || $start->format('Y-m-d') !== $from || $end->format('Y-m-d') !== $to || $end < $start) {
      throw new InvalidArgumentException('MyBidMcp: invalid or reversed date range');
    }
    return (int)$start->diff($end)->format('%a') + 1;
  }

  /** money/impressions/clicks/cpc/cpm по тегу за диапазон, разрез country/date. */
  public static function reportRange(int $tagId, string $from, string $to, array $dimensions = ['country'], bool $fresh = false): array
  {
    $days = self::periodDays($from, $to);
    if (!self::validPeriod($days)) throw new RuntimeException('MyBidMcp: период вне 1..32 дней');
    $key = md5($tagId . '|' . $from . '|' . $to . '|' . implode(',', $dimensions));
    $f = self::CACHE_DIR . '/mybid_mcp_range_' . $key . '.json';
    if (!$fresh) {
      $c = self::cache_read($f, 300);
      if ($c !== null) { $c['cached'] = true; $c['fetched_at'] = gmdate(DATE_ATOM, (int)filemtime($f)); return $c; }
    }
    $args = [
      'date_from' => $from, 'date_to' => $to,
      'metrics' => ['money', 'impressions', 'clicks', 'cpc', 'cpm'],
      'filters' => ['tag_id' => [(string)$tagId]],
      'dimensions' => $dimensions, 'limit' => 300,
    ];
    $r = self::call('run_report', $args);
    $out = ['rows' => $r['rows'] ?? [], 'totals' => $r['totals'] ?? null,
            'row_count' => (int)($r['row_count'] ?? 0), 'truncated' => !empty($r['truncated']), 'cached' => false,
            'fetched_at' => gmdate(DATE_ATOM)];
    self::cache_write($f, $out);
    return $out;
  }


  /** Аккаунтный отчёт без фильтра по tag_id: дата × страна. */
  public static function accountRange(string $from, string $to, array $dimensions = ['date', 'country'], bool $fresh = false): array
  {
    $days = self::periodDays($from, $to);
    if (!self::validPeriod($days)) throw new RuntimeException('MyBidMcp: период вне 1..32 дней');
    $key = md5('account|' . $from . '|' . $to . '|' . implode(',', $dimensions));
    $f = self::CACHE_DIR . '/mybid_mcp_account_' . $key . '.json';
    if (!$fresh) {
      $c = self::cache_read($f, 300);
      if ($c !== null) { $c['cached'] = true; $c['fetched_at'] = gmdate(DATE_ATOM, (int)filemtime($f)); return $c; }
    }
    $args = [
      'date_from' => $from, 'date_to' => $to,
      'metrics' => ['money', 'impressions', 'clicks', 'cpc', 'cpm'],
      'dimensions' => $dimensions, 'limit' => 1000,
    ];
    $r = self::call('run_report', $args);
    $out = ['rows' => $r['rows'] ?? [], 'totals' => $r['totals'] ?? null,
            'row_count' => (int)($r['row_count'] ?? 0), 'truncated' => !empty($r['truncated']), 'cached' => false,
            'fetched_at' => gmdate(DATE_ATOM)];
    self::cache_write($f, $out);
    return $out;
  }

  public static function available(): bool
  {
    return is_file(self::TOKEN_FILE) && trim((string)@file_get_contents(self::TOKEN_FILE)) !== '';
  }

  private static function token(): string
  {
    if (self::$token === null) self::$token = trim((string)@file_get_contents(self::TOKEN_FILE));
    if (self::$token === '') throw new RuntimeException('MyBidMcp: нет токена');
    return self::$token;
  }

  /** @return array MCP structuredContent (или content[0].text как JSON) */
  public static function call(string $name, array $args): array
  {
    $payload = [
      'jsonrpc' => '2.0', 'id' => random_int(1, 1000000), 'method' => 'tools/call',
      'params' => ['name' => $name, 'arguments' => (object)$args],
    ];
    $ch = curl_init(self::MCP);
    curl_setopt_array($ch, [
      CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 120, CURLOPT_CONNECTTIMEOUT => 10,
      CURLOPT_HTTPHEADER => [
        'Authorization: Bearer ' . self::token(),
        'Content-Type: application/json',
        'Accept: application/json, text/event-stream',
        'User-Agent: curl/8.5.0',
      ],
      CURLOPT_POST => true,
      CURLOPT_POSTFIELDS => json_encode($payload, JSON_UNESCAPED_SLASHES),
    ]);
    $raw = curl_exec($ch);
    $code = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);
    $j = json_decode((string)$raw, true);
    if (!is_array($j)) throw new RuntimeException('MyBidMcp: HTTP ' . $code . ' ' . mb_substr((string)$raw, 0, 160));
    if (!empty($j['error'])) throw new RuntimeException('MyBidMcp: ' . mb_substr(json_encode($j['error'], JSON_UNESCAPED_UNICODE), 0, 200));
    $res = $j['result'] ?? [];
    if (!empty($res['isError'])) throw new RuntimeException('MyBidMcp: tool error: ' . mb_substr((string)($res['content'][0]['text'] ?? ''), 0, 200));
    if (isset($res['structuredContent']) && is_array($res['structuredContent'])) return $res['structuredContent'];
    $t = json_decode((string)($res['content'][0]['text'] ?? ''), true);
    return is_array($t) ? $t : [];
  }

  private static function cache_read(string $file, int $ttl): ?array
  {
    if (!is_file($file) || (time() - (int)filemtime($file)) > $ttl) return null;
    $j = json_decode((string)file_get_contents($file), true);
    return is_array($j) ? $j : null;
  }

  private static function cache_write(string $file, array $data): void
  {
    if (!is_dir(self::CACHE_DIR)) @mkdir(self::CACHE_DIR, 0770, true);
    @file_put_contents($file, json_encode($data, JSON_UNESCAPED_UNICODE), LOCK_EX);
    @chmod($file, 0660);
  }

  /** tag_name -> tag_id, обновляется раз в сутки */
  public static function tags(): array
  {
    $f = self::CACHE_DIR . '/mybid_mcp_tags.json';
    $c = self::cache_read($f, 86400);
    if ($c !== null) return $c;
    $r = self::call('list_tags', []);
    $map = [];
    foreach (($r['tags'] ?? []) as $t) {
      $name = strtolower(trim((string)($t['tag_name'] ?? '')));
      if ($name !== '' && $name !== 'all') $map[$name] = (int)$t['tag_id'];
    }
    self::cache_write($f, $map);
    return $map;
  }

  public static function tagId(string $domain): ?int
  {
    $domain = strtolower(trim($domain));
    if (preg_match('/\((\d+)\)\s*$/', $domain, $m)) return (int)$m[1];
    return self::tags()[$domain] ?? null;
  }

  /**
   * money/impressions/clicks по тегу за день.
   * dimensions: [] — одна строка-итог; ['country'] — по странам.
   */
  public static function report(int $tagId, string $date, array $dimensions = []): array
  {
    $key = md5($tagId . '|' . $date . '|' . implode(',', $dimensions));
    $f = self::CACHE_DIR . '/mybid_mcp_report_' . $key . '.json';
    $c = self::cache_read($f, 300);
    if ($c !== null) { $c['cached'] = true; $c['fetched_at'] = gmdate(DATE_ATOM, (int)filemtime($f)); return $c; }
    $args = [
      'date_from' => $date, 'date_to' => $date,
      'metrics' => ['money', 'impressions', 'clicks'],
      'filters' => ['tag_id' => [(string)$tagId]],
      'limit' => 300,
    ];
    if ($dimensions) $args['dimensions'] = $dimensions;
    $r = self::call('run_report', $args);
    $out = ['rows' => $r['rows'] ?? [], 'totals' => $r['totals'] ?? null, 'cached' => false, 'fetched_at'=>gmdate(DATE_ATOM)];
    self::cache_write($f, $out);
    return $out;
  }
}
