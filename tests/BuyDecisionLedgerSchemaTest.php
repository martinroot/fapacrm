<?php
declare(strict_types=1);
$path=__DIR__ . '/../migrations/013_buy_decision_ledger.sql';
function bds(bool $ok,string $message): void { if(!$ok){fwrite(STDERR,"FAIL $message\n");exit(1);} }
bds(is_file($path),'decision/outcome ledger migration exists');
$sql=file_get_contents($path);
bds(str_contains($sql,'crm_buy_decision_ledger') && str_contains($sql,'crm_buy_outcome_ledger'),'both append-only ledger tables exist');
bds(str_contains($sql,'UNIQUE KEY uq_idempotency_key'),'decision inserts are idempotent');
bds(str_contains($sql,'UNIQUE KEY uq_decision_outcome'),'one immutable outcome per decision');
bds(!preg_match('/click_id|user_agent|ip_address|bearer|token/i',$sql),'ledger schema stores no raw identifiers or credentials');
echo "PASS BuyDecisionLedgerSchema\n";
