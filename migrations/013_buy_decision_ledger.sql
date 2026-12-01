-- Versioned, aggregate-only shadow decision and outcome ledger.
CREATE TABLE IF NOT EXISTS crm_buy_decision_ledger (
  decision_id       BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
  idempotency_key   CHAR(64) NOT NULL,
  schema_version    SMALLINT UNSIGNED NOT NULL,
  algorithm_version VARCHAR(64) NOT NULL,
  snapshot_id       CHAR(64) NOT NULL,
  scope_type        ENUM('dashboard','account','domain','campaign','publisher') NOT NULL,
  domain_id         INT NULL,
  campaign_id       BIGINT NULL,
  country_cc        CHAR(2) NULL,
  window_from       DATE NOT NULL,
  window_to_exclusive DATE NOT NULL,
  timezone          VARCHAR(64) NOT NULL,
  source_status_json JSON NOT NULL,
  features_json     JSON NOT NULL,
  decision          ENUM('hold','shadow_candidate') NOT NULL,
  recommended_bid  DECIMAL(12,6) NULL,
  reason_code       VARCHAR(64) NOT NULL,
  confidence        DECIMAL(6,5) NULL,
  applied_state     ENUM('not_applied','approved','applied','rejected') NOT NULL DEFAULT 'not_applied',
  decided_at        DATETIME(6) NOT NULL,
  created_at        DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6),
  UNIQUE KEY uq_idempotency_key (idempotency_key),
  KEY idx_campaign_window (campaign_id,window_from,window_to_exclusive),
  KEY idx_snapshot (snapshot_id),
  KEY idx_decision_time (decided_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS crm_buy_outcome_ledger (
  outcome_id         BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
  decision_id        BIGINT UNSIGNED NOT NULL,
  status             ENUM('complete','unknown') NOT NULL,
  observed_from      DATE NOT NULL,
  observed_to_exclusive DATE NOT NULL,
  timezone           VARCHAR(64) NOT NULL,
  source_status_json JSON NOT NULL,
  metrics_json       JSON NOT NULL,
  recorded_at        DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6),
  UNIQUE KEY uq_decision_outcome (decision_id),
  KEY idx_outcome_window (observed_from,observed_to_exclusive),
  CONSTRAINT fk_buy_outcome_decision FOREIGN KEY (decision_id)
    REFERENCES crm_buy_decision_ledger(decision_id) ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
