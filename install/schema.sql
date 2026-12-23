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

-- Safe defaults only on fresh install. Existing rows are not overwritten.
INSERT INTO setting(type,value) SELECT 'BOT_STATES','{"requirePhone":"off","requireIranPhone":"off","sellState":"on","botState":"on","searchState":"on","rewaredTime":"3","cartToCartState":"on","walletState":"on","rewardChannel":"0","lockChannel":"0","renewAccountState":"on","increaseTimeState":"on","increaseVolumeState":"on","gbPrice":"0","dayPrice":"0","subLinkState":"on","plandelkhahState":"off","qrConfigState":"on","individualExistence":"off","renewConfigLinkState":"on","cartToCartAutoAcceptState":"off","appleStoreEnabled":"off","cartToCartAutoAcceptType":"2","agencyState":"off","cartToCartAutoAcceptTime":"10","agencyPlanDiscount":"off","updateConfigLinkState":"on","testAccount":"off","configLinkState":"on","remark":"manual","qrSubState":"on"}' WHERE NOT EXISTS (SELECT 1 FROM setting WHERE type='BOT_STATES');
INSERT INTO setting(type,value) SELECT 'PAYMENT_KEYS','{"bankAccount":"","holderName":""}' WHERE NOT EXISTS (SELECT 1 FROM setting WHERE type='PAYMENT_KEYS');
INSERT INTO setting(type,value) SELECT 'INVITE_BANNER_AMOUNT','0' WHERE NOT EXISTS (SELECT 1 FROM setting WHERE type='INVITE_BANNER_AMOUNT');
INSERT INTO setting(type,value) SELECT 'INVITE_BANNER_TEXT','{"type": "text", "text": "دوستان خود را به MIDGARD دعوت کنید.\\nLINK"}' WHERE NOT EXISTS (SELECT 1 FROM setting WHERE type='INVITE_BANNER_TEXT');
INSERT IGNORE INTO kzm_reward_settings(id) VALUES(1);

-- MIDGARD opt-in automatic renewal and traffic purchases.
CREATE TABLE IF NOT EXISTS kzm_auto_service (
    order_id INT NOT NULL PRIMARY KEY, identity_hash CHAR(64) NOT NULL,
    enabled TINYINT NOT NULL DEFAULT 0, due_at BIGINT NOT NULL DEFAULT 0,
    next_try BIGINT NOT NULL DEFAULT 0, last_notice BIGINT NOT NULL DEFAULT 0,
    notice_reason VARCHAR(32) NOT NULL DEFAULT '',
    KEY queue (enabled,due_at,next_try)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
CREATE TABLE IF NOT EXISTS kzm_auto_service_events (
    pay_id INT NOT NULL PRIMARY KEY, order_id INT NOT NULL, identity_hash CHAR(64) NOT NULL,
    remark VARCHAR(100) NOT NULL, kind VARCHAR(16) NOT NULL,
    target_expire BIGINT NOT NULL, target_limit BIGINT NOT NULL,
    wallet_after BIGINT NOT NULL, outcome VARCHAR(32) NOT NULL DEFAULT 'processing',
    customer_sent TINYINT NOT NULL DEFAULT 0, owner_sent TINYINT NOT NULL DEFAULT 0,
    next_notice BIGINT NOT NULL DEFAULT 0,
    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    KEY pending_notices (outcome,next_notice), KEY service_events (order_id,pay_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
