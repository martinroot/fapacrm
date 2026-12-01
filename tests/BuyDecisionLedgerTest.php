<?php
declare(strict_types=1);
require_once __DIR__ . '/../lib/BuyDataSnapshot.php';
require_once __DIR__ . '/../lib/BuyDecisionLedger.php';
function bdl(bool $ok, string $message): void {
  if (!$ok) { fwrite(STDERR, "FAIL $message\n"); exit(1); }
}
class LedgerFakeResult {
  private ?array $row;
  public function __construct(?array $row) { $this->row=$row; }
  public function fetch_assoc(): ?array { $row=$this->row; $this->row=null; return $row; }
}
class LedgerFakeStatement {
  public string $sql;
  public array $bound=[];
  public bool $executed=false;
  public ?array $resultRow=null;
  public function __construct(string $sql) { $this->sql=$sql; }
  public function bind_param($types, &...$params): bool { $this->bound=['types'=>$types,'params'=>$params]; return true; }
  public function execute(): bool { $this->executed=true; return true; }
  public function get_result(): LedgerFakeResult { return new LedgerFakeResult($this->resultRow); }
  public function close(): void {}
}
class LedgerFakeDb {
  public int $insert_id=42;
  public string $linkedKey='';
  public ?LedgerFakeStatement $statement=null;
  public array $statements=[];
  public function prepare(string $sql): LedgerFakeStatement {
    $this->statement=new LedgerFakeStatement($sql);
    if (str_contains($sql,'SELECT idempotency_key FROM crm_buy_decision_ledger')) {
      $this->statement->resultRow=$this->linkedKey!==''?['idempotency_key'=>$this->linkedKey]:null;
    }
    $this->statements[]=$this->statement;
    return $this->statement;
  }
}
$scope=['type'=>'campaign','domain_id'=>57,'campaign_id'=>955006];
$window=['from'=>'2026-11-25','to_exclusive'=>'2026-12-02','timezone'=>'UTC+03:00'];
$sources=[
  'kadam'=>['status'=>'ok','fetched_at'=>'2026-12-01T10:00:00Z','coverage'=>1.0],
  'mybid'=>['status'=>'ok','fetched_at'=>'2026-12-01T10:01:00Z','coverage'=>1.0],
  'clicks'=>['status'=>'ok','fetched_at'=>'2026-12-01T10:02:00Z','coverage'=>1.0],
];
$snapshot=BuyDataSnapshot::build($scope,$window,$sources,['kadam_clicks'=>120,'kadam_spend'=>0.4]);
$row=['cc'=>'US','kadam_clicks'=>120,'kadam_spend'=>0.4,'money'=>0.8,'impressions'=>500,
      'money_clicks'=>20,'visitors'=>15,'js_unique'=>12,'watch10_unique'=>7,'page_views'=>30,
      'ads_per_user'=>41.6,'suggested_bid'=>0.003,'recommendation_status'=>'shadow_candidate',
      'hold_reason'=>null,'click_id'=>'must-not-persist'];
$decision=BuyDecisionLedger::buildDecision($snapshot,$row,'buy-heuristic-v1');
bdl($decision['decision'] === 'shadow_candidate','complete recommendation remains shadow-only');
bdl($decision['recommended_bid'] === 0.003,'suggested bid retained');
bdl($decision['applied_state'] === 'not_applied','decision is never implicitly applied');
bdl($decision['reason_code'] === 'heuristic_unvalidated','heuristic reason is explicit');
bdl(!array_key_exists('click_id',$decision['features']),'raw click id is excluded');
bdl($decision['idempotency_key'] === BuyDecisionLedger::decisionKey($decision),'decision key is stable');
$incomplete=$sources; $incomplete['mybid']['status']='stale';
$badSnapshot=BuyDataSnapshot::build($scope,$window,$incomplete,['kadam_clicks'=>120]);
$hold=BuyDecisionLedger::buildDecision($badSnapshot,$row,'buy-heuristic-v1');
bdl($hold['decision']==='hold' && $hold['recommended_bid']===null,'stale source forces HOLD');
$outWindow=['from'=>'2026-12-02','to_exclusive'=>'2026-12-09','timezone'=>'UTC+03:00'];
$outcome=BuyDecisionLedger::buildOutcome($decision,$outWindow,$sources,['spend'=>0.4,'revenue'=>0.6,'profit'=>0.2,'roi_pct'=>50]);
bdl($outcome['status']==='complete','outcome after decision window is complete');
$unknownOutcome=BuyDecisionLedger::buildOutcome($decision,$outWindow,$incomplete,['spend'=>0.4,'revenue'=>null,'profit'=>99,'roi_pct'=>999]);
bdl($unknownOutcome['status']==='unknown' && !array_key_exists('profit',$unknownOutcome['metrics']) && !array_key_exists('roi_pct',$unknownOutcome['metrics']), 'unknown outcome cannot retain caller-forged profit');
bdl(method_exists(BuyDecisionLedger::class,'storeDecision'),'decision ledger has idempotent insert adapter');
bdl(method_exists(BuyDecisionLedger::class,'storeOutcome'),'outcome ledger has insert adapter');
$unsafe=$decision; $unsafe['features']['click_id']='raw-id'; $unsafeDb=new LedgerFakeDb();
try { BuyDecisionLedger::storeDecision($unsafeDb,$unsafe); bdl(false,'persist rejects raw feature keys'); }
catch (InvalidArgumentException $e) {}
bdl($unsafeDb->statement===null,'rejected payload never reaches database prepare');
$badKey=$decision; $badKey['idempotency_key']=str_repeat('b',64); $badKeyDb=new LedgerFakeDb();
try { BuyDecisionLedger::storeDecision($badKeyDb,$badKey); bdl(false,'persist rejects forged idempotency key'); }
catch (InvalidArgumentException $e) {}
$fakeDb=new LedgerFakeDb();
$decisionId=BuyDecisionLedger::storeDecision($fakeDb,$decision);
bdl($decisionId===42 && $fakeDb->statement->executed,'decision insert returns stable database id');
bdl(str_contains($fakeDb->statement->sql,'ON DUPLICATE KEY UPDATE'),'decision insert is idempotent by unique key');
bdl(!str_contains(json_encode($fakeDb->statement->bound['params']), 'must-not-persist'),'raw IDs never enter persisted decision payload');
$fakeOutcomeDb=new LedgerFakeDb();
$fakeOutcomeDb->linkedKey=$decision['idempotency_key'];
bdl(BuyDecisionLedger::storeOutcome($fakeOutcomeDb,$decisionId,$decision,$outcome),'outcome insert executes');
bdl(count($fakeOutcomeDb->statements)===2 && str_contains($fakeOutcomeDb->statements[0]->sql,'SELECT idempotency_key'), 'outcome verifies the stored decision id binding');
bdl(str_contains($fakeOutcomeDb->statement->sql,'INSERT IGNORE INTO crm_buy_outcome_ledger'),'outcome is immutable/idempotent');
$wrongLinkDb=new LedgerFakeDb(); $wrongLinkDb->linkedKey=str_repeat('f',64);
try { BuyDecisionLedger::storeOutcome($wrongLinkDb,$decisionId,$decision,$outcome); bdl(false,'outcome rejects decision id linked to another key'); }
catch (InvalidArgumentException $e) {}
bdl(!array_filter($wrongLinkDb->statements, static fn($st)=>str_contains($st->sql,'INSERT IGNORE INTO crm_buy_outcome_ledger')), 'mismatched decision never inserts outcome');
$partialSources=$sources; $partialSources['mybid']['status']='stale';
$forgedComplete=$outcome; $forgedComplete['sources']=$partialSources; $forgedComplete['status']='complete';
$forgedDb=new LedgerFakeDb(); $forgedDb->linkedKey=$decision['idempotency_key'];
try { BuyDecisionLedger::storeOutcome($forgedDb,$decisionId,$decision,$forgedComplete); bdl(false,'outcome rejects forged complete status with stale source'); }
catch (InvalidArgumentException $e) {}
bdl(!array_filter($forgedDb->statements, static fn($st)=>str_contains($st->sql,'INSERT IGNORE INTO crm_buy_outcome_ledger')), 'incomplete outcome never inserts');
try {
  BuyDecisionLedger::buildOutcome($decision,['from'=>'2026-12-01','to_exclusive'=>'2026-12-08','timezone'=>'UTC+03:00'],$sources,['spend'=>0.4,'revenue'=>0.6]);
  bdl(false,'outcome cannot overlap decision window');
} catch (InvalidArgumentException $e) {}
echo "PASS BuyDecisionLedger\n";
