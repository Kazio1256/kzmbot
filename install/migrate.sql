-- MIDGARD MARZBAN ONLY: upgrade existing wizwiz database.
-- Select the live database, STOP bot webhooks/cron, take private SQL backup first.
-- This does not restore any snapshot or call the Marzban API.
-- DDL commits implicitly; do not use --force. Keep the backup until verified.
SET NAMES utf8mb4;
SET SESSION lock_wait_timeout=20;
-- MIDGARD: schema only; no customer or secret data.
SET NAMES utf8mb4;

CREATE TABLE IF NOT EXISTS `appleid_orders` (
`pay_id` int NOT NULL,
  `update_id` bigint UNSIGNED NOT NULL,
  `kind` varchar(20) NOT NULL,
  `initial_net` int UNSIGNED NOT NULL,
  `status` varchar(24) NOT NULL DEFAULT 'awaiting_payment',
  `receipt_hash` char(64) CHARACTER SET ascii COLLATE ascii_bin DEFAULT NULL,
  `created_at` timestamp NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `paid_at` datetime DEFAULT NULL,
  `fulfilled_at` datetime DEFAULT NULL,
  `fulfilled_by` varchar(40) DEFAULT NULL,
  `order_archived_at` datetime DEFAULT NULL,
  `payment_archived_at` datetime DEFAULT NULL,
  PRIMARY KEY (`pay_id`),
  UNIQUE KEY `apple_update` (`update_id`),
  UNIQUE KEY `apple_receipt` (`receipt_hash`),
  KEY `apple_pending` (`status`,`pay_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;

CREATE TABLE IF NOT EXISTS `discounts` (
  `id` int NOT NULL AUTO_INCREMENT,
  `hash_id` varchar(100) NOT NULL,
  `type` varchar(10) NOT NULL,
  `amount` int NOT NULL,
  `expire_date` int NOT NULL,
  `expire_count` int NOT NULL,
  `used_by` text,
  `can_use` int NOT NULL DEFAULT '1',
  PRIMARY KEY (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;

CREATE TABLE IF NOT EXISTS `gift_list` (
  `id` int NOT NULL AUTO_INCREMENT,
  `server_id` int NOT NULL,
  `volume` int NOT NULL,
  `day` int NOT NULL,
  `offset` int DEFAULT '0',
  `kzm_ready` tinyint NOT NULL DEFAULT 0,
  `kzm_max_order_id` bigint UNSIGNED NOT NULL DEFAULT 0,
  PRIMARY KEY (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;

CREATE TABLE IF NOT EXISTS `increase_day` (
  `id` int NOT NULL AUTO_INCREMENT,
  `volume` float NOT NULL,
  `price` int NOT NULL,
  PRIMARY KEY (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;

CREATE TABLE IF NOT EXISTS `increase_order` (
  `id` int NOT NULL AUTO_INCREMENT,
  `userid` varchar(30) NOT NULL,
  `server_id` int NOT NULL,
  `inbound_id` int NOT NULL,
  `remark` varchar(100) NOT NULL,
  `amount` int NOT NULL,
  `date` varchar(30) NOT NULL,
  PRIMARY KEY (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;

CREATE TABLE IF NOT EXISTS `increase_plan` (
  `id` int NOT NULL AUTO_INCREMENT,
  `volume` float NOT NULL,
  `price` int NOT NULL,
  PRIMARY KEY (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;

CREATE TABLE IF NOT EXISTS `kzm_auto_receipt_events` (
`pay_id` int NOT NULL,
  `source_chat` varchar(40) NOT NULL,
  `source_message` varchar(40) NOT NULL,
  `photo_file` varchar(512) DEFAULT NULL,
  `outcome` varchar(32) NOT NULL DEFAULT 'processing',
  `report_text` text,
  `delivery_json` text,
  `receipt_marked` tinyint NOT NULL DEFAULT '0',
  `attempts` int NOT NULL DEFAULT '0',
  `next_attempt` bigint NOT NULL DEFAULT '0',
  `completed` tinyint NOT NULL DEFAULT '0',
  `created_at` timestamp NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`pay_id`),
  KEY `pending_notices` (`completed`,`next_attempt`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;

CREATE TABLE IF NOT EXISTS `kzm_broadcast_jobs` (
`job_id` int NOT NULL,
  `started_at` bigint UNSIGNED NOT NULL,
  `finished_at` bigint UNSIGNED DEFAULT NULL,
  `not_before` bigint UNSIGNED NOT NULL DEFAULT '0',
  `start_reported` tinyint NOT NULL DEFAULT '0',
  `stop_reason` varchar(32) NOT NULL DEFAULT '',
  `legacy_offset` int UNSIGNED NOT NULL DEFAULT '0',
  `report_attempts` int UNSIGNED NOT NULL DEFAULT '0',
  PRIMARY KEY (`job_id`),
  KEY `finished_at` (`finished_at`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;

CREATE TABLE IF NOT EXISTS `kzm_broadcast_recipients` (
`job_id` int NOT NULL,
  `userid` bigint UNSIGNED NOT NULL,
  `status` enum('pending','sending','sent','blocked','failed','unknown') NOT NULL DEFAULT 'pending',
  `attempts` int UNSIGNED NOT NULL DEFAULT '0',
  `error_code` int NOT NULL DEFAULT '0',
  `user_deleted` tinyint UNSIGNED NOT NULL DEFAULT '0',
  PRIMARY KEY (`job_id`,`userid`),
  KEY `next_recipient` (`job_id`,`status`,`userid`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;

CREATE TABLE IF NOT EXISTS `kzm_daily_revenue_report` (
`report_date` date NOT NULL,
  `status` varchar(16) NOT NULL,
  PRIMARY KEY (`report_date`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;

CREATE TABLE IF NOT EXISTS `kzm_digital_config` (
`id` tinyint NOT NULL,
  `source` varchar(16) NOT NULL DEFAULT 'manual',
  `api_key` varchar(255) NOT NULL DEFAULT '',
  `rate` int UNSIGNED NOT NULL DEFAULT '0',
  `rate_source` varchar(16) NOT NULL DEFAULT '',
  `checked_at` bigint UNSIGNED NOT NULL DEFAULT '0',
  `source_at` bigint UNSIGNED NOT NULL DEFAULT '0',
  `last_attempt` bigint UNSIGNED NOT NULL DEFAULT '0',
  `last_status` varchar(24) NOT NULL DEFAULT 'not_configured',
  PRIMARY KEY (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;

CREATE TABLE IF NOT EXISTS `kzm_digital_orders` (
`pay_id` int NOT NULL,
  `update_id` bigint UNSIGNED NOT NULL,
  `catalog_id` int UNSIGNED NOT NULL,
  `category` varchar(20) NOT NULL,
  `title` varchar(100) NOT NULL,
  `usd_cents` int UNSIGNED NOT NULL,
  `usd_rate` int UNSIGNED NOT NULL,
  `rate_source` varchar(16) NOT NULL,
  `initial_net` int UNSIGNED NOT NULL,
  `expires_at` bigint UNSIGNED NOT NULL,
  `card_issued_at` bigint UNSIGNED NOT NULL DEFAULT '0',
  `status` varchar(24) NOT NULL DEFAULT 'awaiting_payment',
  `receipt_hash` char(64) CHARACTER SET ascii COLLATE ascii_bin DEFAULT NULL,
  `paid_at` datetime DEFAULT NULL,
  `created_at` timestamp NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`pay_id`),
  UNIQUE KEY `update_id` (`update_id`),
  UNIQUE KEY `receipt_hash` (`receipt_hash`),
  KEY `order_status` (`status`,`pay_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;

CREATE TABLE IF NOT EXISTS `kzm_digital_plans` (
  `id` int UNSIGNED NOT NULL AUTO_INCREMENT,
  `category` varchar(20) NOT NULL,
  `title` varchar(100) NOT NULL,
  `usd_cents` int UNSIGNED NOT NULL,
  `active` tinyint NOT NULL DEFAULT '1',
  `revision` int UNSIGNED NOT NULL DEFAULT '1',
  PRIMARY KEY (`id`),
  KEY `category_active` (`category`,`active`,`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;

CREATE TABLE IF NOT EXISTS `kzm_payment_log` (
`pay_id` int NOT NULL,
  `hash_id` varchar(1000) NOT NULL,
  `user_id` varchar(40) NOT NULL,
  `actor_id` varchar(40) NOT NULL,
  `method` varchar(16) NOT NULL,
  `amount` bigint NOT NULL,
  `wallet_before` bigint NOT NULL,
  `stage` varchar(32) NOT NULL,
  `previous_state` varchar(32) NOT NULL,
  `detail` text,
  `report_status` varchar(16) NOT NULL DEFAULT 'pending',
  `created_at` timestamp NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `updated_at` timestamp NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`pay_id`),
  KEY `kzm_stage` (`stage`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;

CREATE TABLE IF NOT EXISTS `kzm_referral_rewards` (
`pay_id` int NOT NULL,
  `buyer_id` varchar(40) NOT NULL,
  `inviter_id` varchar(40) NOT NULL,
  `payment_type` varchar(100) NOT NULL,
  `purchase_amount` bigint NOT NULL,
  `reward_amount` bigint NOT NULL,
  `stage` varchar(24) NOT NULL DEFAULT 'pending',
  `wallet_after` bigint DEFAULT NULL,
  `created_at` timestamp NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `credited_at` datetime DEFAULT NULL,
  `inviter_notified` tinyint NOT NULL DEFAULT '0',
  `owner_notified` tinyint NOT NULL DEFAULT '0',
  `next_attempt` bigint NOT NULL DEFAULT '0',
  `attempts` int NOT NULL DEFAULT '0',
  PRIMARY KEY (`pay_id`),
  KEY `kzm_referral_inviter` (`inviter_id`,`credited_at`),
  KEY `kzm_referral_notice` (`stage`,`next_attempt`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;

CREATE TABLE IF NOT EXISTS `kzm_reward_audit` (
  `id` bigint UNSIGNED NOT NULL AUTO_INCREMENT,
  `actor_id` varchar(40) COLLATE utf8mb4_persian_ci NOT NULL,
  `action_name` varchar(40) COLLATE utf8mb4_persian_ci NOT NULL,
  `detail` varchar(1000) COLLATE utf8mb4_persian_ci NOT NULL,
  `created_at` datetime NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_persian_ci;

CREATE TABLE IF NOT EXISTS `kzm_reward_plan_caps` (
`plan_id` int NOT NULL,
  `cap` tinyint UNSIGNED NOT NULL,
  PRIMARY KEY (`plan_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_persian_ci;

CREATE TABLE IF NOT EXISTS `kzm_reward_sales` (
`pay_id` int NOT NULL,
  `user_id` varchar(40) COLLATE utf8mb4_persian_ci NOT NULL,
  `kind` varchar(16) COLLATE utf8mb4_persian_ci NOT NULL,
  `is_agent` tinyint UNSIGNED NOT NULL DEFAULT '0',
  `gross` bigint UNSIGNED DEFAULT NULL,
  `amount` bigint UNSIGNED NOT NULL,
  `actual_cost` bigint UNSIGNED DEFAULT NULL,
  `completed_at` datetime NOT NULL,
  `voided_at` datetime DEFAULT NULL,
  `voided_by` varchar(40) COLLATE utf8mb4_persian_ci DEFAULT NULL,
  PRIMARY KEY (`pay_id`),
  KEY `kzm_reward_user_time` (`user_id`,`completed_at`),
  KEY `kzm_reward_time` (`completed_at`,`user_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_persian_ci;

CREATE TABLE IF NOT EXISTS `kzm_reward_settings` (
`id` tinyint UNSIGNED NOT NULL,
  `customer_enabled` tinyint UNSIGNED NOT NULL DEFAULT '1',
  `agent_enabled` tinyint UNSIGNED NOT NULL DEFAULT '1',
  `window_days` smallint UNSIGNED NOT NULL DEFAULT '30',
  `customer_step` tinyint UNSIGNED NOT NULL DEFAULT '5',
  `extra_step` tinyint UNSIGNED NOT NULL DEFAULT '2',
  `customer_cap` tinyint UNSIGNED NOT NULL DEFAULT '40',
  `agent_base` tinyint UNSIGNED NOT NULL DEFAULT '25',
  `agent_step` tinyint UNSIGNED NOT NULL DEFAULT '5',
  `agent_cap` tinyint UNSIGNED NOT NULL DEFAULT '30',
  `min_amount` bigint UNSIGNED NOT NULL DEFAULT '0',
  `tier1` bigint UNSIGNED NOT NULL DEFAULT '1000000',
  `tier2` bigint UNSIGNED NOT NULL DEFAULT '3000000',
  `tier3` bigint UNSIGNED NOT NULL DEFAULT '5000000',
  `tier4` bigint UNSIGNED NOT NULL DEFAULT '10000000',
  `tier5` bigint UNSIGNED NOT NULL DEFAULT '20000000',
  `customer_unit` bigint UNSIGNED NOT NULL DEFAULT '100000',
  `customer_window_days` smallint UNSIGNED NOT NULL DEFAULT '30',
  PRIMARY KEY (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_persian_ci;

CREATE TABLE IF NOT EXISTS `kzm_wallet_events` (
`update_id` bigint NOT NULL,
  `actor_id` varchar(40) NOT NULL,
  `user_id` varchar(40) NOT NULL,
  `amount` bigint NOT NULL,
  `kind` varchar(20) NOT NULL,
  `created_at` timestamp NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`update_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;

CREATE TABLE IF NOT EXISTS `kzm_warn_state` (
`order_id` bigint UNSIGNED NOT NULL,
  `identity_hash` char(64) NOT NULL,
  `state_json` longtext NOT NULL,
  `deleted_at` bigint UNSIGNED NOT NULL DEFAULT '0',
  `notify_pending` tinyint UNSIGNED NOT NULL DEFAULT '0',
  `updated_at` timestamp NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`order_id`),
  KEY `pending_updated` (`notify_pending`,`updated_at`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;

CREATE TABLE IF NOT EXISTS `needed_sofwares` (
  `id` int NOT NULL AUTO_INCREMENT,
  `title` varchar(100) CHARACTER SET utf8mb4 COLLATE utf8mb4_bin NOT NULL,
  `link` varchar(250) NOT NULL,
  `status` int NOT NULL DEFAULT '1',
  PRIMARY KEY (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;

CREATE TABLE IF NOT EXISTS `orders_list` (
  `id` int NOT NULL AUTO_INCREMENT,
  `userid` varchar(30) CHARACTER SET utf8mb4 COLLATE utf8mb4_persian_ci NOT NULL,
  `token` varchar(1000) CHARACTER SET utf8mb4 COLLATE utf8mb4_persian_ci NOT NULL,
  `transid` varchar(150) CHARACTER SET utf8mb4 COLLATE utf8mb4_persian_ci NOT NULL,
  `fileid` int NOT NULL,
  `server_id` int NOT NULL,
  `inbound_id` int NOT NULL DEFAULT '0',
  `remark` varchar(100) CHARACTER SET utf8mb4 COLLATE utf8mb4_persian_ci NOT NULL,
  `uuid` text CHARACTER SET utf8mb4 COLLATE utf8mb4_persian_ci,
  `protocol` varchar(20) CHARACTER SET utf8mb4 COLLATE utf8mb4_persian_ci NOT NULL,
  `expire_date` int NOT NULL,
  `link` text CHARACTER SET utf8mb4 COLLATE utf8mb4_persian_ci NOT NULL,
  `amount` int NOT NULL,
  `status` int NOT NULL,
  `date` varchar(50) CHARACTER SET utf8mb4 COLLATE utf8mb4_persian_ci NOT NULL,
  `notif` int DEFAULT '0',
  `agent_bought` int NOT NULL DEFAULT '0',
  PRIMARY KEY (`id`),
  KEY `kzm_order_user_status_id` (`userid`,`status`,`id`),
  KEY `kzm_order_status_id` (`status`,`id`),
  KEY `kzm_order_file_status` (`fileid`,`status`),
  KEY `kzm_order_uuid` (`uuid`(64)),
  KEY `kzm_order_remark_status` (`remark`,`status`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_persian_ci;

CREATE TABLE IF NOT EXISTS `pays` (
  `id` int NOT NULL AUTO_INCREMENT,
  `hash_id` varchar(1000) NOT NULL,
  `description` varchar(5000) CHARACTER SET utf8mb4 COLLATE utf8mb4_bin DEFAULT NULL,
  `user_id` bigint NOT NULL,
  `type` varchar(100) DEFAULT NULL,
  `plan_id` int DEFAULT NULL,
  `volume` int DEFAULT NULL,
  `day` int DEFAULT NULL,
  `price` int NOT NULL,
  `request_date` int NOT NULL,
  `receipt_sent_at` bigint UNSIGNED DEFAULT NULL,
  `state` varchar(255) NOT NULL,
  `agent_bought` int NOT NULL DEFAULT '0',
  `agent_count` int NOT NULL DEFAULT '0',
  `message_id` bigint DEFAULT NULL,
  `chat_id` bigint DEFAULT NULL,
  `kzm_reward_gross` bigint UNSIGNED DEFAULT NULL,
  PRIMARY KEY (`id`),
  KEY `kzm_hash_idx` (`hash_id`(64)),
  KEY `kzm_pay_state_date` (`state`,`request_date`),
  KEY `kzm_pay_user_state_type` (`user_id`,`state`,`type`),
  KEY `kzm_pay_receipt_message` (`chat_id`,`message_id`,`state`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;

CREATE TABLE IF NOT EXISTS `send_list` (
  `id` int NOT NULL AUTO_INCREMENT,
  `offset` int NOT NULL DEFAULT '0',
  `type` varchar(20) NOT NULL,
  `text` text CHARACTER SET utf8mb4 COLLATE utf8mb4_bin,
  `chat_id` bigint DEFAULT NULL,
  `message_id` int DEFAULT NULL,
  `file_id` varchar(500) DEFAULT NULL,
  `state` int NOT NULL DEFAULT '0',
  PRIMARY KEY (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;

CREATE TABLE IF NOT EXISTS `server_categories` (
  `id` int NOT NULL AUTO_INCREMENT,
  `title` varchar(50) CHARACTER SET utf8mb4 COLLATE utf8mb4_persian_ci NOT NULL,
  `parent` int NOT NULL DEFAULT '0',
  `step` int NOT NULL,
  `active` int NOT NULL DEFAULT '0',
  PRIMARY KEY (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_persian_ci;

CREATE TABLE IF NOT EXISTS `server_config` (
  `id` int NOT NULL AUTO_INCREMENT,
  `panel_url` varchar(254) NOT NULL,
  `type` varchar(100) DEFAULT NULL,
  `username` varchar(100) NOT NULL,
  `password` varchar(100) NOT NULL,
  PRIMARY KEY (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=latin1;

CREATE TABLE IF NOT EXISTS `server_info` (
  `id` int NOT NULL AUTO_INCREMENT,
  `title` varchar(200) CHARACTER SET utf8mb4 COLLATE utf8mb4_bin NOT NULL,
  `ucount` varchar(20) CHARACTER SET latin1 COLLATE latin1_swedish_ci NOT NULL,
  `remark` varchar(100) CHARACTER SET utf8mb4 COLLATE utf8mb4_persian_ci NOT NULL,
  `flag` varchar(100) CHARACTER SET utf8mb4 COLLATE utf8mb4_persian_ci NOT NULL,
  `active` int NOT NULL DEFAULT '0',
  `state` int NOT NULL DEFAULT '1',
  PRIMARY KEY (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_persian_ci;

CREATE TABLE IF NOT EXISTS `server_plans` (
  `id` int NOT NULL AUTO_INCREMENT,
  `catid` int NOT NULL,
  `server_id` int NOT NULL,
  `inbound_id` int NOT NULL DEFAULT '0',
  `title` varchar(150) CHARACTER SET utf8mb4 COLLATE utf8mb4_persian_ci NOT NULL,
  `protocol` varchar(100) CHARACTER SET utf8mb4 COLLATE utf8mb4_persian_ci NOT NULL,
  `days` float NOT NULL,
  `volume` float NOT NULL,
  `price` int NOT NULL,
  `descr` text CHARACTER SET utf8mb4 COLLATE utf8mb4_persian_ci NOT NULL,
  `active` int NOT NULL DEFAULT '0',
  `step` int NOT NULL,
  `date` varchar(50) CHARACTER SET utf8mb4 COLLATE utf8mb4_persian_ci NOT NULL,
  `custom_sni` varchar(500) CHARACTER SET utf8mb4 COLLATE utf8mb4_persian_ci DEFAULT NULL,
  PRIMARY KEY (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_persian_ci;

CREATE TABLE IF NOT EXISTS `setting` (
  `id` int NOT NULL AUTO_INCREMENT,
  `type` varchar(5000) CHARACTER SET utf8mb4 COLLATE utf8mb4_bin NOT NULL,
  `value` text CHARACTER SET utf8mb4 COLLATE utf8mb4_bin NOT NULL,
  PRIMARY KEY (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;

CREATE TABLE IF NOT EXISTS `users` (
  `id` int NOT NULL AUTO_INCREMENT,
  `allowed` tinyint NOT NULL DEFAULT '0',
  `userid` varchar(40) CHARACTER SET utf8mb4 COLLATE utf8mb4_persian_ci NOT NULL,
  `name` varchar(100) CHARACTER SET utf8mb4 COLLATE utf8mb4_persian_ci NOT NULL,
  `username` varchar(100) CHARACTER SET utf8mb4 COLLATE utf8mb4_persian_ci NOT NULL,
  `refcode` varchar(50) CHARACTER SET utf8mb4 COLLATE utf8mb4_persian_ci NOT NULL,
  `wallet` int NOT NULL DEFAULT '0',
  `date` varchar(50) CHARACTER SET utf8mb4 COLLATE utf8mb4_persian_ci NOT NULL,
  `phone` varchar(15) CHARACTER SET utf8mb4 COLLATE utf8mb4_persian_ci DEFAULT NULL,
  `refered_by` bigint DEFAULT NULL,
  `step` varchar(1000) CHARACTER SET utf8mb4 COLLATE utf8mb4_general_ci NOT NULL DEFAULT 'none',
  `freetrial` varchar(10) CHARACTER SET utf8mb4 COLLATE utf8mb4_persian_ci DEFAULT NULL,
  `isAdmin` tinyint(1) NOT NULL DEFAULT '0',
  `first_start` varchar(10) CHARACTER SET utf8mb4 COLLATE utf8mb4_persian_ci DEFAULT NULL,
  `temp` text CHARACTER SET utf8mb4 COLLATE utf8mb4_bin,
  `is_agent` int NOT NULL DEFAULT '0',
  `discount_percent` varchar(1000) CHARACTER SET utf8mb4 COLLATE utf8mb4_bin DEFAULT NULL,
  `agent_date` int NOT NULL DEFAULT '0',
  `spam_info` varchar(500) CHARACTER SET utf8mb4 COLLATE utf8mb4_persian_ci DEFAULT NULL,
  PRIMARY KEY (`id`),
  KEY `kzm_userid_idx` (`userid`),
  KEY `kzm_user_referrer` (`refered_by`,`userid`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_persian_ci;

CREATE TABLE IF NOT EXISTS kzm_gift_attempt (job_id BIGINT NOT NULL,order_id BIGINT NOT NULL,status VARCHAR(20) NOT NULL,updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,PRIMARY KEY(job_id,order_id)) ENGINE=InnoDB;


DROP PROCEDURE IF EXISTS midgard_drop_column;
DROP PROCEDURE IF EXISTS midgard_add_column;
DROP PROCEDURE IF EXISTS midgard_migrate;
DELIMITER $$
CREATE PROCEDURE midgard_drop_column(IN t VARCHAR(64), IN c VARCHAR(64))
BEGIN
  IF EXISTS(SELECT 1 FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME=t AND COLUMN_NAME=c) THEN
    SET @midgard_sql=CONCAT('ALTER TABLE ',CHAR(96),t,CHAR(96),' DROP COLUMN ',CHAR(96),c,CHAR(96));
    PREPARE midgard_stmt FROM @midgard_sql; EXECUTE midgard_stmt; DEALLOCATE PREPARE midgard_stmt;
  END IF;
END$$
CREATE PROCEDURE midgard_add_column(IN t VARCHAR(64), IN c VARCHAR(64), IN definition TEXT)
BEGIN
  IF NOT EXISTS(SELECT 1 FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME=t AND COLUMN_NAME=c) THEN
    SET @midgard_sql=CONCAT('ALTER TABLE ',CHAR(96),t,CHAR(96),' ADD COLUMN ',CHAR(96),c,CHAR(96),' ',definition);
    PREPARE midgard_stmt FROM @midgard_sql; EXECUTE midgard_stmt; DEALLOCATE PREPARE midgard_stmt;
  END IF;
END$$
CREATE PROCEDURE midgard_migrate()
BEGIN
  DECLARE done INT DEFAULT 0;
  DECLARE table_name_var VARCHAR(64);
  DECLARE engines CURSOR FOR SELECT TABLE_NAME FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND TABLE_TYPE='BASE TABLE' AND ENGINE<>'InnoDB' AND TABLE_NAME IN ('appleid_orders','discounts','gift_list','increase_day','increase_order','increase_plan','kzm_auto_receipt_events','kzm_broadcast_jobs','kzm_broadcast_recipients','kzm_daily_revenue_report','kzm_digital_config','kzm_digital_orders','kzm_digital_plans','kzm_payment_log','kzm_referral_rewards','kzm_reward_audit','kzm_reward_plan_caps','kzm_reward_sales','kzm_reward_settings','kzm_wallet_events','kzm_warn_state','needed_sofwares','orders_list','pays','send_list','server_categories','server_config','server_info','server_plans','setting','users');
  DECLARE CONTINUE HANDLER FOR NOT FOUND SET done=1;
  DECLARE EXIT HANDLER FOR SQLEXCEPTION BEGIN ROLLBACK; RESIGNAL; END;
  -- A live payment must not be interrupted. Pending invoices are not deleted.
  IF EXISTS(SELECT 1 FROM pays WHERE state IN ('processing','sending_receipt')) THEN
    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='Payment in progress; wait for settlement or reconcile before migration';
  END IF;
  -- Do not risk converting a schema that has no surviving Marzban configuration but has service data.
  IF EXISTS(SELECT 1 FROM orders_list) AND NOT EXISTS(SELECT 1 FROM server_config WHERE type='marzban') THEN
    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='No Marzban server found; migration stopped';
  END IF;
  OPEN engines;
  engine_loop: LOOP
    FETCH engines INTO table_name_var;
    IF done=1 THEN LEAVE engine_loop; END IF;
    SET @midgard_sql=CONCAT('ALTER TABLE ',CHAR(96),table_name_var,CHAR(96),' ENGINE=InnoDB');
    PREPARE midgard_stmt FROM @midgard_sql; EXECUTE midgard_stmt; DEALLOCATE PREPARE midgard_stmt;
  END LOOP;
  CLOSE engines;
  -- Identify only non-Marzban orders plus the twelve explicitly authorized orphan IDs.
  DROP TEMPORARY TABLE IF EXISTS midgard_removed_orders;
  CREATE TEMPORARY TABLE midgard_removed_orders(id BIGINT PRIMARY KEY);
  INSERT INTO midgard_removed_orders SELECT o.id FROM orders_list o LEFT JOIN server_config c ON c.id=o.server_id
    WHERE (c.id IS NOT NULL AND COALESCE(c.type,'')<>'marzban') OR (c.id IS NULL AND ((o.id=14900 AND o.server_id=5) OR (o.id=14950 AND o.server_id=5) OR (o.id=15294 AND o.server_id=5) OR (o.id=14793 AND o.server_id=507) OR (o.id=14810 AND o.server_id=5) OR (o.id=15191 AND o.server_id=5) OR (o.id=14866 AND o.server_id=5) OR (o.id=15089 AND o.server_id=5) OR (o.id=15494 AND o.server_id=5) OR (o.id=15227 AND o.server_id=5) OR (o.id=15349 AND o.server_id=5) OR (o.id=15381 AND o.server_id=5)));
  SELECT COUNT(*) AS local_orders_to_remove FROM midgard_removed_orders;
  START TRANSACTION;
  DELETE w FROM kzm_warn_state w JOIN midgard_removed_orders d ON w.order_id=d.id;
  DELETE o FROM orders_list o JOIN midgard_removed_orders d ON o.id=d.id;
  DELETE p FROM server_plans p JOIN server_config c ON p.server_id=c.id WHERE COALESCE(c.type,'')<>'marzban';
  SELECT ROW_COUNT() AS legacy_plans_removed;
  DELETE i FROM server_info i JOIN server_config c ON c.id=i.id WHERE COALESCE(c.type,'')<>'marzban';
  DELETE FROM server_config WHERE COALESCE(type,'')<>'marzban';
  DELETE FROM setting WHERE type='TICKETS_CATEGORY';
  UPDATE users SET step='none',temp=NULL WHERE step REGEXP '^(newTicket_|sendTicket_|sendMsg_|answer_|addTicketCategory$|addNewRahgozarPlan$|addNewPlan$|changeCustomPort|changeCustomPath|changeCustomSni|changesServerIp|addServerIp|addServerSni|addServerHeaderType|addServerRequestHeader|addServerResponseHeader|addServerSecurity|addServerTlsSetting|editsServer)';
  -- Retired UI options only; do not update card, support, channels, partner or loyalty settings.
  UPDATE setting SET value=JSON_REMOVE(value,'$.sharedExistence','$.switchLocationState','$.changeProtocolState','$.updateConnectionState') WHERE type='BOT_STATES' AND JSON_VALID(value);
  COMMIT;
  DROP TEMPORARY TABLE midgard_removed_orders;
  CALL midgard_drop_column('appleid_orders','birth_date');
  CALL midgard_drop_column('appleid_orders','contact_email');
  CALL midgard_drop_column('appleid_orders','contact_name');
  CALL midgard_drop_column('appleid_orders','customer_note');
  CALL midgard_drop_column('gift_list','server_offset');
  CALL midgard_drop_column('orders_list','rahgozar');
  IF EXISTS(SELECT 1 FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='pays' AND COLUMN_NAME='payid') THEN
    SET @midgard_nonempty=0; SET @midgard_sql='SELECT COUNT(*) INTO @midgard_nonempty FROM pays WHERE COALESCE(payid,'''')<>''''';
    PREPARE midgard_stmt FROM @midgard_sql; EXECUTE midgard_stmt; DEALLOCATE PREPARE midgard_stmt;
    IF @midgard_nonempty=0 THEN CALL midgard_drop_column('pays','payid'); ELSE SELECT 'payid retained to preserve historical payment data' AS notice; END IF;
  END IF;
  IF EXISTS(SELECT 1 FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='pays' AND COLUMN_NAME='tron_price') THEN
    SET @midgard_nonempty=0; SET @midgard_sql='SELECT COUNT(*) INTO @midgard_nonempty FROM pays WHERE tron_price<>0';
    PREPARE midgard_stmt FROM @midgard_sql; EXECUTE midgard_stmt; DEALLOCATE PREPARE midgard_stmt;
    IF @midgard_nonempty=0 THEN CALL midgard_drop_column('pays','tron_price'); ELSE SELECT 'tron_price retained to preserve historical payment data' AS notice; END IF;
  END IF;
  CALL midgard_drop_column('server_config','header_type');
  CALL midgard_drop_column('server_config','ip');
  CALL midgard_drop_column('server_config','port_type');
  CALL midgard_drop_column('server_config','reality');
  CALL midgard_drop_column('server_config','request_header');
  CALL midgard_drop_column('server_config','response_header');
  CALL midgard_drop_column('server_config','security');
  CALL midgard_drop_column('server_config','sni');
  CALL midgard_drop_column('server_config','tlsSettings');
  CALL midgard_drop_column('server_categories','server_id');
  CALL midgard_drop_column('server_plans','acount');
  CALL midgard_drop_column('server_plans','custom_path');
  CALL midgard_drop_column('server_plans','custom_port');
  CALL midgard_drop_column('server_plans','dest');
  CALL midgard_drop_column('server_plans','fileid');
  CALL midgard_drop_column('server_plans','flow');
  CALL midgard_drop_column('server_plans','limitip');
  CALL midgard_drop_column('server_plans','pic');
  CALL midgard_drop_column('server_plans','rahgozar');
  CALL midgard_drop_column('server_plans','serverNames');
  CALL midgard_drop_column('server_plans','spiderX');
  CALL midgard_drop_column('server_plans','type');
  CALL midgard_add_column('pays','receipt_sent_at','BIGINT UNSIGNED NULL DEFAULT NULL');
  CALL midgard_add_column('pays','kzm_reward_gross','BIGINT UNSIGNED NULL DEFAULT NULL');
  CALL midgard_add_column('pays','message_id','BIGINT NULL DEFAULT NULL');
  CALL midgard_add_column('pays','chat_id','BIGINT NULL DEFAULT NULL');
  CALL midgard_add_column('gift_list','kzm_ready','TINYINT NOT NULL DEFAULT 0');
  CALL midgard_add_column('gift_list','kzm_max_order_id','BIGINT UNSIGNED NOT NULL DEFAULT 0');
  CALL midgard_add_column('kzm_reward_settings','customer_unit','BIGINT UNSIGNED NOT NULL DEFAULT 100000');
  CALL midgard_add_column('kzm_reward_settings','customer_window_days','SMALLINT UNSIGNED NOT NULL DEFAULT 30');
  CALL midgard_add_column('appleid_orders','order_archived_at','DATETIME NULL');
  CALL midgard_add_column('appleid_orders','payment_archived_at','DATETIME NULL');
  CALL midgard_add_column('kzm_broadcast_recipients','user_deleted','TINYINT UNSIGNED NOT NULL DEFAULT 0');
  CALL midgard_add_column('users','allowed','TINYINT NOT NULL DEFAULT 0');
  DROP TABLE IF EXISTS admins, appleid_stock, black_list, chats, chats_info, servers;
  INSERT IGNORE INTO kzm_reward_settings(id) VALUES(1);
  SELECT COUNT(*) AS remaining_local_orders FROM orders_list;
  SELECT COUNT(*) AS remaining_marzban_servers FROM server_config WHERE type='marzban';
  SELECT COUNT(*) AS remaining_non_marzban_servers FROM server_config WHERE COALESCE(type,'')<>'marzban';
END$$
DELIMITER ;
CALL midgard_migrate();
DROP PROCEDURE midgard_migrate;
DROP PROCEDURE midgard_drop_column;
DROP PROCEDURE midgard_add_column;
