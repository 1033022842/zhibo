-- ============================================
-- 后台菜单：注册用户（live/userList）
-- 目标：在「会员管理」目录（name='user'）下挂一个 link 菜单，直接打开 PHP 渲染页
--       /admin/live.UserList/index
--
-- 幂等：可重复执行；已存在同名规则时不会再插一条。
-- 依赖：MySQL 5.7+/8.0（使用 FROM DUAL + NOT EXISTS + 用户变量）。
--
-- 注意：ba_admin_rule 的时间列是 create_time / update_time（bigint(16) 时间戳），
--       不是 created_at / updated_at；这里按真实列名写入，否则整条 SQL 会报未知列。
--       列集合与现有 live/liveUser、live/merchantCertification 等规则保持一致。
-- ============================================
SET NAMES utf8mb4;

-- --------------------------------------------
-- 1. 父级：name='user' 的菜单目录
--    本项目里该目录的 title 是「会员管理」，name 固定为 user。
--    若该目录不存在（被删/改名），@user_pid 为 NULL，下面回退到顶级 pid=0，
--    避免整条插入因为 pid=NULL 而失败（菜单会出现在根节点，可事后手工拖动）。
-- --------------------------------------------
SET @user_pid = (
    SELECT `id` FROM `ba_admin_rule`
    WHERE `name` = 'user'
    ORDER BY `id` ASC
    LIMIT 1
);
SET @user_pid = IFNULL(@user_pid, 0);

-- --------------------------------------------
-- 2. 权重：同父级下 max(weigh)+1，保证排在该目录最后
-- --------------------------------------------
SET @user_weigh = (
    SELECT IFNULL(MAX(`weigh`), 0) + 1
    FROM `ba_admin_rule`
    WHERE `pid` = @user_pid
);

-- --------------------------------------------
-- 3. 幂等插入：name='live/userList' 已存在则跳过
--    menu_type='link'，直接打开 FloatAuth 保护的 PHP 页面。
--
--    path / url 都写成 /admin/live.UserList/index：
--    项目里 link 菜单有两种历史写法——add_merchant_cert_menu.sql 把地址放在 path、
--    url 留空；菜单规范里地址放在 url。两个字段都填同一个地址，两种渲染逻辑都能跳转。
-- --------------------------------------------
INSERT INTO `ba_admin_rule`
    (`pid`, `type`, `title`, `name`, `path`, `icon`, `menu_type`, `url`, `component`,
     `keepalive`, `extend`, `remark`, `weigh`, `status`, `update_time`, `create_time`)
SELECT
    @user_pid,
    'menu',
    '注册用户',
    'live/userList',
    '/admin/live.UserList/index',
    'fa fa-users',
    'link',
    '/admin/live.UserList/index',
    '',
    0,
    'none',
    '全量注册用户（含未购买会员）',
    @user_weigh,
    1,
    UNIX_TIMESTAMP(),
    UNIX_TIMESTAMP()
FROM DUAL
WHERE NOT EXISTS (
    SELECT 1 FROM `ba_admin_rule` WHERE `name` = 'live/userList'
);

-- 校验：应能查到 1 行，pid 指向「会员管理」目录，url 为 /admin/live.UserList/index
-- SELECT `id`, `pid`, `title`, `name`, `url`, `weigh`, `status`
-- FROM `ba_admin_rule` WHERE `name` = 'live/userList';

-- 可选（默认不执行）：如果「会员管理」目录本身被停用（status=0），
-- 子菜单不会显示。需要的话手工执行下面一句，或在后台菜单管理里启用该目录。
-- UPDATE `ba_admin_rule` SET `status` = 1 WHERE `name` = 'user' AND `type` = 'menu_dir';
