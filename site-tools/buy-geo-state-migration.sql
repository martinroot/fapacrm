ALTER TABLE site_buy_geo_overrides
  ADD COLUMN state VARCHAR(8) NOT NULL DEFAULT 'OFF' AFTER cc;

UPDATE site_buy_geo_overrides
  SET state = CASE WHEN spend_limit IS NOT NULL AND spend_limit > 0 THEN 'LIMIT' ELSE 'ON' END
  WHERE bid IS NOT NULL AND bid > 0;
