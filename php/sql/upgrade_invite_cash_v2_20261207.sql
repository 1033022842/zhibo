-- 2026-12-07 邀请奖励风控 v2：按首单金额比例、延迟可提、充值返佣上限
-- 幂等：所有 ALTER 都先查 information_schema

-- 1) 现金账户增加「待生效」余额
SET @sql = (SELECT IF(
  (SELECT COUNT(*) FROM information_schema.COLUMNS
    WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'lp_invite_cash_account' AND COLUMN_NAME = 'pending_usd') = 0,
  'ALTER TABLE `lp_invite_cash_account` ADD COLUMN `pending_usd` DECIMAL(12,2) NOT NULL DEFAULT 0.00 AFTER `frozen_usd`, ADD COLUMN `pending_due_at` DATETIME NULL DEFAULT NULL AFTER `total_out_usd`',
  'SELECT 1'));
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

-- 2) 邀请记录：奖励可提现时间
SET @sql = (SELECT IF(
  (SELECT COUNT(*) FROM information_schema.COLUMNS
    WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'lp_invite_record' AND COLUMN_NAME = 'reward_available_at') = 0,
  'ALTER TABLE `lp_invite_record` ADD COLUMN `reward_available_at` DATETIME NULL DEFAULT NULL AFTER `reward_at`',
  'SELECT 1'));
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

-- 3) 风控参数
INSERT INTO `lp_platform_config` (`key`, `value`, `remark`) VALUES
  ('invite_vip_reward_rate', '0.15', '邀请奖励：按被邀请人首单金额的比例（双边各一份）'),
  ('invite_vip_reward_cap', '100', '邀请奖励：单边代币上限'),
  ('invite_cash_hold_days', '7', '邀请奖励延迟可提天数（退款期）')
ON DUPLICATE KEY UPDATE `remark` = VALUES(`remark`);

SELECT 'done' AS result;
