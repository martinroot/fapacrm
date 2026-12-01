<?php
declare(strict_types=1);
require_once __DIR__ . '/BuyDataSnapshot.php';

/** Build immutable, secret-free decisions and leakage-safe outcomes. */
final class BuyDecisionLedger
{
  public const SCHEMA_VERSION = 1;
  public const ALGORITHM_VERSION = 'buy-heuristic-v1';
  private const REQUIRED_SOURCES = ['kadam','mybid','clicks'];
  private const FEATURE_MAP = [
    'kadam_clicks'=>'kadam_clicks', 'kadam_spend'=>'kadam_spend', 'kadam_views'=>'kadam_views',
    'mybid_revenue'=>'money', 'mybid_impressions'=>'impressions', 'mybid_clicks'=>'money_clicks',
    'tracker_click_rows'=>'click_rows', 'tracker_visitors'=>'visitors', 'js_unique'=>'js_unique',
    'watch10_unique'=>'watch10_unique', 'page_views'=>'page_views', 'views_user'=>'views_user',
    'ads_per_user'=>'ads_per_user', 'direct_revenue'=>'direct_revenue',
  ];

  public static function buildDecision(array $snapshot, array $row, string $algorithmVersion = self::ALGORITHM_VERSION): array
  {
    if (!preg_match('/^[A-Za-z0-9][A-Za-z0-9_.-]{0,63}$/', $algorithmVersion)) {
      throw new InvalidArgumentException('invalid algorithm version');
    }
    $snapshotId = (string)($snapshot['snapshot_id'] ?? '');
    if (!preg_match('/^[a-f0-9]{64}$/', $snapshotId)) throw new InvalidArgumentException('valid snapshot_id required');
    $scope = $snapshot['scope'] ?? null;
    $window = $snapshot['window'] ?? null;
    $sources = $snapshot['sources'] ?? null;
    if (!is_array($scope) || ($scope['type'] ?? '') !== 'campaign' || !is_array($window) || !is_array($sources)) {
      throw new InvalidArgumentException('campaign snapshot required');
    }
    $cc = strtoupper(trim((string)($row['cc'] ?? '')));
    if (!preg_match('/^[A-Z]{2}$/', $cc)) throw new InvalidArgumentException('ISO country required for decision');
    $scope['country_cc'] = $cc;

    $reason = null;
    foreach (self::REQUIRED_SOURCES as $name) {
      $source = $sources[$name] ?? null;
      if (!is_array($source)) { $reason = 'source_' . $name . '_missing'; break; }
      $status = (string)($source['status'] ?? 'unknown');
      if ($status !== 'ok') { $reason = 'source_' . $name . '_' . $status; break; }
      if (!isset($source['coverage']) || (float)$source['coverage'] < 1.0) { $reason = 'source_' . $name . '_incomplete'; break; }
    }
    $suggested = self::nullableNumber($row['suggested_bid'] ?? null);
    if ($reason === null && (($row['recommendation_status'] ?? '') !== 'shadow_candidate' || $suggested === null || $suggested <= 0)) {
      $reason = self::reasonCode((string)($row['hold_reason'] ?? 'insufficient_data'));
    }

    $features = [];
    foreach (self::FEATURE_MAP as $key=>$rowKey) $features[$key] = self::nullableNumber($row[$rowKey] ?? null);
    $validated = BuyDataSnapshot::build($scope, $window, $sources, $features);
    $decision = $reason === null ? 'shadow_candidate' : 'hold';
    $decisionData = [
      'schema_version'=>self::SCHEMA_VERSION,
      'algorithm_version'=>$algorithmVersion,
      'snapshot_id'=>$snapshotId,
      'scope'=>$validated['scope'],
      'window'=>$validated['window'],
      'sources'=>$validated['sources'],
      'features'=>$validated['metrics'],
      'decision'=>$decision,
      'recommended_bid'=>$decision === 'shadow_candidate' ? $suggested : null,
      'reason_code'=>$decision === 'shadow_candidate' ? 'heuristic_unvalidated' : $reason,
      'confidence'=>null,
      'applied_state'=>'not_applied',
      'decided_at'=>gmdate(DATE_ATOM),
    ];
    $decisionData['idempotency_key'] = self::decisionKey($decisionData);
    return $decisionData;
  }

  public static function decisionKey(array $decision): string
  {
    $identity = [
      'schema_version'=>(int)($decision['schema_version'] ?? 0),
      'algorithm_version'=>(string)($decision['algorithm_version'] ?? ''),
      'snapshot_id'=>(string)($decision['snapshot_id'] ?? ''),
      'scope'=>$decision['scope'] ?? [], 'window'=>$decision['window'] ?? [],
    ];
    self::sortRecursive($identity);
    return hash('sha256', json_encode($identity, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR));
  }

  public static function buildOutcome(array $decision, array $window, array $sources, array $metrics): array
  {
    $decisionWindow = $decision['window'] ?? null;
    $scope = $decision['scope'] ?? null;
    $decisionKey = (string)($decision['idempotency_key'] ?? '');
    if (!is_array($decisionWindow) || !is_array($scope) || !preg_match('/^[a-f0-9]{64}$/', $decisionKey)) {
      throw new InvalidArgumentException('valid decision required');
    }
    if (($window['from'] ?? '') < ($decisionWindow['to_exclusive'] ?? '')) {
      throw new InvalidArgumentException('outcome window must start after decision window');
    }
    if (($window['timezone'] ?? '') !== ($decisionWindow['timezone'] ?? '')) {
      throw new InvalidArgumentException('outcome timezone must match decision timezone');
    }
    $validated = BuyDataSnapshot::build($scope, $window, $sources, $metrics);
    unset($validated['metrics']['profit'], $validated['metrics']['roi_pct']);
    $complete = true;
    foreach (self::REQUIRED_SOURCES as $name) {
      $source = $validated['sources'][$name] ?? null;
      if (!is_array($source) || $source['status'] !== 'ok' || $source['coverage'] !== 1.0) { $complete=false; break; }
    }
    foreach (['spend','revenue'] as $key) {
      if (!isset($validated['metrics'][$key]) || !is_numeric($validated['metrics'][$key])) $complete=false;
    }
    $outcomeMetrics = $validated['metrics'];
    if ($complete) {
      $spend = (float)$outcomeMetrics['spend']; $revenue = (float)$outcomeMetrics['revenue'];
      $outcomeMetrics['profit'] = round($revenue - $spend, 6);
      $outcomeMetrics['roi_pct'] = $spend > 0 ? round(($revenue - $spend) / $spend * 100, 4) : null;
    }
    return [
      'decision_key'=>$decisionKey, 'scope'=>$validated['scope'],
      'status'=>$complete ? 'complete' : 'unknown',
      'window'=>$validated['window'], 'sources'=>$validated['sources'],
      'metrics'=>$outcomeMetrics, 'recorded_at'=>gmdate(DATE_ATOM),
    ];
  }

  /** Idempotently persist an immutable decision; does not contact ad providers. */
  public static function storeDecision(object $db, array $decision)
  {
    if (!preg_match('/^[a-f0-9]{64}$/', (string)($decision['snapshot_id'] ?? ''))
        || !in_array($decision['decision'] ?? '', ['hold','shadow_candidate'], true)
        || ($decision['applied_state'] ?? '') !== 'not_applied') {
      throw new InvalidArgumentException('invalid shadow decision envelope');
    }
    $scope = $decision['scope'] ?? [];
    $window = $decision['window'] ?? [];
    $validated = BuyDataSnapshot::build($scope, $window, $decision['sources'] ?? [], $decision['features'] ?? []);
    $normalized = $decision;
    $normalized['scope'] = $validated['scope']; $normalized['window'] = $validated['window'];
    if (self::decisionKey($normalized) !== ($decision['idempotency_key'] ?? '')) {
      throw new InvalidArgumentException('decision idempotency key does not match payload');
    }
    if (!preg_match('/^[a-z0-9_]{1,64}$/', (string)($decision['reason_code'] ?? ''))) {
      throw new InvalidArgumentException('invalid decision reason code');
    }
    $params = [
      (string)$decision['idempotency_key'], (int)$decision['schema_version'], (string)$decision['algorithm_version'],
      (string)$decision['snapshot_id'], (string)$validated['scope']['type'], $validated['scope']['domain_id'] ?? null,
      $validated['scope']['campaign_id'] ?? null, $validated['scope']['country_cc'] ?? null,
      (string)$validated['window']['from'], (string)$validated['window']['to_exclusive'], (string)$validated['window']['timezone'],
      json_encode($validated['sources'], JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR),
      json_encode($validated['metrics'], JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR),
      (string)$decision['decision'], $decision['recommended_bid'], (string)$decision['reason_code'],
      $decision['confidence'], (string)$decision['applied_state'],
      gmdate('Y-m-d H:i:s', strtotime((string)$decision['decided_at'])),
    ];
    $types = '';
    foreach ($params as $value) $types .= is_int($value) ? 'i' : (is_float($value) ? 'd' : 's');
    $st = $db->prepare('INSERT INTO crm_buy_decision_ledger '
      . '(idempotency_key,schema_version,algorithm_version,snapshot_id,scope_type,domain_id,campaign_id,country_cc,'
      . 'window_from,window_to_exclusive,timezone,sources_json,features_json,decision,recommended_bid,reason_code,'
      . 'confidence,applied_state,decided_at) VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?) '
      . 'ON DUPLICATE KEY UPDATE decision_id=LAST_INSERT_ID(decision_id)');
    if (!$st) return false;
    $st->bind_param($types, ...$params);
    $ok = (bool)$st->execute();
    $id = (int)($db->insert_id ?? 0);
    $st->close();
    return $ok && $id > 0 ? $id : false;
  }

  /** Persist one immutable outcome only when its database decision binding and source-derived status match. */
  public static function storeOutcome(object $db, int $decisionId, array $decision, array $outcome): bool
  {
    $decisionKey = (string)($decision['idempotency_key'] ?? '');
    if ($decisionId <= 0 || !preg_match('/^[a-f0-9]{64}$/', $decisionKey)
        || ($outcome['decision_key'] ?? '') !== $decisionKey
        || self::decisionKey($decision) !== $decisionKey) {
      throw new InvalidArgumentException('invalid outcome-to-decision binding');
    }

    $window = $outcome['window'] ?? [];
    $sources = $outcome['sources'] ?? [];
    $metrics = $outcome['metrics'] ?? [];
    $expected = self::buildOutcome($decision, $window, $sources, $metrics);
    if (($outcome['status'] ?? '') !== $expected['status']) {
      throw new InvalidArgumentException('outcome status does not match source completeness');
    }
    if (isset($outcome['scope']) && $outcome['scope'] !== $expected['scope']) {
      throw new InvalidArgumentException('outcome scope does not match decision scope');
    }
    if (isset($outcome['window']) && $outcome['window'] !== $expected['window']) {
      throw new InvalidArgumentException('outcome window does not match normalized window');
    }

    $lookup = $db->prepare('SELECT idempotency_key FROM crm_buy_decision_ledger WHERE decision_id=? LIMIT 1');
    if (!$lookup) return false;
    $lookup->bind_param('i', $decisionId);
    $lookupOk = (bool)$lookup->execute();
    $result = $lookupOk && method_exists($lookup, 'get_result') ? $lookup->get_result() : false;
    $stored = $result ? $result->fetch_assoc() : null;
    $lookup->close();
    if (!$stored || !hash_equals($decisionKey, (string)($stored['idempotency_key'] ?? ''))) {
      throw new InvalidArgumentException('decision id does not match stored idempotency key');
    }

    $params = [
      $decisionId, (string)$expected['status'], (string)$expected['window']['from'], (string)$expected['window']['to_exclusive'],
      (string)$expected['window']['timezone'], json_encode($expected['sources'], JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR),
      json_encode($expected['metrics'], JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR),
    ];
    $types = '';
    foreach ($params as $value) $types .= is_int($value) ? 'i' : 's';
    $st = $db->prepare('INSERT IGNORE INTO crm_buy_outcome_ledger '
      . '(decision_id,status,observed_from,observed_to_exclusive,timezone,sources_json,metrics_json) '
      . 'VALUES (?,?,?,?,?,?,?)');
    if (!$st) return false;
    $st->bind_param($types, ...$params);
    $ok = (bool)$st->execute();
    $st->close();
    return $ok;
  }

  private static function nullableNumber($value): ?float
  {
    if ($value === null || $value === '') return null;
    if (!is_numeric($value) || !is_finite((float)$value)) return null;
    return (float)$value;
  }

  private static function reasonCode(string $reason): string
  {
    $reason = strtolower(trim($reason));
    return preg_match('/^[a-z0-9_]{1,64}$/', $reason) ? $reason : 'insufficient_data';
  }

  private static function sortRecursive(array &$value): void
  {
    foreach ($value as &$item) if (is_array($item)) self::sortRecursive($item);
    unset($item);
    if (!array_is_list($value)) ksort($value, SORT_STRING);
  }
}
