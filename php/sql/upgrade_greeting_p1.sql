-- ============================================================================
-- 首页「角色主动来消息」P1：A/B 变体 + 进聊转化（一次性、可重复执行）
--
-- 适用：MySQL 5.7 / 8.0。全部改动先查 information_schema 再 PREPARE/EXECUTE，
--       列/索引已存在时执行 'DO 0'，重复跑不会报 Duplicate column / Duplicate key。
--
-- 用法（必须先选中目标库，脚本用 DATABASE() 定位）：
--   mysql -u USER -p DBNAME < php/sql/upgrade_greeting_p1.sql
--
-- 新增内容：
--   lp_greeting_log.variant     CHAR(1)      A/B 分组，迁移前的老数据为 ''
--   lp_greeting_log.entered_at  INT UNSIGNED 进聊时间戳（>0 视为进聊）
--   lp_greeting_log KEY idx_entered (entered_at)   看板按进聊聚合
--   lp_home_greeting.weight     INT          后台排序权重（越大越优先，P0 建表已含则跳过）
-- ============================================================================
SET NAMES utf8mb4;

SET @db := DATABASE();

-- 1) lp_greeting_log.variant -------------------------------------------------
SET @sql := IF(
    (SELECT COUNT(*) FROM information_schema.COLUMNS
      WHERE TABLE_SCHEMA = @db
        AND TABLE_NAME   = 'lp_greeting_log'
        AND COLUMN_NAME  = 'variant') = 0,
    'ALTER TABLE `lp_greeting_log` ADD COLUMN `variant` CHAR(1) NOT NULL DEFAULT '''' AFTER `source`',
    'DO 0'
);
PREPARE stmt FROM @sql;
EXECUTE stmt;
DEALLOCATE PREPARE stmt;

-- 2) lp_greeting_log.entered_at ---------------------------------------------
SET @sql := IF(
    (SELECT COUNT(*) FROM information_schema.COLUMNS
      WHERE TABLE_SCHEMA = @db
        AND TABLE_NAME   = 'lp_greeting_log'
        AND COLUMN_NAME  = 'entered_at') = 0,
    'ALTER TABLE `lp_greeting_log` ADD COLUMN `entered_at` INT UNSIGNED NOT NULL DEFAULT 0 AFTER `dismissed`',
    'DO 0'
);
PREPARE stmt FROM @sql;
EXECUTE stmt;
DEALLOCATE PREPARE stmt;

-- 3) lp_greeting_log 索引 idx_entered ---------------------------------------
SET @sql := IF(
    (SELECT COUNT(*) FROM information_schema.STATISTICS
      WHERE TABLE_SCHEMA = @db
        AND TABLE_NAME   = 'lp_greeting_log'
        AND INDEX_NAME   = 'idx_entered') = 0,
    'ALTER TABLE `lp_greeting_log` ADD KEY `idx_entered` (`entered_at`)',
    'DO 0'
);
PREPARE stmt FROM @sql;
EXECUTE stmt;
DEALLOCATE PREPARE stmt;

-- 4) lp_home_greeting.weight（后台排序用，越大越优先） ----------------------
SET @sql := IF(
    (SELECT COUNT(*) FROM information_schema.COLUMNS
      WHERE TABLE_SCHEMA = @db
        AND TABLE_NAME   = 'lp_home_greeting'
        AND COLUMN_NAME  = 'weight') = 0,
    'ALTER TABLE `lp_home_greeting` ADD COLUMN `weight` INT NOT NULL DEFAULT 0',
    'DO 0'
);
PREPARE stmt FROM @sql;
EXECUTE stmt;
DEALLOCATE PREPARE stmt;

-- ============================================================================
-- 校验：4 列全 1 表示迁移完成（1=存在，0=缺失）
-- ============================================================================
SELECT
    (SELECT COUNT(*) FROM information_schema.COLUMNS
      WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'lp_greeting_log'  AND COLUMN_NAME = 'variant')    AS `log_variant`,
    (SELECT COUNT(*) FROM information_schema.COLUMNS
      WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'lp_greeting_log'  AND COLUMN_NAME = 'entered_at') AS `log_entered_at`,
    (SELECT COUNT(*) FROM information_schema.STATISTICS
      WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'lp_greeting_log'  AND INDEX_NAME  = 'idx_entered') AS `log_idx_entered`,
    (SELECT COUNT(*) FROM information_schema.COLUMNS
      WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'lp_home_greeting' AND COLUMN_NAME = 'weight')     AS `greeting_weight`;
