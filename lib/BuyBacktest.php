<?php
declare(strict_types=1);

/** Chronological evaluation of applied decisions only; shadow rows are not counterfactual outcomes. */
final class BuyBacktest
{
  public static function walkForward(array $samples): array
  {
    usort($samples, static function ($a,$b) {
      return strcmp((string)($a['decision']['window']['from'] ?? ''), (string)($b['decision']['window']['from'] ?? ''));
    });
    $stats = ['samples_seen'=>count($samples),'complete_outcomes'=>0,'hold_decisions'=>0,
              'counterfactual_unavailable'=>0,'leakage_rejected'=>0,'incomplete_outcomes'=>0,
              'spend'=>0.0,'revenue'=>0.0,'profit'=>0.0,'roi_pct'=>null];
    foreach ($samples as $sample) {
      $decision = $sample['decision'] ?? null;
      $outcome = $sample['outcome'] ?? null;
      if (!is_array($decision)) { $stats['incomplete_outcomes']++; continue; }
      if (($decision['decision'] ?? '') === 'hold') { $stats['hold_decisions']++; continue; }
      if (($decision['applied_state'] ?? '') !== 'applied') { $stats['counterfactual_unavailable']++; continue; }
      if (!is_array($outcome) || ($outcome['status'] ?? '') !== 'complete') { $stats['incomplete_outcomes']++; continue; }
      $decisionWindow = $decision['window'] ?? []; $outcomeWindow = $outcome['window'] ?? [];
      if (!is_array($decisionWindow) || !is_array($outcomeWindow)
          || !self::validDate((string)($decisionWindow['from'] ?? ''))
          || !self::validDate((string)($decisionWindow['to_exclusive'] ?? ''))
          || !self::validDate((string)($outcomeWindow['from'] ?? ''))
          || !self::validDate((string)($outcomeWindow['to_exclusive'] ?? ''))
          || (string)$decisionWindow['from'] >= (string)$decisionWindow['to_exclusive']
          || (string)$outcomeWindow['from'] >= (string)$outcomeWindow['to_exclusive']
          || (string)$outcomeWindow['from'] < (string)$decisionWindow['to_exclusive']
          || ($outcomeWindow['timezone'] ?? '') !== ($decisionWindow['timezone'] ?? '')
          || ($outcome['scope'] ?? null) != ($decision['scope'] ?? null)
          || (string)($outcome['decision_key'] ?? '') !== (string)($decision['idempotency_key'] ?? '')) {
        $stats['leakage_rejected']++;
        continue;
      }
      if (!self::sourcesComplete($outcome['sources'] ?? null)) {
        $stats['incomplete_outcomes']++;
        continue;
      }
      $metrics = $outcome['metrics'] ?? [];
      if (!isset($metrics['spend'],$metrics['revenue']) || !is_numeric($metrics['spend']) || !is_numeric($metrics['revenue'])) {
        $stats['incomplete_outcomes']++;
        continue;
      }
      $spend = (float)$metrics['spend']; $revenue = (float)$metrics['revenue'];
      $stats['complete_outcomes']++;
      $stats['spend'] += $spend; $stats['revenue'] += $revenue;
      $stats['profit'] += $revenue - $spend;
    }
    if ($stats['complete_outcomes'] > 0) {
      $stats['spend'] = round($stats['spend'], 6);
      $stats['revenue'] = round($stats['revenue'], 6);
      $stats['profit'] = round($stats['profit'], 6);
      $stats['roi_pct'] = $stats['spend'] > 0 ? round($stats['profit'] / $stats['spend'] * 100, 4) : null;
      $stats['status'] = 'evaluated';
    } else {
      $stats['spend'] = $stats['revenue'] = $stats['profit'] = null;
      $stats['status'] = 'insufficient_data';
    }
    $stats['mode'] = 'walk_forward_validation';
    return $stats;
  }

  private static function sourcesComplete($sources): bool
  {
    if (!is_array($sources)) return false;
    foreach (['kadam', 'mybid', 'clicks'] as $name) {
      $source = $sources[$name] ?? null;
      if (!is_array($source)
          || ($source['status'] ?? '') !== 'ok'
          || !isset($source['coverage'])
          || !is_numeric($source['coverage'])
          || (float)$source['coverage'] < 1.0
          || !is_string($source['fetched_at'] ?? null)
          || trim((string)$source['fetched_at']) === '') return false;
    }
    return true;
  }

  private static function validDate(string $date): bool
  {
    if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $date)) return false;
    $d = DateTimeImmutable::createFromFormat('!Y-m-d', $date, new DateTimeZone('UTC'));
    return $d !== false && $d->format('Y-m-d') === $date;
  }
}
