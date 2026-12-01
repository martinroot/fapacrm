<?php
declare(strict_types=1);

/** Validated, nullable campaign-level hard caps; absent inputs preserve stored values. */
final class BuyCampaignSettings
{
  private static function normalizeCap($value, float $minimum, float $maximum, string $name): ?float
  {
    if ($value === null || (is_string($value) && trim($value) === '')) return null;
    if (!is_numeric($value)) throw new InvalidArgumentException($name . ' must be numeric or blank');
    $number = (float)$value;
    if (!is_finite($number) || $number < $minimum || $number > $maximum) {
      throw new InvalidArgumentException($name . ' is outside the allowed range');
    }
    return round($number, 6);
  }

  /** @return array{max_loss_usd:?float,max_bid_override:?float} */
  public static function normalizeOverrides(array $input, array $existing = []): array
  {
    $out = [];
    foreach ([
      'max_loss_usd' => [0.01, 1000.0],
      'max_bid_override' => [0.000001, 10.0],
    ] as $key => [$minimum, $maximum]) {
      $value = array_key_exists($key, $input) ? $input[$key] : ($existing[$key] ?? null);
      $out[$key] = self::normalizeCap($value, $minimum, $maximum, $key);
    }
    return $out;
  }
}
