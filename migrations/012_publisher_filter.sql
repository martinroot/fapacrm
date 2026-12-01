-- Сохраняемые критерии качества паблишеров по домену.
CREATE TABLE IF NOT EXISTS crm_publisher_filter (
  domain_id       INT NOT NULL PRIMARY KEY,
  min_clicks      INT NOT NULL DEFAULT 0,
  max_roi_pct     DECIMAL(7,2) NULL,
  min_js_pct      DECIMAL(5,2) NULL,
  min_watch10     INT NULL,
  min_views_user  DECIMAL(6,2) NULL,
  blacklist_only  TINYINT(1) NOT NULL DEFAULT 0,
  hide_failing    TINYINT(1) NOT NULL DEFAULT 0,
  updated_at      DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  updated_by      VARCHAR(64) NOT NULL DEFAULT 'crm'
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
