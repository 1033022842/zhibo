-- ============================================================================
-- 推广链接支持「落地页入口」+ 后台菜单归位（一次性、可重复执行）
--
-- 适用：MySQL 5.7 / 8.0。改列前先查 information_schema 再 PREPARE/EXECUTE，
--       列已存在时执行 'DO 0'，重复跑不会报 Duplicate column。
--
-- 用法（必须先选中目标库，脚本用 DATABASE() 定位）：
--   mysql -u USER -p DBNAME < php/sql/upgrade_promo_entry.sql
--
-- 改动内容：
--   lp_promo_link.entry       VARCHAR(16)  投放入口：home | landing | custom
--   lp_promo_link.entry_path  VARCHAR(255) entry=custom 时的站内路径（/landing2.html）
--   ba_admin_rule: 「落地页设置」从「内容运营」(pid=296) 挪到「营销推广」(pid=301)
--                  （改前把整表备份到 ba_admin_rule_bak_entry20261130）
-- ============================================================================
SET NAMES utf8mb4;

SET @db := DATABASE();

-- 1) lp_promo_link.entry -----------------------------------------------------
SET @sql := IF(
    (SELECT COUNT(*) FROM information_schema.COLUMNS
      WHERE TABLE_SCHEMA = @db
        AND TABLE_NAME   = 'lp_promo_link'
        AND COLUMN_NAME  = 'entry') = 0,
    'ALTER TABLE `lp_promo_link` ADD COLUMN `entry` VARCHAR(16) NOT NULL DEFAULT ''home'' AFTER `channel`',
    'DO 0'
);
PREPARE stmt FROM @sql;
EXECUTE stmt;
DEALLOCATE PREPARE stmt;

-- 2) lp_promo_link.entry_path ------------------------------------------------
SET @sql := IF(
    (SELECT COUNT(*) FROM information_schema.COLUMNS
      WHERE TABLE_SCHEMA = @db
        AND TABLE_NAME   = 'lp_promo_link'
        AND COLUMN_NAME  = 'entry_path') = 0,
    'ALTER TABLE `lp_promo_link` ADD COLUMN `entry_path` VARCHAR(255) NOT NULL DEFAULT '''' AFTER `entry`',
    'DO 0'
);
PREPARE stmt FROM @sql;
EXECUTE stmt;
DEALLOCATE PREPARE stmt;

-- 3) 后台菜单归位：落地页设置 296 -> 301 -------------------------------------
-- 只有在旧位置还在时才备份一次，避免重复跑把备份表覆盖成已经挪过的状态。
SET @need_move := (
    SELECT COUNT(*) FROM `ba_admin_rule`
     WHERE `name` = 'live/landingSetting' AND `pid` = 296
);
SET @sql := IF(
    @need_move > 0,
    'CREATE TABLE IF NOT EXISTS `ba_admin_rule_bak_entry20261130` AS SELECT * FROM `ba_admin_rule`',
    'DO 0'
);
PREPARE stmt FROM @sql;
EXECUTE stmt;
DEALLOCATE PREPARE stmt;

UPDATE `ba_admin_rule`
   SET `pid` = 301, `weigh` = 99
 WHERE `name` = 'live/landingSetting'
   AND `pid` = 296;

-- 4) 自检：应输出两列（entry / entry_path）与菜单所属父级 ---------------------
SELECT 'lp_promo_link' AS t, COLUMN_NAME, COLUMN_TYPE
  FROM information_schema.COLUMNS
 WHERE TABLE_SCHEMA = @db
   AND TABLE_NAME   = 'lp_promo_link'
   AND COLUMN_NAME IN ('entry', 'entry_path')
 ORDER BY COLUMN_NAME;

SELECT id, pid, title, name, weigh
  FROM `ba_admin_rule`
 WHERE `name` = 'live/landingSetting';
