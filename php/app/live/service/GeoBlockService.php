<?php
declare(strict_types=1);

namespace app\live\service;

use think\facade\Cache;
use think\facade\Db;
use think\Request;

/**
 * 地区封禁（按 IP 归属国家）。
 *
 * 配置（lp_platform_config，改完 60 秒内生效，不需发版）：
 *   geo_block_enabled     1/0，总开关，默认 0
 *   geo_blocked_countries 逗号分隔的两位国家码，如 "ID" 或 "ID,VN"
 *   geo_block_message     命中时的提示文案，默认英文
 *
 * 解析走 ip-api.com 免费接口（HTTP，1.5 秒超时），结果按 IP 缓存 30 天；
 * 解析失败一律放行（fail-open），避免接口抖动把正常用户挡在门外。
 */
final class GeoBlockService
{
    private const CACHE_PREFIX = 'geo_country:';
    private const CACHE_TTL    = 2592000; // 30 天
    private const FAIL_TTL     = 600;     // 失败 10 分钟
    private const DEFAULT_MSG  = 'Sorry, the service is not available in your region.';

    /** 单次请求内的内存缓存，避免同一 IP 反复解析 */
    private static array $memo = [];

    public static function enabled(): bool
    {
        try {
            return self::config('geo_block_enabled', '0') === '1';
        } catch (\Throwable) {
            return false;
        }
    }

    /** 命中返回 true；无配置、内网 IP、解析失败都返回 false */
    public static function isBlocked(string $ip): bool
    {
        $list = self::blockedCountries();
        if ($list === [] || $ip === '') {
            return false;
        }
        if (filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE) === false) {
            return false;
        }
        $cc = self::country($ip);
        return $cc !== '' && in_array($cc, $list, true);
    }

    /**
     * 按浏览器语言封禁：Accept-Language 首语言的主标签命中名单即拦。
     * 用于把「IP 不在封禁地区、但浏览器/系统语言是印尼语」的用户也挡在外面。
     *
     * @return string[] 小写语言主标签，如 ["id"]
     */
    public static function blockedLangs(): array
    {
        try {
            $raw = self::config('geo_blocked_langs', '');
        } catch (\Throwable) {
            return [];
        }
        $out = [];
        foreach (preg_split('/[,\s]+/', strtolower($raw)) ?: [] as $code) {
            $code = trim($code);
            if (preg_match('/^[a-z]{2,3}$/', $code)) {
                $out[] = $code;
            }
        }
        return array_values(array_unique($out));
    }

    /** Accept-Language 形如 "id-ID,id;q=0.9,en;q=0.8"；只看第一个语言的主标签 */
    public static function isBlockedLanguage(string $acceptLanguage): bool
    {
        $langs = self::blockedLangs();
        $acceptLanguage = trim($acceptLanguage);
        if ($langs === [] || $acceptLanguage === '') {
            return false;
        }
        $first = strtolower(trim((string) (explode(',', $acceptLanguage)[0] ?? '')));
        $base  = (string) (preg_split('/[-_]/', $first)[0] ?? '');
        return $base !== '' && in_array($base, $langs, true);
    }

    /** @return string[] 大写的两位国家码 */
    public static function blockedCountries(): array
    {
        try {
            $raw = self::config('geo_blocked_countries', '');
        } catch (\Throwable) {
            return [];
        }
        $out = [];
        foreach (preg_split('/[,\s]+/', strtoupper($raw)) ?: [] as $cc) {
            $cc = trim($cc);
            if (preg_match('/^[A-Z]{2}$/', $cc)) {
                $out[] = $cc;
            }
        }
        return array_values(array_unique($out));
    }

    public static function message(): string
    {
        try {
            $msg = self::config('geo_block_message', '');
        } catch (\Throwable) {
            $msg = '';
        }
        return $msg !== '' ? $msg : self::DEFAULT_MSG;
    }

    /** 取真实客户端 IP：CDN 头优先，其次 XFF 第一跳，最后连接地址 */
    public static function clientIp(Request $request): string
    {
        foreach (['HTTP_CF_CONNECTING_IP', 'HTTP_X_REAL_IP'] as $k) {
            $v = trim((string) $request->server($k, ''));
            if ($v !== '' && filter_var($v, FILTER_VALIDATE_IP)) {
                return $v;
            }
        }
        $xff = (string) $request->server('HTTP_X_FORWARDED_FOR', '');
        if ($xff !== '') {
            foreach (explode(',', $xff) as $part) {
                $part = trim($part);
                if ($part !== '' && filter_var($part, FILTER_VALIDATE_IP)) {
                    return $part;
                }
            }
        }
        return (string) $request->ip();
    }

    /** 解析国家码（大写）；失败返回空字符串 */
    public static function country(string $ip): string
    {
        if (isset(self::$memo[$ip])) {
            return self::$memo[$ip];
        }
        $cacheKey = self::CACHE_PREFIX . $ip;
        $cached   = Cache::get($cacheKey);
        if (is_string($cached) && $cached !== '') {
            return self::$memo[$ip] = ($cached === '-' ? '' : $cached);
        }

        $cc  = '';
        $url = 'http://ip-api.com/json/' . rawurlencode($ip) . '?fields=status,countryCode&lang=en';
        $ctx = stream_context_create(['http' => ['timeout' => 1.5, 'ignore_errors' => true]]);
        $raw = @file_get_contents($url, false, $ctx);
        if (is_string($raw) && $raw !== '') {
            $json = json_decode($raw, true);
            if (is_array($json) && ($json['status'] ?? '') === 'success') {
                $code = strtoupper((string) ($json['countryCode'] ?? ''));
                if (preg_match('/^[A-Z]{2}$/', $code)) {
                    $cc = $code;
                }
            }
        }

        Cache::set($cacheKey, $cc !== '' ? $cc : '-', $cc !== '' ? self::CACHE_TTL : self::FAIL_TTL);
        return self::$memo[$ip] = $cc;
    }

    private static function config(string $key, string $default = ''): string
    {
        $row = Db::connect('live_mysql')->table('lp_platform_config')
            ->where('key', $key)->value('value');
        $v = trim((string) ($row ?? ''));
        return $v !== '' ? $v : $default;
    }
}
