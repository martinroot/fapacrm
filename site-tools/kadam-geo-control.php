<?php
declare(strict_types=1);
/** Shared Kadam geo decision + payload helpers. No credentials, no IO. */
function kgc_mode(string $mode): string
{
  $mode = strtoupper(trim($mode));
  return in_array($mode, ['OFF','LIMIT','ON'], true) ? $mode : 'OFF';
}

function kgc_decide(string $mode, bool $active, int $clicks, float $spend, float $revenue, ?float $clickLimit): array
{
  $mode = kgc_mode($mode);
  $effective = $mode;
  $overLimit = $clickLimit !== null && $clickLimit > 0 && $clicks >= $clickLimit;
  if ($overLimit && $mode !== 'OFF') $effective = 'LIMIT';
  if ($mode === 'OFF') return ['status'=>'OFF', 'reason'=>'mode_off', 'effective_mode'=>$effective];
  if (!$active) return ['status'=>'OFF', 'reason'=>'kadam_inactive', 'effective_mode'=>$effective];
  if ($overLimit && ($revenue - $spend) < 0) {
    return ['status'=>'OFF', 'reason'=>($mode === 'ON' ? 'limit_negative' : 'negative'), 'effective_mode'=>$effective];
  }
  return ['status'=>'ON', 'reason'=>'ok', 'effective_mode'=>$effective];
}

function kgc_off_payload(int $campaignId, array $rids): array
{
  $bids = [];
  foreach ($rids as $rid) $bids[] = ['pathIds'=>[130, (int)$rid], 'action'=>'off'];
  return ['campaignIds'=>[$campaignId], 'bids'=>$bids];
}

function kgc_set_payload(int $campaignId, int $rid, float $bid): array
{
  return ['campaignIds'=>[$campaignId], 'bids'=>[[
    'pathIds'=>[130, $rid],
    'action'=>'set',
    'mode'=>'fixed',
    'bid'=>number_format($bid, 8, '.', ''),
  ]]];
}

function kgc_log_detail(string $summary, array $extra = []): string
{
  return json_encode(['summary'=>$summary] + $extra, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
}
