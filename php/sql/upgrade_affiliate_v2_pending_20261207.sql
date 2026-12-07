-- 2026-12-07 联盟 v2：按笔记录待生效佣金，支持 RS 7 天 / CPA 14 天分别释放
-- 仅在 kisss.ai 执行；幂等。

CREATE TABLE IF NOT EXISTS `lp_invite_cash_pending` (
  `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `user_id` INT NOT NULL DEFAULT 0,
  `amount_usd` DECIMAL(12,2) NOT NULL DEFAULT 0.00,
  `due_at` DATETIME NOT NULL,
  `biz_type` VARCHAR(30) NOT NULL DEFAULT '',
  `biz_id` BIGINT UNSIGNED NOT NULL DEFAULT 0,
  `remark` VARCHAR(190) NOT NULL DEFAULT '',
  `released_at` DATETIME NULL DEFAULT NULL,
  `created_at` DATETIME NOT NULL,
  PRIMARY KEY (`id`),
  KEY `idx_user_due` (`user_id`, `released_at`, `due_at`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COMMENT='邀请佣金待生效明细';

-- 把升级前账户上的汇总 pending 迁成一条明细，避免永远不到期
INSERT INTO `lp_invite_cash_pending` (`user_id`,`amount_usd`,`due_at`,`biz_type`,`biz_id`,`remark`,`created_at`)
SELECT a.`user_id`, a.`pending_usd`, COALESCE(a.`pending_due_at`, NOW()), 'legacy', 0, '升级前待生效佣金', NOW()
FROM `lp_invite_cash_account` a
WHERE a.`pending_usd` > 0
  AND NOT EXISTS (
    SELECT 1 FROM `lp_invite_cash_pending` p
    WHERE p.`user_id` = a.`user_id` AND p.`released_at` IS NULL
  );

SELECT 'affiliate v2 pending done' AS result;
