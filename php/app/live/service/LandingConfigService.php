<?php
declare(strict_types=1);

namespace app\live\service;

use think\facade\Db;

/**
 * 落地页（landing.html）入口模式配置
 *
 * 两个键存 lp_platform_config（站内唯一的键值表，与 site_home_page / popup_* 同表）：
 *   landing_mode    landing | redirect
 *   landing_target  redirect 模式跳转到哪；landing 模式下所有 CTA 改写成哪
 *
 * 写入：后台「内容运营 → 落地页设置」（app\admin\controller\live\LandingSetting）
 * 读取：GET /api/live/landingConfig → {mode, target}，被 js/landing-cta.js 消费
 *
 * 任何一步读不到（表不存在 / 连不上库 / 值被改坏）都退回 landing 模式 + ./Home.html，
 * 落地页永远不会因为配置异常而白屏。
 */
final class LandingConfigService
{
    public const KEY_MODE   = 'landing_mode';
    public const KEY_TARGET = 'landing_target';

    public const MODE_LANDING  = 'landing';
    public const MODE_REDIRECT = 'redirect';

    public const DEFAULT_MODE   = self::MODE_LANDING;
    public const DEFAULT_TARGET = './Home.html';

    /** 后台下拉预设（站点目录里没有这个文件就不出现） */
    public const PRESET_PAGES = [
        './Home.html'            => 'Home.html — 主站首页 / 聊天列表',
        './Chat.html'            => 'Chat.html — 聊天页',
        './index.html'           => 'index.html — 旧版首页',
        './private_content.html' => 'private_content.html — 私密内容',
        './ShortVideo.html'      => 'ShortVideo.html — 短视频',
        // 自建角色（AI 女友）页：四站都有这个文件，运营常用作独立投放入口
        './createCharacter.html' => 'createCharacter.html — AI 女友页',
    ];

    private const REMARK_MODE   = '落地页入口模式:landing正常展示 / redirect访问即跳转';
    private const REMARK_TARGET = '落地页目标页:redirect 跳转目标 与 landing 模式 CTA 指向';

    /** 站点静态目录（与 SiteHome::siteDir 同一套 env 约定） */
    public static function siteDir(): string
    {
        $dir = (string) env('site.html_dir', '');
        return rtrim($dir !== '' ? $dir : '/www/wwwroot/douyin/ai-girl-malaysia.com', '/');
    }

    /** 站点根目录是否真有 landing.html（后台提示用；没有这个文件的站设置了也不生效） */
    public static function landingExists(): bool
    {
        return is_file(self::siteDir() . '/landing.html');
    }

    /**
     * 预设页面里「站点目录真实存在」的那些
     *
     * @return array<string,string> './Home.html' => 展示名
     */
    public static function availablePages(): array
    {
        $dir = self::siteDir();
        $out = [];
        foreach (self::PRESET_PAGES as $href => $label) {
            if (is_file($dir . '/' . self::relPath($href))) {
                $out[$href] = $label;
            }
        }
        return $out;
    }

    public static function normalizeMode(string $raw): string
    {
        return strtolower(trim($raw)) === self::MODE_REDIRECT ? self::MODE_REDIRECT : self::MODE_LANDING;
    }

    /**
     * 目标页校验：只接受站内相对路径（/ 或 ./ 开头）与 http(s):// 绝对地址
     *
     * @return array{0:string,1:string} [规范化后的值（空=不合法）, 错误信息（空=合法）]
     */
    public static function normalizeTarget(string $raw): array
    {
        $t = trim($raw);
        if ($t === '') {
            return ['', '目标页不能为空'];
        }
        // lp_platform_config.value 是 VARCHAR(255)，按字节卡死上限，超长直接截断存储会更糟
        if (strlen($t) > 255) {
            return ['', '目标地址过长（上限 255 字符）'];
        }
        if (!preg_match('//u', $t)) {
            return ['', '目标地址不是合法 UTF-8'];
        }
        // 允许 URL 里常见的 ? # & = % 等，挡掉空白/引号/尖括号/反斜杠/控制字符
        // （挡掉引号与反斜杠是为了不让这个值在后台 HTML、& 属性、nginx 规则里变成注入面）
        if (preg_match('/[\x00-\x20\x7f"\'<>\\\\`]/u', $t)) {
            return ['', '目标地址含非法字符（空格、引号、尖括号、反斜杠都不允许）'];
        }
        if (str_starts_with($t, '//')) {
            return ['', '不支持 // 开头的协议相对地址（会被浏览器当成外站），请写 / 或 ./ 开头'];
        }
        if (preg_match('#^https?://#i', $t)) {
            if (filter_var($t, FILTER_VALIDATE_URL) === false) {
                return ['', 'http(s) 地址格式不正确'];
            }
            return [$t, ''];
        }
        if (str_starts_with($t, './')) {
            $rest = substr($t, 2);
        } elseif (str_starts_with($t, '/')) {
            $rest = substr($t, 1);
        } else {
            return ['', '只接受站内相对路径（/ 或 ./ 开头）或 http(s):// 绝对地址'];
        }
        if ($rest === '' || str_starts_with($rest, '/')) {
            return ['', '路径不完整（只有 / 或 ./）'];
        }
        if (preg_match('#(^|/)\.\.(/|$)#', $rest)) {
            return ['', '不允许 .. 上级目录'];
        }
        return [$t, ''];
    }

    /** './Home.html' → 'Home.html'；'/x.html' → 'x.html' */
    private static function relPath(string $href): string
    {
        $p = preg_replace('~[?#].*$~', '', $href) ?? $href;
        return ltrim(str_starts_with($p, './') ? substr($p, 2) : $p, '/');
    }

    /** 站内目标是否真实存在；站点目录不可读时不做判断（避免误判为「已删除」） */
    private static function targetExists(string $target): bool
    {
        $dir = self::siteDir();
        if (!is_dir($dir)) {
            return true;
        }
        $rel = self::relPath($target);
        return $rel === '' ? false : is_file($dir . '/' . $rel);
    }

    /**
     * 读取当前生效配置
     *
     * @return array{mode:string,target:string,updated_at:string,fallback:bool}
     */
    public static function read(): array
    {
        $rows = [];
        try {
            $list = Db::connect('live_mysql')->table('lp_platform_config')
                ->whereIn('key', [self::KEY_MODE, self::KEY_TARGET])
                ->select();
            if (is_object($list) && method_exists($list, 'toArray')) {
                $list = $list->toArray();
            }
            foreach ((array) $list as $row) {
                $k = (string) ($row['key'] ?? '');
                if ($k !== '') {
                    $rows[$k] = $row;
                }
            }
        } catch (\Throwable) {
            $rows = [];
        }

        $fallback = false;

        $mode = self::normalizeMode((string) ($rows[self::KEY_MODE]['value'] ?? ''));
        if ($mode !== self::MODE_REDIRECT) {
            $mode = self::MODE_LANDING;
        }

        [$target] = self::normalizeTarget((string) ($rows[self::KEY_TARGET]['value'] ?? ''));
        if ($target === '') {
            $target   = self::DEFAULT_TARGET;
            $fallback = true;
        }
        // 站内目标页已被删除 / 改名 → 回退默认，别把访客送去 404
        if (!preg_match('#^https?://#i', $target) && !self::targetExists($target)) {
            $target   = self::DEFAULT_TARGET;
            $fallback = true;
        }

        $updated = '';
        foreach ([self::KEY_TARGET, self::KEY_MODE] as $k) {
            $v = (string) ($rows[$k]['updated_at'] ?? '');
            if ($v > $updated) {
                $updated = $v;
            }
        }

        return [
            'mode'       => $mode,
            'target'     => $target,
            'updated_at' => $updated,
            'fallback'   => $fallback,
        ];
    }

    /**
     * 写入配置（两行 upsert；$mode/$target 必须是已校验过的值）
     */
    public static function write(string $mode, string $target): void
    {
        $db   = Db::connect('live_mysql');
        $now  = date('Y-m-d H:i:s');
        $rows = [
            self::KEY_MODE   => [self::normalizeMode($mode), self::REMARK_MODE],
            self::KEY_TARGET => [$target, self::REMARK_TARGET],
        ];
        foreach ($rows as $key => [$value, $remark]) {
            $exists = $db->table('lp_platform_config')->where('key', $key)->find();
            if ($exists) {
                $db->table('lp_platform_config')->where('key', $key)
                    ->update(['value' => $value, 'remark' => $remark, 'updated_at' => $now]);
            } else {
                $db->table('lp_platform_config')->insert([
                    'key'        => $key,
                    'value'      => $value,
                    'remark'     => $remark,
                    'updated_at' => $now,
                ]);
            }
        }
    }
}
