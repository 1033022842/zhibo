-- 「已添加到桌面」标记：lp_user.pwa_installed_at / pwa_source
-- 前端 tracking.js 在 standalone 启动或 appinstalled 时调用 POST /api/v1/site/pwaInstall
-- 幂等：列已存在则 DO 0

SET @db := DATABASE();

SET @has_at := (SELECT COUNT(*) FROM information_schema.COLUMNS
  WHERE TABLE_SCHEMA = @db AND TABLE_NAME = 'lp_user' AND COLUMN_NAME = 'pwa_installed_at');
SET @sql := IF(@has_at = 0,
  'ALTER TABLE `lp_user` ADD COLUMN `pwa_installed_at` INT UNSIGNED NOT NULL DEFAULT 0 COMMENT ''已添加到桌面时间（0=未安装）'' AFTER `status`',
  'DO 0');
PREPARE st FROM @sql; EXECUTE st; DEALLOCATE PREPARE st;

SET @has_src := (SELECT COUNT(*) FROM information_schema.COLUMNS
  WHERE TABLE_SCHEMA = @db AND TABLE_NAME = 'lp_user' AND COLUMN_NAME = 'pwa_source');
SET @sql := IF(@has_src = 0,
  'ALTER TABLE `lp_user` ADD COLUMN `pwa_source` VARCHAR(16) NOT NULL DEFAULT '''' COMMENT ''standalone / installed'' AFTER `pwa_installed_at`',
  'DO 0');
PREPARE st FROM @sql; EXECUTE st; DEALLOCATE PREPARE st;

SELECT COLUMN_NAME, COLUMN_TYPE, COLUMN_DEFAULT
FROM information_schema.COLUMNS
WHERE TABLE_SCHEMA = @db AND TABLE_NAME = 'lp_user' AND COLUMN_NAME IN ('pwa_installed_at','pwa_source');
