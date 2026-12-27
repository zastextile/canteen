-- ===========================================================================
--  Automatic weekly wallet top-up
-- ===========================================================================
--  ADDS ONLY. No existing table, column or row is changed, so this is safe to
--  run while the canteen is being used. Running it twice does nothing the
--  second time.
--
--  Two tables:
--    wallet_auto       the standing instructions an admin sets up
--    wallet_auto_runs  what has actually been paid out, one row per customer
--                      per week per rule
--
--  The UNIQUE key on wallet_auto_runs is the important part: it is what makes
--  a double payment impossible. Two people opening the app in the same second
--  cannot both credit the same customer for the same week, because the second
--  insert is refused by the database rather than by any code of ours.
-- ===========================================================================

CREATE TABLE IF NOT EXISTS `wallet_auto` (
  `id`          int(11)        NOT NULL AUTO_INCREMENT,
  -- NULL means every active customer, including anyone added later.
  `customer_id` int(11)        DEFAULT NULL,
  `amount`      decimal(10,2)  NOT NULL,
  -- add  : put this much in every week
  -- upto : bring the balance up to this much, pay nothing if already above
  `mode`        enum('add','upto') NOT NULL DEFAULT 'add',
  -- 1 = Monday ... 7 = Sunday, the same numbering the Complimentary screen uses
  `day_of_week` tinyint(1)     NOT NULL DEFAULT 1,
  `active`      tinyint(1)     NOT NULL DEFAULT 1,
  `note`        varchar(200)   DEFAULT NULL,
  `created_by`  int(11)        DEFAULT NULL,
  `created_at`  datetime       NOT NULL DEFAULT current_timestamp(),
  PRIMARY KEY (`id`),
  KEY `idx_wallet_auto_live` (`active`,`day_of_week`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_uca1400_ai_ci;

CREATE TABLE IF NOT EXISTS `wallet_auto_runs` (
  `id`          int(11)       NOT NULL AUTO_INCREMENT,
  `rule_id`     int(11)       NOT NULL,
  `customer_id` int(11)       NOT NULL,
  -- The date of the rule's own weekday in that week, so one week can be paid
  -- exactly once however many times anything is opened or refreshed.
  `week_key`    date          NOT NULL,
  `amount`      decimal(10,2) NOT NULL,
  `ran_at`      datetime      NOT NULL DEFAULT current_timestamp(),
  PRIMARY KEY (`id`),
  UNIQUE KEY `uniq_wallet_auto_run` (`rule_id`,`customer_id`,`week_key`),
  KEY `idx_wallet_auto_runs_when` (`ran_at`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_uca1400_ai_ci;
