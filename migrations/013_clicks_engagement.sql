-- 013_clicks_engagement.sql
-- Все поведенческие метрики живут в строке клика и ключуются по click_id.
-- Выполнять для каждой БД с таблицей clicks (скрипт применяет динамически на проде).
ALTER TABLE `clicks`
  ADD COLUMN page_views INT NOT NULL DEFAULT 0 AFTER js,
  ADD COLUMN land_views INT NOT NULL DEFAULT 0 AFTER page_views,
  ADD COLUMN watch10 TINYINT NOT NULL DEFAULT 0 AFTER land_views,
  ADD COLUMN watch_sec INT NOT NULL DEFAULT 0 AFTER watch10;

-- Однократный перенос исторических событий из landing_events в clicks.
-- landing_events с этого момента не является источником метрик.
UPDATE `clicks` c
JOIN (
  SELECT click_ref,
         SUM(event_type='page_view') pv,
         MAX(CASE WHEN event_type='page_view' THEN views ELSE 0 END) lv,
         MAX(event_type='video_watch10') w10,
         MAX(CASE WHEN event_type='video_watch10' THEN seconds ELSE 0 END) ws
  FROM `landing_events` GROUP BY click_ref
) e ON e.click_ref = c.c2
SET c.page_views = c.page_views + e.pv,
    c.land_views = GREATEST(c.land_views, e.lv),
    c.watch10 = GREATEST(c.watch10, e.w10),
    c.watch_sec = GREATEST(c.watch_sec, e.ws);
