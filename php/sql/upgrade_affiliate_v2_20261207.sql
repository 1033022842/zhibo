-- 2026-12-07 联盟计划 v2：Revenue Share / CPA + 计划快照 + 现金佣金延迟释放
-- 仅在 kisss.ai 执行；其他站点保持舊口径（affiliate_v2_enabled 默认 0）。
-- 幂等：所有 ALTER 先查 information_schema，可重复执行。

-- 1) 用户当前计划（只影响之后新绑定的好友）
SET @sql = (SELECT IF(
  (SELECT COUNT(*) FROM information_schema.COLUMNS
    WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'lp_user' AND COLUMN_NAME = 'affiliate_plan') = 0,
  'ALTER TABLE `lp_user` ADD COLUMN `affiliate_plan` VARCHAR(10) NOT NULL DEFAULT ''rs'' COMMENT ''rs=Revenue Share, cpa=首单固定佣金'' AFTER `invite_payout_mode`',
  'SELECT 1'));
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

-- 2) 绑定关系：锁定计划与比例，之后邀请人切换计划不追溯
SET @sql = (SELECT IF(
  (SELECT COUNT(*) FROM information_schema.COLUMNS
    WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'lp_invite_record' AND COLUMN_NAME = 'affiliate_plan') = 0,
  'ALTER TABLE `lp_invite_record`
     ADD COLUMN `affiliate_plan` VARCHAR(10) NOT NULL DEFAULT ''rs'' AFTER `invite_code`,
     ADD COLUMN `rs_rate` DECIMAL(6,4) NOT NULL DEFAULT 0.3000 AFTER `affiliate_plan`,
     ADD COLUMN `cpa_awarded_at` DATETIME NULL DEFAULT NULL AFTER `rs_rate`,
     ADD COLUMN `cpa_amount_usd` DECIMAL(12,2) NOT NULL DEFAULT 0.00 AFTER `cpa_awarded_at`,
     ADD COLUMN `cpa_order_id` BIGINT UNSIGNED NOT NULL DEFAULT 0 AFTER `cpa_amount_usd`',
  'SELECT 1'));
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

-- 3) 佣金流水：区分 rs / cpa，并记录本笔的释放天数
SET @sql = (SELECT IF(
  (SELECT COUNT(*) FROM information_schema.COLUMNS
    WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'lp_invite_commission' AND COLUMN_NAME = 'kind') = 0,
  'ALTER TABLE `lp_invite_commission`
     ADD COLUMN `kind` VARCHAR(10) NOT NULL DEFAULT ''rs'' AFTER `asset`,
     ADD COLUMN `hold_days` INT NOT NULL DEFAULT 0 AFTER `cash_usd`',
  'SELECT 1'));
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

-- 4) 参数：kiss 首发，现金账户必须同时开启
INSERT INTO `lp_platform_config` (`key`, `value`, `remark`) VALUES
  ('affiliate_v2_enabled', '1', '联盟计划 v2（kiss 首发）：Revenue Share + CPA，佣金只进 USD 现金账户'),
  ('affiliate_rs_rate', '0.30', 'Revenue Share 默认比例 30%'),
  ('affiliate_rs_hold_days', '7', 'Revenue Share 延迟可提天数'),
  ('affiliate_cpa_hold_days', '14', 'CPA 首单佣金延迟可提天数'),
  ('invite_cash_enabled', '1', '邀请返佣现金账户开关（kiss 生效）')
ON DUPLICATE KEY UPDATE `value` = VALUES(`value`), `remark` = VALUES(`remark`);

-- 旧字段保留给其他站点/历史数据；kiss 前端不再展示代币提现
SELECT 'affiliate v2 done' AS result;
