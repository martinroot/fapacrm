# FapaCRM buy-data contract (v1)

This contract defines what Finance, GEO, publishers, manual bids and shadow decisions may display. A number without its scope, window, timezone and source is not a valid input to a bid decision.

## Snapshot envelope

`BuyDataSnapshot::build()` returns:

```json
{
  "schema_version": 1,
  "snapshot_id": "sha256 of canonical scope/window/source/metrics payload",
  "generated_at": "ISO-8601 UTC timestamp",
  "scope": {"type": "campaign", "domain_id": 57, "campaign_id": 955006},
  "window": {"from": "YYYY-MM-DD", "to_exclusive": "YYYY-MM-DD", "timezone": "explicit timezone"},
  "sources": {
    "kadam": {"status": "ok|partial|stale|missing|error|unknown", "fetched_at": "ISO-8601|null", "coverage": 0.0},
    "mybid": {"status": "ok|partial|stale|missing|error|unknown", "fetched_at": "ISO-8601|null", "coverage": 0.0},
    "clicks": {"status": "ok|partial|stale|missing|error|unknown", "fetched_at": "ISO-8601|null", "coverage": 0.0}
  },
  "metrics": {}
}
```

- Valid scopes: `dashboard`, `account`, `domain`, `campaign`, `publisher`.
- A `campaign`/`publisher` snapshot must resolve exactly through enabled `crm_buy_campaigns`; mismatched `domain_id` + `campaign_id`, or ambiguous domain-only binding, is rejected.
- Date range is half-open `[from, to_exclusive)`. Convert each provider's inclusive/exclusive API convention inside its adapter; never make pages infer it.
- Canonical procurement timezone: `UTC+03:00` (operator decision 2026-12-01). MySQL `SYSTEM` is UTC−05; never use `CURDATE()` as if it were the procurement day. Convert the canonical window at each adapter boundary and keep the timezone in every snapshot.
- Every unavailable/unattributed value is `null` with a source status/reason. Do not coerce missing data to 0 for ROI or recommendations.
- Decision snapshots contain aggregates only; never raw `click_id`, IP, UA, cookies, token, bearer or raw provider body.

## Scope and source matrix

| Scope | Canonical key | Allowed sources | Never imply |
|---|---|---|---|
| Dashboard | CRM `domain_id` + enabled campaign bindings | CRM daily ledger, Kadam v1 campaigns, metric ticks | Domain revenue is not automatically per-campaign revenue if a domain has multiple campaigns. |
| Account benchmark | Kadam account / MyBid account | Account-wide ranges only | Account-wide rates are not performance for an individual campaign. |
| Campaign | `crm_buy_campaigns.campaign_id` and its `domain_id` | Kadam v1 campaign/statistics, domain-tag revenue only when one-to-one attribution is proved, that domain's `clicks` | Do not use another campaign's or another domain's data. |
| Country | Kadam `kadam_id` + ISO `cc`, scoped to campaign/window | Kadam country slice, matching-domain MyBid tag/country, click country/c3 | Missing country map is unknown; don't guess an ID. |
| Publisher | Kadam `macrosId` = `clicks.c1` | Kadam `/stats/sites`; tracker metrics by distinct `(c1, click_id)` | Do not divide shared domain revenue among publishers. |

## Metric definitions

- Kadam clicks, impressions, spend, ROI, CPM and status are network-reported fields. Keep them separate from tracker counts.
- Tracker unique visitors are non-empty distinct `click_id` values after deduplication within the required scope. JS-confirmed visitors are the subset with `js=1`.
- `JS % = unique JS click_id / unique tracked click_id`; Kadam clicks are not its denominator.
- `10s+ = distinct click_id with watch10=1`; `Views/user = deduplicated page_views / unique click_id visitors`.
- `c1` is the publisher/macrosId. Never substitute `uiq`, raw row count, `ip`, or `c2` for canonical click_id attribution.
- CPC = Kadam spend / Kadam clicks. In the operator's chosen GEO display, custom CPM = CPC × 1000; label it as this formula, not network-reported CPM.
- Profit/ROI only when spend and directly attributed revenue share the same scope/window. If revenue is domain-only while decision scope is campaign/country/publisher, use `unknown/HOLD`.
- A bid recommendation requires fresh sources, campaign/country alignment, sufficient sample thresholds, direct outcome data and an algorithm version. No-data must never produce an apparent evidence-based minimum bid.

## Source windows and freshness

- Finance's daily CRM ledger, GEO, publisher reports and manual bids must show the same `from`, `to_exclusive`, timezone and `as_of` for comparable metrics.
- Kadam `/stats/extended` and `/stats/sites` take inclusive `dateTo`; MyBid `date_to` is passed inclusive; VibeMetrics `to` is exclusive. Convert the internal `[from,to_exclusive)` window to each adapter's contract. Do not rely on implicit current-day defaults.
- Source status is per source, not one global green badge. A stale revenue source must not make an otherwise fresh click source appear fresh.

## Write contract

- Loading, refreshing, sorting, viewing GEO/publisher data or running a shadow recommendation performs no campaign writes.
- Manual/algorithm apply requires exact target CID/domain match, CSRF, validation, full bid snapshot, `POST /campaigns/validate`, full `PUT /campaigns/{id}/update` where replacement is intended, and readback of exact bids/status.
- `crm_buy_actions` records actual writes. A separate versioned decision/outcome ledger records shadow recommendations; don't overload finance money rows or click rows for model training.
- Production pilot requires explicit owner approval, one campaign, agreed spend cap and rollback. No fleet rollout from a green unit test.

## Decision ledger and walk-forward evaluation

Migration `migrations/013_buy_decision_ledger.sql` creates `crm_buy_decision_ledger` and `crm_buy_outcome_ledger`; it is a repository artifact and is not applied to production by this code change.

- `BuyDecisionLedger::buildDecision()` emits `hold` unless Kadam, MyBid and click sources are complete (`status=ok`, `coverage=1`). Complete rows are marked `shadow_candidate`, algorithm-versioned and explicitly `not_applied`; the current heuristic has `confidence=null` and reason `heuristic_unvalidated`.
- The decision idempotency key is stable for the same algorithm version, snapshot, scope and window. Stored features are allowlisted aggregates; there is no raw click ID, IP, UA, token or provider body.
- `buildOutcome()` requires the same scope/timezone and an observed window that starts at or after the decision window's `to_exclusive`. An overlapping outcome is rejected. Missing source coverage is `unknown`, not zero.
- `BuyBacktest::walkForward()` scores only decisions marked `applied` with complete, later outcomes. A shadow-only result has no observed counterfactual and is counted as unavailable, not reported as strategy profit. With no complete applied outcome history, its result is `insufficient_data`.
- Decision/outcome persistence helpers are not called from page loads and no cron/schedule is enabled. Applying migration and starting a shadow-recording run are separate operational steps requiring backup and verification.
