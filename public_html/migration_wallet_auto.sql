-- ===========================================================================
--  Weekly wallet amount, and which customers the canteen manager may top up
-- ===========================================================================
--  ADDS ONLY: three new tables. No existing table, column or row is changed, so
--  this is safe to run while the canteen is being used, and running it twice
--  does nothing the second time.
--
--    wallet_auto       the plans an admin sets up
--    wallet_auto_runs  one row per customer per week, once it has been given
--    accounts_customers  the customers admin lets the manager top up
--
--  The UNIQUE key on (customer_id, week_key) means the database itself refuses
--  to start the same week twice for the same customer, whichever plan asks.
-- ===========================================================================

CREATE TABLE IF NOT EXISTS `wallet_auto` (
  `id`          int(11)        NOT NULL AUTO_INCREMENT,
  -- NULL means every active canteen customer, including anyone added later.
  `customer_id` int(11)        DEFAULT NULL,
  -- What the wallet is set to at the start of each week.
  `amount`      decimal(10,2)  NOT NULL,
  -- 1 = Monday ... 7 = Sunday, as on the Complimentary screen
  `day_of_week` tinyint(1)     NOT NULL DEFAULT 1,
  -- Nothing happens before this date, so saving a plan never clears a wallet
  -- in the middle of a week.
  `start_on`    date           NOT NULL,
  `active`      tinyint(1)     NOT NULL DEFAULT 1,
  `note`        varchar(200)   DEFAULT NULL,
  `created_by`  int(11)        DEFAULT NULL,
  `created_at`  datetime       NOT NULL DEFAULT current_timestamp(),
  PRIMARY KEY (`id`),
  KEY `idx_wallet_auto_live` (`active`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS `wallet_auto_runs` (
  `id`          int(11)       NOT NULL AUTO_INCREMENT,
  `rule_id`     int(11)       NOT NULL,
  `customer_id` int(11)       NOT NULL,
  -- The date that week began.
  `week_key`    date          NOT NULL,
  `amount`      decimal(10,2) NOT NULL,
  -- What was left over from before and cleared.
  `cleared`     decimal(10,2) NOT NULL DEFAULT 0.00,
  `ran_at`      datetime      NOT NULL DEFAULT current_timestamp(),
  PRIMARY KEY (`id`),
  UNIQUE KEY `uniq_wallet_auto_week` (`customer_id`,`week_key`),
  KEY `idx_wallet_auto_runs_rule` (`rule_id`,`week_key`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- ---------------------------------------------------------------------------
--  Which customers the canteen manager (accounts role) may top up. No row = not allowed.
--  Admin is never limited by this.
-- ---------------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS `accounts_customers` (
  `customer_id` int(11)    NOT NULL,
  -- 1 = the manager may top up this customer
  `can_topup`   tinyint(1) NOT NULL DEFAULT 0,
  PRIMARY KEY (`customer_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
