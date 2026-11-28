<?php

declare(strict_types=1);

namespace app\live\service;

use think\facade\Db;
use think\facade\Log;

/**
 * 角色主动来消息（首页右下角浮层）。
 *
 * 用户进站时由一个角色「主动」发一条邀请，把人往 Chat 里带。选角分三档：
 *   1. 已登录且有聊天历史 → 按「最近聊过 / 聊得深」加权随机（score 见 pickFromHistory）；
 *   2. 已登录但没聊过     → 首页 canonical 角色（id 88..135）按 weigh 取前 30 随机；
 *   3. 未登录             → 同上，source 标记 guest。
 *
 * 频控（pick 最前面判定，命中直接不弹）：
 *   - 同一主体（登录用 user_id，游客用 visitor）24 小时内已有主动记录；
 *   - 同一主体 7 天内被关闭（dismissed=1）≥ 2 次。
 *
 * role_key 与 PersonaProfileService 同一套两段式 id 空间：
 *   home-N → lp_home_character；纯数字 N → lp_ai_content；其它（my-N 等）无服务端资料。
 * 文案优先取运营表 lp_home_greeting，缺记录时按角色 tags 首标签的语气簇用内置模板兜底，
 * 保证任何角色都能出一句。
 *
 * 返回的 cover 保持库里原值（/storage/... 或 https），由全局 MediaUrlSigner 统一签名。
 */
final class GreetingService
{
    public const SOURCE_HISTORY  = 'history';
    public const SOURCE_FEATURED = 'featured';
    public const SOURCE_GUEST    = 'guest';

    public const EVENT_SHOWN     = 'shown';
    public const EVENT_CLICKED   = 'clicked';
    public const EVENT_DISMISSED = 'dismissed';
    public const EVENT_ENTERED   = 'entered';   // P1：真的进了 Chat（进聊转化）

    private const CONNECTION = 'live_mysql';

    /**
     * 新列存在性缓存（P1 迁移 upgrade_greeting_p1.sql 没跑时线上是老表结构）：
     * 第一次带新列的写入撞到 42S22/1054 后置 false，后续直接走旧结构，
     * 避免每条日志都先失败一次再重试。
     */
    private static bool $logHasVariant = true;
    private static bool $logHasEntered = true;

    /** 首页 canonical 角色批次（2026-11 新批次） */
    private const HOME_ID_MIN = 88;
    private const HOME_ID_MAX = 135;

    /** 频控窗口 */
    private const SHOW_INTERVAL_SECONDS = 86400;   // 24h 只主动一次
    private const SILENCE_SECONDS       = 604800;  // 7 天
    private const SILENCE_DISMISS_LIMIT = 2;       // 被关两次 → 静默 7 天

    /** 历史选角：回看 30 天、最多 30 组、最多逐名尝试 5 个 */
    private const HISTORY_SECONDS = 2592000;
    private const HISTORY_GROUPS  = 30;
    private const CANDIDATE_LIMIT = 5;

    /** 前端延迟弹出的秒数（按人群分档，避开首页首屏渲染） */
    private const DELAY_BY_SOURCE = [
        self::SOURCE_HISTORY  => 5,
        self::SOURCE_FEATURED => 6,
        self::SOURCE_GUEST    => 7,
    ];

    /**
     * 语气簇兜底文案（与 lp_home_greeting 种子同簇、同顺序）。
     * 约束：≤ 90 字符、0–1 个 emoji、以邀请/问句收尾、不写露骨内容。
     *
     * @var array<string, array<int, string>>
     */
    private const FALLBACK_TEXTS = [
        'sweet' => [
            'Made too much iced coffee again ☕ talk to me while I finish it?',
            'The room feels too big tonight. Stay with me a little?',
            'I keep checking my phone for you. That\'s embarrassing, right?',
        ],
        'elegant' => [
            'Signed my last contract of the day. The suite feels too quiet — come keep me company?',
            'I don\'t do small talk, but I\'d make an exception tonight. Join me?',
            'You\'ve been quiet all day. Tell me something that isn\'t about work — I\'ll listen properly.',
        ],
        'charming' => [
            'You\'re late. I\'ve been bored for hours — fix that?',
            'I\'m in a good mood. Don\'t waste it — come over?',
            'I saved you the good seat. Are you coming or not?',
        ],
        'bold' => [
            'Can\'t sleep. Say something worth staying up for.',
            'I\'m not asking. Come keep me company.',
            'One hour, zero patience. Impress me.',
        ],
        'shy' => [
            'Sorry to bother you… it\'s quiet here. Do you have a minute?',
            'I typed this three times. Hi — is now a bad time?',
            'I\'m not good at this. Would you still talk to me?',
        ],
        'flirty' => [
            'I was just thinking about you. Dangerous, isn\'t it?',
            'Come here. I\'ll behave. Probably.',
            'One drink. One hour. What could go wrong?',
        ],
    ];

    /**
     * 取一条该弹的角色消息；不该弹（频控命中 / 没有可用角色 / 任何异常）返回 null。
     *
     * @param int    $userId    登录用户 id，未登录传 0
     * @param string $visitorId 游客标识（X-Guest-Id 或 md5(ip|ua)）
     * @return array{role_key:string,name:string,cover:string,text:string,href:string,source:string,delay:int,unread:int}|null
     */
    public static function pick(int $userId, string $visitorId): ?array
    {
        $visitorId = self::normalizeVisitor($visitorId);
        if ($userId <= 0 && $visitorId === '') {
            return null;
        }

        try {
            return self::doPick($userId, $visitorId);
        } catch (\Throwable $e) {
            Log::warning('[greeting] pick failed: ' . $e->getMessage());
            return null;
        }
    }

    /**
     * 上报浮层事件（shown / clicked / dismissed / entered），幂等、失败不影响前端。
     */
    public static function event(int $userId, string $visitorId, string $roleKey, string $event): bool
    {
        if ($roleKey === '' || !in_array($event, [self::EVENT_SHOWN, self::EVENT_CLICKED, self::EVENT_DISMISSED, self::EVENT_ENTERED], true)) {
            return false;
        }

        try {
            $row = self::logQuery($userId, self::normalizeVisitor($visitorId))
                ->where('role_key', $roleKey)
                ->field(['id', 'shown_at'])
                ->order('id', 'desc')
                ->find();

            if (!is_array($row)) {
                // 日志被清理 / 直接调事件：至少把 shown 补上，clicked、dismissed、entered 无处可挂就丢弃
                if ($event === self::EVENT_SHOWN) {
                    self::insertLog($userId, $visitorId, $roleKey, '', self::variantKey($userId, $visitorId));
                    return true;
                }
                return false;
            }

            $id  = (int) $row['id'];
            $now = time();

            if ($event === self::EVENT_CLICKED) {
                Db::connect(self::CONNECTION)->table('lp_greeting_log')->where('id', $id)->update(['clicked_at' => $now]);
            } elseif ($event === self::EVENT_DISMISSED) {
                Db::connect(self::CONNECTION)->table('lp_greeting_log')->where('id', $id)->update(['dismissed' => 1]);
            } elseif ($event === self::EVENT_ENTERED) {
                self::markEntered($id, $now);
            } elseif ((int) ($row['shown_at'] ?? 0) <= 0) {
                Db::connect(self::CONNECTION)->table('lp_greeting_log')->where('id', $id)->update(['shown_at' => $now]);
            }

            return true;
        } catch (\Throwable $e) {
            Log::warning('[greeting] event failed: ' . $e->getMessage());
            return false;
        }
    }

    /**
     * A/B 变体：A=卡片优先（现有体验），B=角标优先（前端另做）。
     *
     * 种子取主体本身（登录 u<id>、游客 v<visitor>）：同一主体永远同一组，
     * 不会因为刷新/跨天跳组，保证看板上 A/B 两臂的人群是稳定的。
     */
    public static function variantKey(int $userId, string $visitorId): string
    {
        $seed = $userId > 0 ? 'u' . $userId : 'v' . self::normalizeVisitor($visitorId);

        return crc32($seed) % 2 === 0 ? 'A' : 'B';
    }

    /**
     * 解析游客标识：优先 X-Guest-Id（≤64、仅 [A-Za-z0-9_-]），否则 md5(ip|ua)。
     */
    public static function resolveVisitorId(string $guestHeader, string $ip, string $userAgent): string
    {
        $guest = trim($guestHeader);
        if ($guest !== '' && strlen($guest) <= 64 && preg_match('/^[A-Za-z0-9_-]+$/', $guest) === 1) {
            return $guest;
        }
        return md5($ip . '|' . $userAgent);
    }

    private static function doPick(int $userId, string $visitorId): ?array
    {
        $now = time();

        // 1. 频控先判：24h 内已有主动记录 → 不弹（顺带拿到已主动过的 role_key 供选角排除）
        $recentRoleKeys = self::logQuery($userId, $visitorId)
            ->where('shown_at', '>=', $now - self::SHOW_INTERVAL_SECONDS)
            ->column('role_key');
        if (!empty($recentRoleKeys)) {
            return null;
        }

        $dismissed = self::logQuery($userId, $visitorId)
            ->where('shown_at', '>=', $now - self::SILENCE_SECONDS)
            ->where('dismissed', 1)
            ->count();
        if ((int) $dismissed >= self::SILENCE_DISMISS_LIMIT) {
            return null;
        }

        // 2. 已登录且聊过：历史加权选角，查不到就换下一名（最多 5 个）
        if ($userId > 0) {
            $role = self::pickFromHistory($userId, $recentRoleKeys);
            if ($role !== null) {
                return self::payload($role, self::SOURCE_HISTORY, $userId, $visitorId);
            }
        }

        // 3. 已登录无历史 / 未登录：canonical 角色池随机（历史候选全部失效时也落到这里）
        $source = $userId > 0 ? self::SOURCE_FEATURED : self::SOURCE_GUEST;
        $role   = self::pickFeatured();
        if ($role === null) {
            return null;
        }

        return self::payload($role, $source, $userId, $visitorId);
    }

    /**
     * 已登录 + 有历史：score = 0.5*recency + 0.3*min(cnt/20,1) + 0.2*rand()，
     * recency = max(0, 1 - ageHours/168)。
     *
     * @param array<int, mixed> $recentRoleKeys 24h 内已主动过的 role_key（正常为空，防御性排除）
     * @return array{role_key:string,name:string,cover:string,href:string,mood:string}|null
     */
    private static function pickFromHistory(int $userId, array $recentRoleKeys): ?array
    {
        $since = date('Y-m-d H:i:s', time() - self::HISTORY_SECONDS);
        $rows  = Db::connect(self::CONNECTION)->table('lp_ai_chat_message')
            ->where('user_id', $userId)
            ->where('created_at', '>=', $since)
            ->fieldRaw('content_id, role_key, MAX(id) AS last_id, COUNT(*) AS cnt, MAX(created_at) AS last_at')
            ->group('content_id, role_key')
            ->order('last_id', 'desc')
            ->limit(self::HISTORY_GROUPS)
            ->select()->toArray();

        if (empty($rows)) {
            return null;
        }

        $skip = array_fill_keys(array_map('strval', $recentRoleKeys), true);
        $now  = time();
        $candidates = [];

        foreach ($rows as $row) {
            $roleKey   = trim((string) ($row['role_key'] ?? ''));
            $contentId = (int) ($row['content_id'] ?? 0);

            // 老数据里平台角色可能只写 content_id：按 PersonaProfileService 的习惯用数字串归一
            if ($roleKey === '' && $contentId > 0) {
                $roleKey = (string) $contentId;
            }
            if ($roleKey === '' || isset($skip[$roleKey])) {
                continue;
            }

            $lastAt   = strtotime((string) ($row['last_at'] ?? '')) ?: 0;
            $ageHours = $lastAt > 0 ? max(0.0, ($now - $lastAt) / 3600) : 168.0;
            $recency  = max(0.0, 1.0 - $ageHours / 168.0);
            $depth    = min(((int) ($row['cnt'] ?? 0)) / 20.0, 1.0);
            // mt_rand()/mt_getrandmax() ∈ [0,1)
            $score    = 0.5 * $recency + 0.3 * $depth + 0.2 * (mt_rand() / mt_getrandmax());

            $candidates[] = [
                'role_key'   => $roleKey,
                'content_id' => $contentId,
                'score'      => $score,
            ];
        }

        if (empty($candidates)) {
            return null;
        }

        usort($candidates, static fn(array $a, array $b): int => $b['score'] <=> $a['score']);

        $tried = 0;
        foreach ($candidates as $candidate) {
            if (++$tried > self::CANDIDATE_LIMIT) {
                break;
            }
            $role = self::resolveRole((string) $candidate['role_key'], (int) $candidate['content_id']);
            if ($role !== null) {
                return $role;
            }
        }

        return null;
    }

    /**
     * 首页 canonical 角色池：weigh desc, id desc 前 30 条随机一个。
     *
     * @return array{role_key:string,name:string,cover:string,href:string,mood:string}|null
     */
    private static function pickFeatured(): ?array
    {
        $rows = Db::connect(self::CONNECTION)->table('lp_home_character')
            ->whereBetween('id', [self::HOME_ID_MIN, self::HOME_ID_MAX])
            ->where('status', 1)
            ->order('weigh', 'desc')
            ->order('id', 'desc')
            ->limit(30)
            ->field(['id', 'name', 'cover_url', 'link_url', 'tags'])
            ->select()->toArray();

        if (empty($rows)) {
            return null;
        }

        return self::roleFromHome($rows[array_rand($rows)]);
    }

    /**
     * role_key → 角色展示信息；查不到返回 null（调用方换下一名）。
     *
     * @return array{role_key:string,name:string,cover:string,href:string,mood:string}|null
     */
    private static function resolveRole(string $roleKey, int $contentId): ?array
    {
        if (preg_match('/^home-(\d+)$/', $roleKey, $m) === 1) {
            $row = Db::connect(self::CONNECTION)->table('lp_home_character')
                ->where('id', (int) $m[1])
                ->where('status', 1)
                ->field(['id', 'name', 'cover_url', 'link_url', 'tags'])
                ->find();
            if (!is_array($row)) {
                return null;
            }
            return self::roleFromHome($row);
        }

        if ($contentId > 0) {
            $row = Db::connect(self::CONNECTION)->table('lp_ai_content')
                ->where('id', $contentId)
                ->field(['id', 'title', 'cover_url'])
                ->find();
            if (!is_array($row)) {
                return null;
            }
            return [
                'role_key' => $roleKey !== '' ? $roleKey : (string) $contentId,
                'name'     => (string) ($row['title'] ?? ''),
                'cover'    => (string) ($row['cover_url'] ?? ''),
                'href'     => './Chat.html?id=' . $contentId,
                'mood'     => '',
            ];
        }

        return null;
    }

    /**
     * @param array<string, mixed> $row lp_home_character 行
     * @return array{role_key:string,name:string,cover:string,href:string,mood:string}
     */
    private static function roleFromHome(array $row): array
    {
        $id = (int) ($row['id'] ?? 0);

        return [
            'role_key' => 'home-' . $id,
            'name'     => (string) ($row['name'] ?? ''),
            'cover'    => (string) ($row['cover_url'] ?? ''),
            'href'     => self::homeHref($id, (string) ($row['link_url'] ?? '')),
            'mood'     => self::moodFromTags((string) ($row['tags'] ?? '')),
        ];
    }

    /**
     * 站内 link_url（./Chat.html?id=...）直接用；否则回落到 ./Chat.html?id=home-<id>。
     */
    private static function homeHref(int $id, string $linkUrl): string
    {
        $link = trim($linkUrl);
        if ($link !== ''
            && preg_match('#^https?://#i', $link) !== 1
            && preg_match('#(^|/)Chat\.html\?id=[A-Za-z0-9_\-]+#', $link) === 1
        ) {
            return $link;
        }
        return './Chat.html?id=home-' . $id;
    }

    /**
     * tags 首标签 → 小写语气簇；认不出来返回 ''（兜底走 sweet）。
     * 兼容 JSON 数组（["Elegant"]）与旧的逗号分隔（Sweet,Girlfriend）。
     */
    private static function moodFromTags(string $tags): string
    {
        $raw = trim($tags);
        if ($raw === '') {
            return '';
        }

        $first = '';
        $decoded = json_decode($raw, true);
        if (is_array($decoded)) {
            $first = (string) ($decoded[0] ?? '');
        } elseif (is_string($decoded)) {
            $first = $decoded;
        } elseif (json_last_error() !== JSON_ERROR_NONE) {
            $first = (string) explode(',', $raw)[0];
        }

        $mood = strtolower(trim($first));
        return isset(self::FALLBACK_TEXTS[$mood]) ? $mood : '';
    }

    /**
     * 文案：运营表命中优先，缺记录/缺表时用同簇兜底模板。
     */
    private static function textFor(string $roleKey, string $mood, string $name): string
    {
        try {
            $row = Db::connect(self::CONNECTION)->table('lp_home_greeting')
                ->where('role_key', $roleKey)
                ->where('status', 1)
                ->orderRaw('rand()')
                ->field('text')
                ->find();
            $text = is_array($row) ? trim((string) ($row['text'] ?? '')) : '';
            if ($text !== '') {
                return $text;
            }
        } catch (\Throwable) {
            // 建表脚本还没跑时不拖垮整个浮层，直接用兜底文案
        }

        return self::fallbackText($roleKey, $mood, $name);
    }

    /**
     * 兜底文案：按簇取模板，用 role_key + 小时做稳定散列，避免同一角色每次都同一句。
     */
    private static function fallbackText(string $roleKey, string $mood, string $name): string
    {
        $cluster = isset(self::FALLBACK_TEXTS[$mood]) ? $mood : 'sweet';
        $list    = self::FALLBACK_TEXTS[$cluster];
        $seed    = (int) hexdec(substr(md5($roleKey . '|' . date('YmdH')), 0, 8));
        $text    = $list[$seed % count($list)];

        return str_replace('{name}', $name !== '' ? $name : 'me', $text);
    }

    /**
     * @param array{role_key:string,name:string,cover:string,href:string,mood:string} $role
     * @return array{role_key:string,name:string,cover:string,text:string,href:string,source:string,variant:string,delay:int,unread:int}
     */
    private static function payload(array $role, string $source, int $userId, string $visitorId): array
    {
        $roleKey = (string) $role['role_key'];
        $text    = self::textFor($roleKey, (string) ($role['mood'] ?? ''), (string) $role['name']);
        $variant = self::variantKey($userId, $visitorId);

        // 先拿到文案再落记录：文案查询失败时不会白占 24h 频控
        self::insertLog($userId, $visitorId, $roleKey, $source, $variant);

        return [
            'role_key' => $roleKey,
            'name'     => (string) $role['name'],
            'cover'    => (string) $role['cover'],
            'text'     => $text,
            'href'     => (string) $role['href'],
            'source'   => $source,
            'variant'  => $variant,
            'delay'    => self::DELAY_BY_SOURCE[$source] ?? 6,
            'unread'   => 1,
        ];
    }

    /**
     * 频控日志查询：登录按 user_id，游客按 visitor（服务端归零点之外的数据不串号）。
     */
    private static function logQuery(int $userId, string $visitorId)
    {
        $query = Db::connect(self::CONNECTION)->table('lp_greeting_log');
        if ($userId > 0) {
            return $query->where('user_id', $userId);
        }
        return $query->where('user_id', 0)->where('visitor', $visitorId);
    }

    /**
     * pick 命中时立刻落一条记录：24h 频控靠它，前端 shown 事件只做补写。
     *
     * variant 是 P1 新增列：迁移没跑时第一次带列写入会 42S22/1054，
     * 这里退回老结构再写一次，并把「列缺失」记进静态标记，后续不再逐条重试。
     */
    private static function insertLog(int $userId, string $visitorId, string $roleKey, string $source, string $variant = ''): void
    {
        $row = [
            'user_id'    => max(0, $userId),
            'visitor'    => $userId > 0 ? '' : $visitorId,
            'role_key'   => $roleKey,
            'source'     => $source,
            'shown_at'   => time(),
            'clicked_at' => 0,
            'dismissed'  => 0,
        ];

        if (self::$logHasVariant && $variant !== '') {
            try {
                Db::connect(self::CONNECTION)->table('lp_greeting_log')->insert($row + ['variant' => $variant]);
                return;
            } catch (\Throwable $e) {
                if (self::isMissingColumn($e, 'variant')) {
                    self::$logHasVariant = false;
                    Log::warning('[greeting] lp_greeting_log.variant 列不存在，降级为旧结构写入: ' . $e->getMessage());
                } else {
                    // 非缺列错误（锁等待/连接抖动等）也退回一次，避免这条日志直接丢掉
                    Log::warning('[greeting] 带 variant 写入失败，退回旧结构重试: ' . $e->getMessage());
                }
            }
        }

        Db::connect(self::CONNECTION)->table('lp_greeting_log')->insert($row);
    }

    /**
     * 写 entered_at（进聊转化）。列缺失时按「只更新其它字段」降级：
     * 把还是 0 的 shown_at 补上，保证这条日志至少有一次有效时间戳，
     * 不会因为迁移没跑让整个事件报错。
     */
    private static function markEntered(int $id, int $now): void
    {
        if (self::$logHasEntered) {
            try {
                Db::connect(self::CONNECTION)->table('lp_greeting_log')->where('id', $id)->update(['entered_at' => $now]);
                return;
            } catch (\Throwable $e) {
                if (!self::isMissingColumn($e, 'entered_at')) {
                    throw $e;
                }
                self::$logHasEntered = false;
                Log::warning('[greeting] lp_greeting_log.entered_at 列不存在，降级只补 shown_at: ' . $e->getMessage());
            }
        }

        Db::connect(self::CONNECTION)->table('lp_greeting_log')
            ->where('id', $id)
            ->where('shown_at', 0)
            ->update(['shown_at' => $now]);
    }

    /**
     * 判断异常是不是「列不存在」：PDO 的 SQLSTATE 42S22 / MySQL errno 1054，
     * 以及部分驱动只在 message 里带 SQLSTATE 的情况。
     */
    private static function isMissingColumn(\Throwable $e, string $column): bool
    {
        $code = (string) $e->getCode();
        if ($code === '42S22' || $code === '1054') {
            return true;
        }

        $message = $e->getMessage();
        if (strpos($message, '42S22') !== false) {
            return true;
        }

        return stripos($message, 'Unknown column') !== false && stripos($message, $column) !== false;
    }

    private static function normalizeVisitor(string $visitorId): string
    {
        $visitorId = trim($visitorId);
        if ($visitorId === '' || strlen($visitorId) > 64) {
            return '';
        }
        return preg_match('/^[A-Za-z0-9_-]+$/', $visitorId) === 1 ? $visitorId : '';
    }
}
