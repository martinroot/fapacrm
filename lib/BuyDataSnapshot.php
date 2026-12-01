<?php
declare(strict_types=1);

/** Pure, secret-free envelope shared by buy UI and shadow decisions. */
final class BuyDataSnapshot
{
  private const STATUSES = ['ok', 'partial', 'stale', 'missing', 'error', 'unknown'];

  /** Resolve exact registry ownership before building a campaign-scoped request. */
  public static function resolveCampaignScope(int $domainId, int $campaignId, array $registry): array
  {
    $rows = [];
    foreach ($registry as $row) {
      if (!is_array($row)) continue;
      $did = filter_var($row['domain_id'] ?? null, FILTER_VALIDATE_INT);
      $cid = filter_var($row['campaign_id'] ?? null, FILTER_VALIDATE_INT);
      if ($did === false || $did <= 0 || $cid === false || $cid <= 0) continue;
      $rows[$did . '|' . $cid] = ['domain_id' => $did, 'campaign_id' => $cid];
    }
    $rows = array_values($rows);

    if ($campaignId > 0) {
      foreach ($rows as $row) {
        if ($row['campaign_id'] !== $campaignId) continue;
        if ($domainId > 0 && $row['domain_id'] !== $domainId) {
          throw new InvalidArgumentException('campaign does not belong to requested domain');
        }
        return ['type' => 'campaign', 'domain_id' => $row['domain_id'], 'campaign_id' => $row['campaign_id']];
      }
      throw new InvalidArgumentException('campaign not in enabled registry');
    }

    if ($domainId > 0) {
      $matches = array_values(array_filter($rows, static fn($row) => $row['domain_id'] === $domainId));
      if (count($matches) !== 1) {
        throw new InvalidArgumentException($matches ? 'domain has multiple enabled campaigns; campaign_id required' : 'domain has no enabled campaign');
      }
      return ['type' => 'campaign', 'domain_id' => $matches[0]['domain_id'], 'campaign_id' => $matches[0]['campaign_id']];
    }

    throw new InvalidArgumentException('domain_id or campaign_id required');
  }

  /** @return array<string,mixed> */
  public static function build(array $scope, array $window, array $sources, array $metrics): array
  {
    $scope = self::normalizeScope($scope);
    $window = self::normalizeWindow($window);
    $sources = self::normalizeSources($sources);
    $metrics = self::normalizeMetrics($metrics);

    $identity = [
      'schema_version' => 1,
      'scope' => $scope,
      'window' => $window,
      'sources' => $sources,
      'metrics' => $metrics,
    ];
    self::sortRecursive($identity);
    $json = json_encode($identity, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);

    return $identity + [
      'snapshot_id' => hash('sha256', $json),
      'generated_at' => gmdate(DATE_ATOM),
    ];
  }

  private static function normalizeScope(array $scope): array
  {
    $type = strtolower(trim((string)($scope['type'] ?? '')));
    if (!in_array($type, ['dashboard', 'account', 'domain', 'campaign', 'publisher'], true)) {
      throw new InvalidArgumentException('invalid snapshot scope type');
    }
    $out = ['type' => $type];
    foreach (['domain_id', 'campaign_id'] as $key) {
      if (!array_key_exists($key, $scope) || $scope[$key] === null || $scope[$key] === '') continue;
      $value = filter_var($scope[$key], FILTER_VALIDATE_INT);
      if ($value === false || $value <= 0) throw new InvalidArgumentException('invalid scope ' . $key);
      $out[$key] = $value;
    }
    if (in_array($type, ['domain', 'publisher'], true) && !isset($out['domain_id'])) {
      throw new InvalidArgumentException('domain_id required for ' . $type . ' scope');
    }
    if (in_array($type, ['campaign', 'publisher'], true) && !isset($out['campaign_id'])) {
      throw new InvalidArgumentException('campaign_id required for ' . $type . ' scope');
    }
    if (isset($scope['country_cc'])) {
      $cc = strtoupper(trim((string)$scope['country_cc']));
      if (!preg_match('/^[A-Z]{2}$/', $cc)) throw new InvalidArgumentException('invalid country_cc');
      $out['country_cc'] = $cc;
    }
    if (isset($scope['publisher_id'])) {
      $publisher = trim((string)$scope['publisher_id']);
      if (!preg_match('/^\d{1,64}$/', $publisher)) throw new InvalidArgumentException('invalid publisher_id');
      $out['publisher_id'] = $publisher;
    }
    return $out;
  }

  private static function normalizeWindow(array $window): array
  {
    $from = trim((string)($window['from'] ?? ''));
    $to = trim((string)($window['to_exclusive'] ?? ''));
    $tz = trim((string)($window['timezone'] ?? ''));
    if (!self::validDate($from) || !self::validDate($to) || $from >= $to) {
      throw new InvalidArgumentException('invalid snapshot window');
    }
    if (!self::validTimezone($tz)) throw new InvalidArgumentException('explicit valid timezone required');
    return ['from' => $from, 'to_exclusive' => $to, 'timezone' => $tz];
  }

  private static function validDate(string $date): bool
  {
    if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $date)) return false;
    $parsed = DateTimeImmutable::createFromFormat('!Y-m-d', $date, new DateTimeZone('UTC'));
    return $parsed !== false && $parsed->format('Y-m-d') === $date;
  }

  /** Build a half-open business window from an inclusive UI date range. */
  public static function windowForDates(string $fromDate, string $toInclusive, string $timezone = 'UTC+03:00'): array
  {
    $fromDate = trim($fromDate); $toInclusive = trim($toInclusive);
    if (!self::validDate($fromDate) || !self::validDate($toInclusive) || !self::validTimezone($timezone)) {
      throw new InvalidArgumentException('dates must be valid ISO dates and timezone explicit');
    }
    $zone = self::timezoneObject($timezone);
    $from = new DateTimeImmutable($fromDate . ' 00:00:00', $zone);
    $last = new DateTimeImmutable($toInclusive . ' 00:00:00', $zone);
    if ($last < $from) throw new InvalidArgumentException('date range is reversed');
    $days = (int)$from->diff($last)->format('%a') + 1;
    if ($days > 32) throw new InvalidArgumentException('date range must be at most 32 days');
    return ['from'=>$fromDate,'to_exclusive'=>$last->add(new DateInterval('P1D'))->format('Y-m-d'),'timezone'=>$timezone];
  }

  /** Resolve an explicit inclusive UI range or use a relative day-window fallback. */
  public static function requestedWindow(string $from, string $to, int $fallbackDays, string $timezone = 'UTC+03:00', ?DateTimeImmutable $asOf = null): array
  {
    $from = trim($from); $to = trim($to);
    if ($from !== '' || $to !== '') {
      if ($from === '' || $to === '') throw new InvalidArgumentException('both from and to dates are required');
      return self::windowForDates($from, $to, $timezone);
    }
    return self::windowForDays($fallbackDays, $timezone, $asOf);
  }

  public static function windowForDays(int $days, string $timezone = 'UTC+03:00', ?DateTimeImmutable $asOf = null): array
  {
    if ($days < 1 || $days > 32 || !self::validTimezone($timezone)) {
      throw new InvalidArgumentException('days must be 1..32 and timezone must be explicit');
    }
    $zone = self::timezoneObject($timezone);
    $now = ($asOf ?? new DateTimeImmutable('now', $zone))->setTimezone($zone);
    $today = $now->setTime(0, 0, 0);
    $from = $today->sub(new DateInterval('P' . ($days - 1) . 'D'));
    $to = $today->add(new DateInterval('P1D'));
    return ['from'=>$from->format('Y-m-d'), 'to_exclusive'=>$to->format('Y-m-d'), 'timezone'=>$timezone];
  }

  public static function timezoneOffsetHours(string $timezone, ?DateTimeImmutable $at = null): int
  {
    $zone = self::timezoneObject($timezone);
    $instant = ($at ?? new DateTimeImmutable('now', $zone))->setTimezone($zone);
    $offset = $instant->getOffset();
    if ($offset % 3600 !== 0) throw new InvalidArgumentException('provider timezone must use a whole-hour offset');
    return intdiv($offset, 3600);
  }

  /** Epoch bounds let MySQL compare TIMESTAMP rows independent of DB session timezone. */
  public static function epochWindow(array $window): array
  {
    $window = self::normalizeWindow($window);
    $zone = self::timezoneObject($window['timezone']);
    $from = new DateTimeImmutable($window['from'] . ' 00:00:00', $zone);
    $to = new DateTimeImmutable($window['to_exclusive'] . ' 00:00:00', $zone);
    return ['from'=>$from->getTimestamp(), 'to_exclusive'=>$to->getTimestamp()];
  }

  /** Convert internal half-open date range to APIs that require inclusive dateTo. */
  public static function providerInclusiveEnd(array $window): string
  {
    $to = trim((string)($window['to_exclusive'] ?? ''));
    if (!self::validDate($to)) throw new InvalidArgumentException('invalid to_exclusive date');
    return (new DateTimeImmutable($to . ' 00:00:00', new DateTimeZone('UTC')))
      ->sub(new DateInterval('P1D'))->format('Y-m-d');
  }

  private static function timezoneObject(string $timezone): DateTimeZone
  {
    $candidate = preg_replace('/^UTC(?=[+-])/', '', $timezone);
    return new DateTimeZone((string)$candidate);
  }

  private static function validTimezone(string $timezone): bool
  {
    if ($timezone === '') return false;
    try { self::timezoneObject($timezone); return true; }
    catch (Throwable $e) { return false; }
  }

  private static function normalizeSources(array $sources): array
  {
    $out = [];
    foreach ($sources as $name => $source) {
      $name = (string)$name;
      if (!preg_match('/^[a-z][a-z0-9_]{0,63}$/', $name) || !is_array($source)) {
        throw new InvalidArgumentException('invalid snapshot source');
      }
      $status = strtolower(trim((string)($source['status'] ?? 'unknown')));
      if (!in_array($status, self::STATUSES, true)) throw new InvalidArgumentException('invalid source status');
      $fetchedAt = $source['fetched_at'] ?? null;
      if ($fetchedAt !== null && (!is_string($fetchedAt) || strlen($fetchedAt) > 64)) {
        throw new InvalidArgumentException('invalid source fetched_at');
      }
      $coverage = $source['coverage'] ?? null;
      if ($coverage !== null) {
        if (!is_numeric($coverage) || (float)$coverage < 0 || (float)$coverage > 1) {
          throw new InvalidArgumentException('source coverage must be between 0 and 1');
        }
        $coverage = (float)$coverage;
      }
      $out[$name] = ['status' => $status, 'fetched_at' => $fetchedAt, 'coverage' => $coverage];
      if (isset($source['error_code'])) {
        $errorCode = strtoupper(trim((string)$source['error_code']));
        if (!preg_match('/^[A-Z0-9_]{1,64}$/', $errorCode)) throw new InvalidArgumentException('invalid source error_code');
        $out[$name]['error_code'] = $errorCode;
      }
    }
    ksort($out, SORT_STRING);
    return $out;
  }

  private static function normalizeMetrics(array $metrics): array
  {
    $out = [];
    foreach ($metrics as $key => $value) {
      $key = (string)$key;
      if (!preg_match('/^[a-z][a-z0-9_]{0,63}$/', $key)) throw new InvalidArgumentException('invalid metric key');
      self::assertSafeMetricKey($key);
      $out[$key] = self::normalizeMetricValue($value);
    }
    ksort($out, SORT_STRING);
    return $out;
  }

  private static function assertSafeMetricKey(string $key): void
  {
    if (preg_match('/(^|_)(click_id|ip|ip_address|user_agent|ua|token|bearer|authorization|cookie|password|secret|raw)(_|$)/i', $key)) {
      throw new InvalidArgumentException('raw identifier/secret field is not allowed in snapshot metrics');
    }
  }

  private static function normalizeMetricValue($value)
  {
    if ($value === null || is_bool($value) || is_int($value) || is_float($value)) return $value;
    if (is_string($value)) {
      if (strlen($value) > 256) throw new InvalidArgumentException('metric text too long');
      return $value;
    }
    if (is_array($value)) {
      $out = [];
      foreach ($value as $key => $item) {
        $nestedKey = (string)$key;
        if (!is_int($key) && !preg_match('/^[a-z][a-z0-9_]{0,63}$/', $nestedKey)) {
          throw new InvalidArgumentException('invalid nested metric key');
        }
        if (!is_int($key)) self::assertSafeMetricKey($nestedKey);
        $out[$key] = self::normalizeMetricValue($item);
      }
      return $out;
    }
    throw new InvalidArgumentException('unsupported metric value');
  }

  private static function sortRecursive(array &$value): void
  {
    foreach ($value as &$item) if (is_array($item)) self::sortRecursive($item);
    unset($item);
    if (!array_is_list($value)) ksort($value, SORT_STRING);
  }
}
