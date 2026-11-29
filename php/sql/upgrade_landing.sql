-- ============================================================
-- 落地页（landing.html）入口模式可配
-- 2026-11-30
--
-- 后台「内容运营 → 落地页设置」可控制两件事，保存即生效、不用改代码：
--   landing_mode    landing  正常展示落地页，只把页内 CTA（Home/index/Chat）改写成目标页
--                   redirect 访客一进 landing.html 就 location.replace 到目标页
--   landing_target  目标页：./Home.html / ./Chat.html / ./index.html /
--                   ./private_content.html / ./ShortVideo.html，或自定义 / ./ http(s):// URL
--
-- 存储复用站点唯一的键值表 lp_platform_config（与 site_home_page、popup_* 同表），
-- 不新建表；下面的 CREATE TABLE 只是防某些库还没建过。
-- 前台读取接口：GET /api/live/landingConfig → {"mode":..,"target":..}
-- 依赖文件：ai-girl-malaysia.com/landing.html + ai-girl-malaysia.com/js/landing-cta.js
-- 幂等：可重复执行。
-- ============================================================

-- ---------- 1. 键值表兜底（已存在则跳过） ----------
CREATE TABLE IF NOT EXISTS lp_platform_config (
    `key` VARCHAR(64) NOT NULL,
    `value` VARCHAR(255) NOT NULL DEFAULT '',
    remark VARCHAR(255) NOT NULL DEFAULT '',
    updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (`key`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci COMMENT='平台资金配置';

-- ---------- 2. 两条默认值（已有值不覆盖） ----------
INSERT INTO `lp_platform_config` (`key`, `value`, `remark`, `updated_at`)
SELECT 'landing_mode', 'landing', '落地页入口模式:landing正常展示 / redirect访问即跳转', NOW() FROM DUAL
WHERE NOT EXISTS (SELECT 1 FROM `lp_platform_config` WHERE `key` = 'landing_mode');

INSERT INTO `lp_platform_config` (`key`, `value`, `remark`, `updated_at`)
SELECT 'landing_target', './Home.html', '落地页目标页:redirect 跳转目标 与 landing 模式 CTA 指向', NOW() FROM DUAL
WHERE NOT EXISTS (SELECT 1 FROM `lp_platform_config` WHERE `key` = 'landing_target');

-- ---------- 3. 后台菜单（挂在「内容运营」目录下，与「站点首页」同级） ----------
SET @content_pid = IFNULL((SELECT `id` FROM `ba_admin_rule` WHERE `title` = '内容运营' AND `type` = 'menu_dir' ORDER BY `id` DESC LIMIT 1), 0);

-- 不依赖 ba_admin_rule.uk_name：先按 name 判重再 INSERT，再 UPDATE 纠正，重复执行不会产生重复菜单
INSERT INTO `ba_admin_rule` (`pid`, `type`, `title`, `name`, `path`, `icon`, `menu_type`, `url`, `component`, `keepalive`, `extend`, `remark`, `weigh`, `status`)
SELECT @content_pid, 'menu', '落地页设置', 'live/landingSetting', 'live/landingSetting', 'fa fa-rocket', 'iframe', '/admin/live.LandingSetting/index', '', 0, 'none', 'landing.html 是正常展示还是直接跳转、CTA 指向哪个页面', 9, 1 FROM DUAL
WHERE NOT EXISTS (SELECT 1 FROM `ba_admin_rule` WHERE `name` = 'live/landingSetting');

UPDATE `ba_admin_rule`
SET `pid` = @content_pid, `title` = '落地页设置', `menu_type` = 'iframe',
    `url` = '/admin/live.LandingSetting/index', `status` = 1
WHERE `name` = 'live/landingSetting';

-- ---------- 4. 校验 ----------
SELECT `key`, `value`, `updated_at` FROM `lp_platform_config`
WHERE `key` IN ('landing_mode', 'landing_target');

SELECT `id`, `pid`, `title`, `name`, `menu_type`, `url`, `status` FROM `ba_admin_rule`
WHERE `name` = 'live/landingSetting';
