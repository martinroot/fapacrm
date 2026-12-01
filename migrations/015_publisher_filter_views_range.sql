-- Nullable per-domain upper bound for views/user; existing domains are unchanged.
ALTER TABLE crm_publisher_filter
  ADD COLUMN max_views_user DECIMAL(6,2) NULL DEFAULT NULL;
