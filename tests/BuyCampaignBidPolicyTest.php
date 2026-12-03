<?php
declare(strict_types=1);
require_once __DIR__ . '/../lib/BuyCampaignBidPolicy.php';
function bpb(bool $ok, string $message): void {
  if (!$ok) { fwrite(STDERR, "FAIL $message\n"); exit(1); }
}
bpb(BuyCampaignBidPolicy::isAllowed(0.0001, 0.0001, 0.0002), 'pilot floor is inclusive by operator decision');
bpb(BuyCampaignBidPolicy::isAllowed(0.0001001, 0.0001, 0.0002), 'first value above floor is allowed');
bpb(BuyCampaignBidPolicy::isAllowed(0.0002, 0.0001, 0.0002), 'pilot cap is inclusive');
bpb(!BuyCampaignBidPolicy::isAllowed(0.0002001, 0.0001, 0.0002), 'above pilot cap is rejected');
bpb(!BuyCampaignBidPolicy::isAllowed(NAN, 0.0001, 0.0002), 'non-finite CPC is rejected');
bpb(BuyCampaignBidPolicy::decision(0.00015, false, 0.0002, 0.0003)['reason']==='source_incomplete', 'incomplete country data blocks recommendation');
bpb(BuyCampaignBidPolicy::decision(0.0001, true, 0.0002, 0.0003)['eligible']===true, 'minimum CPC is allowed by operator decision');
bpb(BuyCampaignBidPolicy::decision(0.00015, true, 0.0002, 0.0003)['eligible']===true, 'in-band bid below break-even is eligible');
bpb(BuyCampaignBidPolicy::decision(0.00015, true, 0.0002, 0.00015)['reason']==='cpc_not_profitable', 'break-even CPC is not positive profit');
bpb(BuyCampaignBidPolicy::decision(0.00015, true, 0.0002, 0.000149)['reason']==='cpc_not_profitable', 'CPC above break-even is held');
bpb(BuyCampaignBidPolicy::decision(0.00015, true, 0.0002, null)['reason']==='cpc_not_profitable', 'unknown break-even CPC is HOLD');
echo "PASS BuyCampaignBidPolicy\n";
