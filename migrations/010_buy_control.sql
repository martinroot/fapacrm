-- Единый контур закупа: тестовый режим, аудит действий, кэш статусов.
CREATE TABLE IF NOT EXISTS crm_buy_test_mode (
  campaign_id   BIGINT NOT NULL PRIMARY KEY,
  domain_id     INT NOT NULL,
  reason        VARCHAR(255) NOT NULL DEFAULT 'manual test',
  expires_at    DATETIME NOT NULL,
  created_by    VARCHAR(64) NOT NULL DEFAULT 'crm',
  created_at    DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  KEY idx_exp (expires_at),
  KEY idx_domain (domain_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS crm_buy_actions (
  id           BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
  ts           DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6),
  actor        VARCHAR(64) NOT NULL DEFAULT 'crm',
  domain_id    INT NULL,
  campaign_id  BIGINT NULL,
  action       VARCHAR(48) NOT NULL,
  target       VARCHAR(255) NOT NULL DEFAULT '',
  before_json  JSON NULL,
  after_json   JSON NULL,
  result       ENUM('ok','fail','dry') NOT NULL DEFAULT 'ok',
  error        TEXT NULL,
  KEY idx_ts (ts),
  KEY idx_cid (campaign_id),
  KEY idx_action (action)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS crm_buy_status_cache (
  campaign_id     BIGINT NOT NULL PRIMARY KEY,
  domain_id       INT NOT NULL,
  status          INT NOT NULL DEFAULT -1,
  status_label    VARCHAR(64) NOT NULL DEFAULT '',
  day_money_limit DECIMAL(12,2) NULL,
  fetched_at      DATETIME NOT NULL,
  error           VARCHAR(255) NULL,
  KEY idx_fetched (fetched_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
