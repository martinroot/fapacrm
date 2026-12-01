# Shadow decisions, outcomes and backtest

This workflow adds an explainable decision record without making a paid campaign change. It is intentionally manual: no cron or timer is added or enabled.

## Implemented surfaces

- `BuyDecisionLedger::buildDecision()` creates a versioned `hold` or `shadow_candidate` from an exact campaign snapshot plus one ISO country row.
- `BuyDecisionLedger::storeDecision()` inserts by stable idempotency key; `storeOutcome()` is insert-only per decision. Both store allowlisted aggregates and source metadata, never raw click IDs, IPs, user agents or credentials.
- `migrations/013_buy_decision_ledger.sql` creates the two ledger tables. The migration is not applied to production as part of code work.
- `api_buy_console.php?action=top_countries` returns `decisions[]` as a read-only explanation. GEO renders a bid as `SHADOW` only when the decision says `shadow_candidate`; otherwise it displays `HOLD` and the reason code.
- `BuyBacktest::walkForward()` only scores decisions marked `applied` whose complete outcome begins at or after the decision window. Unapplied shadow candidates are counterfactual-unavailable, not strategy profit.

## Local validation

From `/home/dagi/work/fapacrm-repo`:

```bash
php tests/BuyDecisionLedgerTest.php
php tests/BuyDecisionLedgerSchemaTest.php
php tests/BuyBacktestTest.php
php tests/BuyDataSnapshotTest.php
php tests/BuySnapshotBuilderTest.php
```

Expected: each command prints `PASS <test-name>`. These tests use deterministic fixtures and validate the implementation; they are not a live-history backtest.

## Shadow-recording gate

1. Read-only reconcile one owner-selected campaign: exact domain/CID binding, UTC+03 window, Kadam, domain-tag revenue, click table, coverage and fetched_at. Any missing/partial/stale source is HOLD.
2. Back up `crm_buy_decision_ledger` / `crm_buy_outcome_ledger` if they exist, apply migration 013 through the approved migration path, then verify both schemas and indexes. Do not apply from a page request.
3. Invoke the decision builder manually for a single selected campaign/window; read back the exact idempotency key and `applied_state=not_applied`. Repeat the same input and confirm it creates no duplicate.
4. Record outcomes only after a separate, non-overlapping evaluation window with the same scope/timezone and complete direct sources. Verify the stored outcome and source status.
5. Run the chronological evaluator. If there are no complete outcomes from actually applied decisions, the result must remain `insufficient_data`; do not infer a counterfactual from a shadow-only record.
6. Do not schedule this process until the operator separately approves a shadow schedule. Do not change the guard cron or use the decision ledger to activate campaigns.

## Paid pilot remains separate

A future pilot requires an owner-selected campaign, explicit daily spend cap and stop condition, a fresh backup of the complete bid map/status, Kadam validation, full bid replacement only when approved, provider readback, `crm_buy_actions` audit, and a verified rollback. The current heuristic is not a trained model and no recommendation is auto-applied.

## Operator decisions still required before any shadow schedule or paid pilot

- Owner-selected CID for shadow/pilot; no campaign is selected by code.
- Minimum Kadam clicks/spend and acceptable source-age threshold for a recommendation.
- Outcome evaluation horizon and stop/rollback criteria.
- Per-campaign daily spend cap and maximum exposure for any approved pilot.

Until these are explicitly set, `heuristic_unvalidated` stays shadow-only and the walk-forward report remains `insufficient_data` unless it has independently complete applied outcomes.