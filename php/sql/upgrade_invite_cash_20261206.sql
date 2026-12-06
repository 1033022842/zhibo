-- =====================================================================
-- 邀请返佣「现金账户」+ 自助提现（kiss 首发，其余站点保持代币口径）
-- 幂等：可重复执行。MySQL 8.0 / MariaDB 均适用。
-- 执行示例：mysql -h127.0.0.1 -uroot -p'<pwd>' live_platform < upgrade_invite_cash_20261206.sql
-- =====================================================================

-- 1) 用户返佣口径：token（默认，行为与升级前一致） / cash
SET @has_col := (
  SELECT COUNT(*) FROM information_schema.COLUMNS
  WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'lp_user' AND COLUMN_NAME = 'invite_payout_mode'
);
SET @ddl := IF(@has_col = 0,
  'ALTER TABLE `lp_user` ADD COLUMN `invite_payout_mode` VARCHAR(10) NOT NULL DEFAULT ''token'' COMMENT ''返佣口径 token/cash'' AFTER `invite_recharge_rate`',
  'SELECT 1');
PREPARE stmt FROM @ddl; EXECUTE stmt; DEALLOCATE PREPARE stmt;

-- 2) 佣金流水补齐资产维度
SET @has_col := (
  SELECT COUNT(*) FROM information_schema.COLUMNS
  WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'lp_invite_commission' AND COLUMN_NAME = 'asset'
);
SET @ddl := IF(@has_col = 0,
  'ALTER TABLE `lp_invite_commission` ADD COLUMN `asset` VARCHAR(10) NOT NULL DEFAULT ''token'' COMMENT ''token/cash'' AFTER `rate`',
  'SELECT 1');
PREPARE stmt FROM @ddl; EXECUTE stmt; DEALLOCATE PREPARE stmt;

SET @has_col := (
  SELECT COUNT(*) FROM information_schema.COLUMNS
  WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'lp_invite_commission' AND COLUMN_NAME = 'cash_usd'
);
SET @ddl := IF(@has_col = 0,
  'ALTER TABLE `lp_invite_commission` ADD COLUMN `cash_usd` DECIMAL(12,2) NOT NULL DEFAULT 0.00 COMMENT ''现金佣金 USD'' AFTER `tokens`',
  'SELECT 1');
PREPARE stmt FROM @ddl; EXECUTE stmt; DEALLOCATE PREPARE stmt;

-- 3) 现金账户（一人一行）
CREATE TABLE IF NOT EXISTS `lp_invite_cash_account` (
  `user_id`       INT UNSIGNED NOT NULL COMMENT '邀请人 user_id',
  `balance_usd`   DECIMAL(12,2) NOT NULL DEFAULT 0.00 COMMENT '可用余额 USD',
  `frozen_usd`    DECIMAL(12,2) NOT NULL DEFAULT 0.00 COMMENT '提现冻结 USD',
  `total_in_usd`  DECIMAL(12,2) NOT NULL DEFAULT 0.00 COMMENT '累计入账 USD',
  `total_out_usd` DECIMAL(12,2) NOT NULL DEFAULT 0.00 COMMENT '累计提现 USD',
  `created_at`    DATETIME NOT NULL,
  `updated_at`    DATETIME NOT NULL,
  PRIMARY KEY (`user_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COMMENT='邀请返佣现金账户';

-- 4) 现金流水
CREATE TABLE IF NOT EXISTS `lp_invite_cash_ledger` (
  `id`             BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `user_id`        INT UNSIGNED NOT NULL,
  `direction`      TINYINT NOT NULL DEFAULT 1 COMMENT '1 收入 -1 支出',
  `amount_usd`     DECIMAL(12,2) NOT NULL DEFAULT 0.00,
  `balance_before` DECIMAL(12,2) NOT NULL DEFAULT 0.00,
  `balance_after`  DECIMAL(12,2) NOT NULL DEFAULT 0.00,
  `biz_type`       VARCHAR(40) NOT NULL DEFAULT '' COMMENT 'commission/convert/withdraw_freeze/withdraw_refund/withdraw_paid/reverse',
  `biz_id`         INT UNSIGNED NOT NULL DEFAULT 0,
  `remark`         VARCHAR(200) NOT NULL DEFAULT '',
  `created_at`     DATETIME NOT NULL,
  PRIMARY KEY (`id`),
  KEY `idx_user` (`user_id`, `id`),
  KEY `idx_biz` (`biz_type`, `biz_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COMMENT='邀请返佣现金流水';

-- 5) 现金提现申请（人工审核 + 人工链上打款）
CREATE TABLE IF NOT EXISTS `lp_cash_withdrawal` (
  `id`            INT UNSIGNED NOT NULL AUTO_INCREMENT,
  `order_no`      VARCHAR(32) NOT NULL COMMENT '提现单号 CW...',
  `user_id`       INT UNSIGNED NOT NULL,
  `usd_amount`    DECIMAL(12,2) NOT NULL DEFAULT 0.00,
  `network`       VARCHAR(16) NOT NULL DEFAULT 'TRC20',
  `address`       VARCHAR(180) NOT NULL DEFAULT '',
  `status`        TINYINT NOT NULL DEFAULT 0 COMMENT '0 待审核 1 已打款 2 已拒绝',
  `tx_hash`       VARCHAR(180) NOT NULL DEFAULT '',
  `admin_id`      INT UNSIGNED NOT NULL DEFAULT 0,
  `reject_reason` VARCHAR(180) NOT NULL DEFAULT '',
  `paid_at`       DATETIME NULL DEFAULT NULL,
  `created_at`    DATETIME NOT NULL,
  `updated_at`    DATETIME NOT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uk_order_no` (`order_no`),
  KEY `idx_user` (`user_id`, `id`),
  KEY `idx_status` (`status`, `id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COMMENT='邀请返佣现金提现申请';

-- 6) 开关与参数（未配置时才写入，避免覆盖运营已调的值）
INSERT INTO `lp_platform_config` (`key`, `value`, `remark`)
SELECT 'invite_cash_enabled', '0', '邀请返佣现金账户开关：1 开 0 关（仅 kiss 先开）'
WHERE NOT EXISTS (SELECT 1 FROM `lp_platform_config` WHERE `key` = 'invite_cash_enabled');

INSERT INTO `lp_platform_config` (`key`, `value`, `remark`)
SELECT 'invite_cash_min_withdraw_usd', '100', '现金提现最低金额 USD'
WHERE NOT EXISTS (SELECT 1 FROM `lp_platform_config` WHERE `key` = 'invite_cash_min_withdraw_usd');

INSERT INTO `lp_platform_config` (`key`, `value`, `remark`)
SELECT 'invite_cash_payout_days', '7-15', '现金提现到账时间说明（页脚展示）'
WHERE NOT EXISTS (SELECT 1 FROM `lp_platform_config` WHERE `key` = 'invite_cash_payout_days');

INSERT INTO `lp_platform_config` (`key`, `value`, `remark`)
SELECT 'invite_cash_daily_limit', '3', '每人每天最多提交几笔提现申请'
WHERE NOT EXISTS (SELECT 1 FROM `lp_platform_config` WHERE `key` = 'invite_cash_daily_limit');

INSERT INTO `lp_platform_config` (`key`, `value`, `remark`)
SELECT 'invite_cash_fee_rate', '0', '现金提现手续费率 0~1（0 表示不收费）'
WHERE NOT EXISTS (SELECT 1 FROM `lp_platform_config` WHERE `key` = 'invite_cash_fee_rate');
