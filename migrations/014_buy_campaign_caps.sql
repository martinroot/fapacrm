-- Optional caps are NULL by default; existing campaigns keep their current guard/bids.
ALTER TABLE crm_buy_algorithm_settings
  ADD COLUMN max_loss_usd DECIMAL(8,2) NULL DEFAULT NULL,
  ADD COLUMN max_bid_override DECIMAL(12,6) NULL DEFAULT NULL;
