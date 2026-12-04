<?php
declare(strict_types=1);
/** Shared Kadam payload: one OFF op for all countries + one SET op per active country. */
function kbp_payload(int $campaignId, array $allRids, array $active): array
{
  $all = [];
  foreach ($allRids as $rid) $all[(int)$rid] = (int)$rid;
  foreach (array_keys($active) as $rid) unset($all[(int)$rid]);

  $off = [];
  foreach ($all as $rid) { $off[] = 130; $off[] = $rid; }
  $bids = [['pathIds'=>$off, 'action'=>'off']];
  foreach ($active as $rid => $v) {
    $bids[] = [
      'pathIds' => [130, (int)$rid],
      'action'  => 'set',
      'mode'    => 'fixed',
      'bid'     => number_format((float)($v['bid'] ?? 0), 8, '.', ''),
    ];
  }
  return ['campaignIds'=>[$campaignId], 'bids'=>$bids];
}

/** Effective today status from operator mode, Kadam activation and click limit. */
function b2_geo_state(string $mode, bool $active, int $clicks, ?float $limit): string
{
  $mode = strtoupper(trim($mode));
  if (!in_array($mode, ['OFF','LIMIT','ON'], true)) $mode = 'OFF';
  if ($mode === 'OFF' || !$active) return 'OFF';
  if ($mode === 'LIMIT' && $limit !== null && $limit > 0 && $clicks >= $limit) return 'OFF';
  return 'ON';
}

/** Country is active in Kadam when it has a non-disabled extended bid. */
function b2_extended_active(array $entries, int $campaignId): array
{
  $active = [];
  foreach ((array)(($entries[$campaignId] ?? [])) as $e) {
    if (!is_array($e) || ($e['state'] ?? '') === 'disabled') continue;
    $p = (array)($e['pathIds'] ?? []);
    for ($i = 0; $i + 1 < count($p); $i += 2) {
      if ((int)$p[$i] === 130) $active[(int)$p[$i+1]] = true;
    }
  }
  return $active;
}

/** Country is active only when it has a DB row, positive bid and no spend-limit breach. */
function kbp_active_bids(array $overrides, array $spendByCc, array $cc2rid): array
{
  $out = [];
  foreach ($overrides as $cc => $o) {
    $cc = strtoupper(trim((string)$cc));
    $rid = (int)($cc2rid[$cc] ?? 0);
    $bid = (float)($o['bid'] ?? 0);
    if ($rid <= 0 || $bid <= 0) continue;
    $limit = $o['spend_limit'] ?? null;
    if ($limit !== null && (float)$limit > 0 && (float)($spendByCc[$cc] ?? 0) >= (float)$limit) continue;
    $out[$rid] = ['bid'=>$bid, 'cc'=>$cc];
  }
  ksort($out);
  return $out;
}
