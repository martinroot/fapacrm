-- Копия справочника стран Kadam для CRM-пользователя (push.kadam_geolist ему не доступен).
-- Источник: push.kadam_geolist, реплика в fapacrm, обновляется эти же запросом.
CREATE TABLE IF NOT EXISTS fapacrm.kadam_geolist (
  kadam_id INT NOT NULL PRIMARY KEY,
  cc VARCHAR(4) NOT NULL DEFAULT '',
  title VARCHAR(128) NOT NULL DEFAULT ''
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

INSERT INTO fapacrm.kadam_geolist (kadam_id, cc, title)
SELECT kadam_id, cc, title FROM push.kadam_geolist WHERE kadam_id > 0 AND cc <> ''
ON DUPLICATE KEY UPDATE cc = VALUES(cc), title = VALUES(title);
