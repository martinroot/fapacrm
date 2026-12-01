-- Критерии теста и per-campaign настройки алгоритма закупа.
ALTER TABLE crm_buy_test_mode
  ADD COLUMN criteria_json JSON NULL AFTER reason;

CREATE TABLE IF NOT EXISTS crm_buy_algorithm_settings (
  campaign_id         BIGINT NOT NULL PRIMARY KEY,
  domain_id           INT NOT NULL,
  min_spend           DECIMAL(8,2) NOT NULL DEFAULT 0.20,
  max_loss_pct        DECIMAL(6,2) NOT NULL DEFAULT 0.00,
  retest_enabled      TINYINT(1) NOT NULL DEFAULT 1,
  top_countries_limit INT NOT NULL DEFAULT 10,
  coef_cpc            DECIMAL(10,5) NOT NULL DEFAULT 0.50000,
  coef_epm            DECIMAL(10,5) NOT NULL DEFAULT 1.00000,
  max_ads_per_user    INT NOT NULL DEFAULT 20,
  updated_at          DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  updated_by          VARCHAR(64) NOT NULL DEFAULT 'crm',
  KEY idx_domain (domain_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
