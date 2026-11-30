-- 角色好感度按角色维度记账（首页角色 content_id=0，靠 role_key 区分）
-- 幂等：列/索引存在则跳过
SET NAMES utf8mb4;

SET @has_col := (SELECT COUNT(*) FROM information_schema.COLUMNS
                 WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'lp_ai_affection' AND COLUMN_NAME = 'role_key');
SET @sql := IF(@has_col = 0,
    'ALTER TABLE `lp_ai_affection` ADD COLUMN `role_key` VARCHAR(32) NOT NULL DEFAULT '''' AFTER `content_id`',
    'DO 0');
PREPARE s FROM @sql; EXECUTE s; DEALLOCATE PREPARE s;

SET @has_idx := (SELECT COUNT(*) FROM information_schema.STATISTICS
                 WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'lp_ai_affection' AND INDEX_NAME = 'uk_user_role_content');
SET @sql := IF(@has_idx = 0,
    'ALTER TABLE `lp_ai_affection` ADD UNIQUE KEY `uk_user_role_content` (`user_id`,`role_key`,`content_id`)',
    'DO 0');
PREPARE s FROM @sql; EXECUTE s; DEALLOCATE PREPARE s;

-- 旧唯一键 (user_id, content_id) 会把所有 content_id=0 的首页角色挤成同一行（首页角色都传 content_id=0），
-- 新键 (user_id, role_key, content_id) 建立后必须把旧键去掉，否则第二个角色就撞 1062。
SET @has_old := (SELECT COUNT(*) FROM information_schema.STATISTICS
                 WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'lp_ai_affection' AND INDEX_NAME = 'uk_user_content');
SET @sql := IF(@has_old > 0, 'ALTER TABLE `lp_ai_affection` DROP INDEX `uk_user_content`', 'DO 0');
PREPARE s FROM @sql; EXECUTE s; DEALLOCATE PREPARE s;

SELECT COLUMN_NAME, COLUMN_TYPE FROM information_schema.COLUMNS
WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'lp_ai_affection' ORDER BY ORDINAL_POSITION;
