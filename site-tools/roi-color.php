<?php
declare(strict_types=1);
/** Soft pastel ROI background: 10 red steps, white at zero, 10 green steps. */
function b2_roi_color(?float $roi): string
{
  if ($roi === null || !is_finite($roi)) return '#ffffff';
  $step = (int)floor($roi / 10.0);
  $step = max(-10, min(10, $step));
  if ($step === 0) return '#ffffff';
  $t = abs($step) / 10.0;
  $mix = 0.10 + 0.35 * $t;
  [$r, $g, $b] = $step < 0 ? [231, 76, 60] : [39, 174, 96];
  $r = (int)round(255 + ($r - 255) * $mix);
  $g = (int)round(255 + ($g - 255) * $mix);
  $b = (int)round(255 + ($b - 255) * $mix);
  return sprintf('#%02x%02x%02x', $r, $g, $b);
}

function b2_status_bg(string $status): string
{
  if ($status === 'ON') return '#d9f2e3';
  if ($status === 'LIMIT') return '#fff2bf';
  return '#ffdcdc';
}
