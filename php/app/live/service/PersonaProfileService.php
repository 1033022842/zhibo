<?php

declare(strict_types=1);

namespace app\live\service;

use app\common\library\media\Media;

/**
 * 角色资料解析（纯逻辑，可脱离数据库做本地回归）。
 *
 * role_key 是两套 id 空间的联合键，同号大量冲突（线上实测 home-99 = Chelsea，
 * 而 lp_ai_content.id=99 = Rita），所以必须按前缀分表，禁止互相当同一个人：
 *   home-N → lp_home_character（首页推荐角色，与 Home::characters 同源）
 *   N      → lp_ai_content（平台内容角色，保留旧字段映射）
 *   my-N / 空 / 其它 → 无服务端资料（自建角色由前端本地人设缓存补）
 * home-N 查不到启用行时保持空身份，绝不回落到 lp_ai_content 同号内容。
 */
final class PersonaProfileService
{
    public const KIND_HOME    = 'home';
    public const KIND_CONTENT = 'content';
    public const KIND_NONE    = 'none';

    /** 首页素材索引有效期（秒）：对象后补上传后最多 10 分钟内生效 */
    private const MEDIA_INDEX_TTL = 600;

    /** 建索引失败（S3 抖动 / 无 app 上下文）时的短有效期（秒）：别把「没有素材」钉死 10 分钟 */
    private const MEDIA_INDEX_FAIL_TTL = 60;

    /** 旧索引最多还能顶多久（秒）：超过就同步重建，避免素材增删长期不生效 */
    private const MEDIA_INDEX_STALE_MAX_AGE = 86400;

    /**
     * 首页素材索引进程内缓存
     * ['loops' => ['<name 小写>' => true], 'previews' => [<home id> => true]]
     *
     * @var array{loops: array<string, bool>, previews: array<int, bool>}|null
     */
    private static ?array $homeMediaIndex = null;

    /** 进程内索引的过期时间戳（time() 比较；0 = 无有效缓存） */
    private static int $homeMediaIndexExpire = 0;

    /** 索引文件缓存路径；null=尚未解析，''=不可用（只用进程内缓存） */
    private static ?string $homeMediaIndexFile = null;

    /**
     * 首页角色的人工确认补充配置（只按 id+name 双键命中，避免同号串角）。
     *
     * Elise（canonical id=101）的 link_url 是 ./Girls.html，没有可验证的
     * Chat.html 数字别名，且 lp_ai_content.id=2 处于禁用状态，不能自动关联；
     * 剧情来自已核实的人设原文，只在这一行同时满足 id+name 时生效。
     *
     * @var array<string, array<string, string>>
     */
    private const HOME_OVERRIDES = [
        '101:Elise' => [
            'scenario' => 'You\'re the last customer in the dessert shop and Elise is closing. She dims the lights, locks the door, and comes back with two plates: one for you, one she made and never sold. "I wanted someone to eat this with," she says. "Sit down."',
        ],
    ];

    /**
     * @return array{kind:string, id:int}
     */
    public static function parseRoleKey(string $raw): array
    {
        $raw = trim($raw);
        if (preg_match('/^home-(\d+)$/', $raw, $m) === 1) {
            return ['kind' => self::KIND_HOME, 'id' => (int) $m[1]];
        }
        if (preg_match('/^\d+$/', $raw, $m) === 1) {
            return ['kind' => self::KIND_CONTENT, 'id' => (int) $m[0]];
        }
        return ['kind' => self::KIND_NONE, 'id' => 0];
    }

    /**
     * 从 link_url 里取「本地 Chat.html?id=home-N」声明的数字 N。
     *
     * 只认站内相对路径；外站 / 绝对 URL / Girls.html 等一律返回 0，
     * 避免把别的站点或栏目链接误当成本站角色别名。
     */
    public static function linkContentId(?string $linkUrl): int
    {
        $link = trim((string) $linkUrl);
        if ($link === '' || strlen($link) > 500) {
            return 0;
        }
        // 协议、协议相对 //host、反斜杠路径都算站外
        if (preg_match('~^[a-z][a-z0-9+.\-]*:~i', $link) === 1 || strpos($link, '//') === 0 || strpos($link, '\\') !== false) {
            return 0;
        }
        $path = (string) parse_url($link, PHP_URL_PATH);
        if ($path === '' || strpos($path, '..') !== false || strcasecmp(basename($path), 'Chat.html') !== 0) {
            return 0;
        }
        $query = (string) parse_url($link, PHP_URL_QUERY);
        if ($query === '') {
            return 0;
        }
        // id 只能出现一次，重复参数视为配置冲突
        if (preg_match_all('/(?:^|&)id=/', $query) !== 1) {
            return 0;
        }
        parse_str($query, $q);
        if (!isset($q['id']) || !is_string($q['id'])) {
            return 0;
        }
        if (preg_match('/^home-(\d+)$/', trim($q['id']), $m) !== 1) {
            return 0;
        }
        return (int) $m[1];
    }

    /**
     * 从 link_url 的 content=<数字> 取显式内容 id。
     *
     * 只在站内相对 Chat.html、content 出现一次、值在 1..100000 时生效；否则返回 0。
     */
    public static function explicitContentId(?string $linkUrl): int
    {
        $link = trim((string) $linkUrl);
        if ($link === '' || strlen($link) > 500) {
            return 0;
        }
        // 协议、协议相对 //host、反斜杠路径都算站外（与 linkContentId 一致）
        if (preg_match('~^[a-z][a-z0-9+.\-]*:~i', $link) === 1 || strpos($link, '//') === 0 || strpos($link, '\\') !== false) {
            return 0;
        }
        $path = (string) parse_url($link, PHP_URL_PATH);
        if ($path === '' || strpos($path, '..') !== false || strcasecmp(basename($path), 'Chat.html') !== 0) {
            return 0;
        }
        $query = (string) parse_url($link, PHP_URL_QUERY);
        if ($query === '') {
            return 0;
        }
        // content 只能出现一次，重复参数视为配置冲突
        if (preg_match_all('/(?:^|&)content=/', $query) !== 1) {
            return 0;
        }
        parse_str($query, $q);
        if (!isset($q['content']) || !is_string($q['content']) || preg_match('/^\d+$/', $q['content']) !== 1) {
            return 0;
        }
        $cid = (int) $q['content'];
        return ($cid > 0 && $cid <= 100000) ? $cid : 0;
    }

    /**
     * 角色内容引用：优先显式 content=<N>，否则回退旧的 home-N 数字语义。
     */
    public static function contentRef(?string $linkUrl): int
    {
        $explicit = self::explicitContentId($linkUrl);
        return $explicit > 0 ? $explicit : self::linkContentId($linkUrl);
    }

    /**
     * 统一解析 home-N：真实行优先（含禁用占位）→ link_url 显式别名。
     *
     * 别名必须同时通过内容核证（内容行 id=别名、status=1、title 与首页 name
     * 严格一致），未核证的别名不改变任何身份/素材。返回的 key 是可用于
     * 素材目录的 canonical 首页键；row 为 null 表示该键无可用身份。
     *
     * @param array<int, array<string, mixed>>       $rows          全部首页行（含 status）
     * @param int                                    $keyId         home-N 的数字部分
     * @param (callable(int): (array<string,mixed>|null))|null $contentLookup
     * @return array{key:string, id:int, row:array<string,mixed>|null, content_id:int, content:array<string,mixed>|null, via_alias:bool}
     */
    public static function resolveHomeIdentity(array $rows, int $keyId, ?callable $contentLookup = null): array
    {
        $empty = [
            'key' => 'home-' . $keyId, 'id' => 0, 'row' => null,
            'content_id' => 0, 'content' => null, 'via_alias' => false,
        ];
        if ($keyId <= 0) {
            return $empty;
        }

        $exact = null;
        foreach ($rows as $row) {
            if (is_array($row) && (int) ($row['id'] ?? 0) === $keyId) {
                $exact = $row;
                break;
            }
        }
        if ($exact !== null) {
            // 精确真实行即使禁用也占位：不能把该键让给别的角色的别名
            if ((int) ($exact['status'] ?? 0) !== 1) {
                return $empty;
            }
            $cid     = self::contentRef((string) ($exact['link_url'] ?? ''));
            $content = ($cid > 0 && $contentLookup !== null) ? $contentLookup($cid) : null;
            return [
                'key' => 'home-' . $keyId, 'id' => $keyId, 'row' => $exact,
                'content_id' => $cid, 'content' => $content ?: null, 'via_alias' => false,
            ];
        }

        $hit = self::resolveHomeAlias($rows, $keyId);
        if ($hit === null) {
            return $empty;
        }
        $cid     = self::contentRef((string) ($hit['link_url'] ?? ''));
        $content = ($cid > 0 && $contentLookup !== null) ? $contentLookup($cid) : null;
        // 未核证的别名不改变身份：内容必须存在、启用、id 对得上且 title 与首页名一致
        // content=<N> 显式绑定的行，其内容 id 就是旧深链使用的别名（home-N 里的 N），$cid 与 $keyId 语义仍成立
        if ($cid !== $keyId || !self::isVerifiedContent($hit, $content)) {
            return $empty;
        }
        return [
            'key' => 'home-' . (int) $hit['id'], 'id' => (int) $hit['id'], 'row' => $hit,
            'content_id' => $cid, 'content' => $content, 'via_alias' => true,
        ];
    }

    /**
     * 内容行是否可被该首页行安全使用：显式链接、启用、title 严格同名。
     *
     * @param array<string, mixed>      $homeRow
     * @param array<string, mixed>|null $contentRow
     */
    public static function isVerifiedContent(array $homeRow, ?array $contentRow): bool
    {
        if ($contentRow === null) {
            return false;
        }
        $cid = self::contentRef((string) ($homeRow['link_url'] ?? ''));
        return $cid > 0
            && (int) ($contentRow['id'] ?? 0) === $cid
            && (int) ($contentRow['status'] ?? 0) === 1
            && (string) ($contentRow['title'] ?? '') === trim((string) ($homeRow['name'] ?? ''));
    }

    /**
     * 把 home-N 别名解析到唯一启用、且 link_url 显式声明该别名的首页角色行。
     *
     * 约束：
     *  - 任何真实行（含禁用行）占用 id=N 时，N 是角色键而不是别名，直接不解析；
     *  - 声明该别名的行必须唯一，重复即冲突；
     *  - 目标行必须 status=1；
     *  - 只接受本地 Chat.html?id=home-N（见 linkContentId）或 content=N（见 explicitContentId）。
     *
     * @param array<int, array<string, mixed>> $rows 首页角色行（含 status / link_url）
     * @return array<string, mixed>|null
     */
    public static function resolveHomeAlias(array $rows, int $aliasId): ?array
    {
        if ($aliasId <= 0) {
            return null;
        }
        $candidates = [];
        foreach ($rows as $row) {
            if (!is_array($row)) {
                continue;
            }
            if ((int) ($row['id'] ?? 0) === $aliasId) {
                // 静态键被真实角色（启用或禁用）占用，别名不能改指别人
                return null;
            }
            // 旧键可能来自导航 id（home-N），也可能来自显式内容绑定（content=N）
            if (self::linkContentId((string) ($row['link_url'] ?? '')) === $aliasId || self::explicitContentId((string) ($row['link_url'] ?? '')) === $aliasId) {
                $candidates[] = $row;
            }
        }
        if (count($candidates) !== 1) {
            return null;
        }
        $hit = $candidates[0];
        return (int) ($hit['status'] ?? 0) === 1 ? $hit : null;
    }

    /**
     * 是否后台生成用的结构化人设提示串（Appearance: / Personality: / Speaking style: ...）。
     * 这类文本只给模型用，不能直接展示到 Profile 简介。
     */
    public static function isPromptDescription(string $desc): bool
    {
        return preg_match(
            '/(^|\n)\s*(appearance|personality|speaking style|ethnicity|hobbies|relationship|scenario)\s*:/i',
            $desc
        ) === 1;
    }

    /**
     * 首页角色可展示的短简介：真实简介优先；生成用提示串则回退 tagline。
     *
     * @param array<string, mixed>|null $row
     */
    public static function homeShortDescription(?array $row): string
    {
        if ($row === null) {
            return '';
        }
        $desc = trim((string) ($row['description'] ?? ''));
        if ($desc !== '' && !self::isPromptDescription($desc)) {
            return $desc;
        }
        return trim((string) ($row['tagline'] ?? ''));
    }

    /**
     * 用已验证的内容行补齐剧情 / 简介 / 完整属性，但身份仍用首页行。
     *
     * 通过条件（全部满足才写入）：
     *  - 首页行 link_url 显式声明了该内容的数字 id；
     *  - lp_ai_content.title 与首页 name 严格一致（区分大小写）；
     *  - lp_ai_content.status=1（禁用内容不隐式启用）。
     *
     * @param array<string, mixed>      $out
     * @param array<string, mixed>      $homeRow
     * @param array<string, mixed>|null $contentRow
     */
    public static function mergeVerifiedContent(array &$out, array $homeRow, ?array $contentRow): void
    {
        if ($contentRow === null) {
            return;
        }
        $homeName = trim((string) ($homeRow['name'] ?? ''));
        $title    = (string) ($contentRow['title'] ?? '');
        $contentId = (int) ($contentRow['id'] ?? 0);
        if ($homeName === '' || $contentId <= 0 || $title !== $homeName) {
            return;
        }
        if (!self::isVerifiedContent($homeRow, $contentRow)) {
            return;
        }

        self::applyContentRow($out, $contentRow);

        // 身份保持首页行：名字 / 封面 / 动图。内容表封面绝不借给首页身份（空也不借）。
        $out['name'] = $homeName;
        $out['cover'] = (string) ($homeRow['cover_url'] ?? '');
        // 同上：动图按首页身份给，但对象不存在就不下发（老角色没有 loop.mp4）
        $out['loop_url'] = self::homeLoopUrl($homeName);

        // 简介：内容行的短简介优先（结构化提示串同样不展示）；否则真实首页简介；再否则 tagline
        $contentDesc = trim((string) ($contentRow['description'] ?? ''));
        $homeDesc    = trim((string) ($homeRow['description'] ?? ''));
        if ($contentDesc !== '' && !self::isPromptDescription($contentDesc)) {
            $out['description'] = $contentDesc;
        } elseif ($homeDesc !== '' && !self::isPromptDescription($homeDesc)) {
            $out['description'] = $homeDesc;
        } else {
            $out['description'] = trim((string) ($homeRow['tagline'] ?? ''));
        }
    }

    /**
     * 应用人工确认的首页角色补充配置（id + name 双键，避免同号串角）。
     *
     * @param array<string, mixed> $out
     * @param array<string, mixed> $row
     */
    public static function applyHomeOverride(array &$out, array $row): void
    {
        $key = (int) ($row['id'] ?? 0) . ':' . (string) ($row['name'] ?? '');
        if (!isset(self::HOME_OVERRIDES[$key])) {
            return;
        }
        if (($out['name'] ?? '') !== (string) ($row['name'] ?? '')) {
            return;
        }
        $allowed = ['age', 'ethnicity', 'personality', 'hobbies', 'relationship', 'scenario', 'description'];
        foreach (self::HOME_OVERRIDES[$key] as $field => $value) {
            if (in_array($field, $allowed, true) && is_string($value) && $value !== '') {
                $out[$field] = $value;
            }
        }
    }

    /**
     * 填充首页推荐角色（lp_home_character）。
     *
     * @param array<string, mixed>       $out
     * @param array<string, mixed>|null  $row
     */
    public static function applyHomeRow(array &$out, ?array $row): void
    {
        // 缺失 / 已禁用：id 空间不同，同数字的 lp_ai_content 是另一个人，不能兜底
        if ($row === null) {
            return;
        }
        $name = (string) ($row['name'] ?? '');
        $out['name'] = $name;
        $out['age']  = (string) ($row['age'] ?? '');

        // description 可能是后台生成用的 Appearance/Personality 提示串，不对外展示
        $out['description'] = self::homeShortDescription($row);
        $out['cover']       = (string) ($row['cover_url'] ?? '');

        // 素材命名约定与 Home::characters / chat-pfp-loop.js 一致：ai_media/<name>/loop.mp4
        // 但老角色没有这个对象（对象存储里只有新欧美角色的 loop.mp4），无条件下发会让前端
        // 白等一次必然 404 的请求；所以交给 homeLoopUrl 先确认对象真实存在。
        $out['loop_url'] = self::homeLoopUrl($name);
        // lp_home_character 没有族裔 / 性格 / 爱好 / 关系 / 场景字段：
        // 不按同名或同号去借 lp_ai_content 的人设（会再次串成另一个角色）。
    }

    /**
     * 首页角色动图地址：对象存储里确实存在 loop.mp4 才下发。
     *
     * 背景：素材约定是 ai_media/<name>/loop.mp4，但只有新欧美角色真的上传了这个对象，
     * 老角色（home-56 Yukimura Alice / home-23 Elena / home-52 Amamiya Murasaki …）没有；
     * 签名后变成 https://media.<site>/sec/<project>/ai_media/<name>/loop.mp4 → 404，
     * chat-pfp-loop.js 还要为它空等一次请求，浏览器侧表现为 ERR_BLOCKED_BY_ORB 反复重试。
     *
     * 存在性判断改为查 homeMediaIndex()：一次 list 得出全量 loops（进程内 + 文件缓存 10 分钟），
     * 不再按 name 逐个 HEAD。
     *
     * 本地存储模式（Media::enabled() 为 false）行为不变：直接返回候选路径。
     * 纯 CLI 回归环境没有 ThinkPHP 应用上下文（config()/app() 未定义），同样按本地模式处理。
     *
     * @param string $name 首页角色名，原样拼进路径（key 里就是空格，不做 urlencode）
     */
    private static function homeLoopUrl(string $name): string
    {
        if (trim($name) === '') {
            return '';
        }
        $candidate = '/storage/ai_media/' . $name . '/loop.mp4';

        // 未启用独立存储：保持原行为（本地 /storage 目录直接可用）
        if (!self::mediaEnabled()) {
            return $candidate;
        }

        // 索引键统一小写：对象目录是 'Yukimura Alice'，查表时不区分大小写
        $index = self::homeMediaIndex();

        return isset($index['loops'][strtolower(trim($name))]) ? $candidate : '';
    }

    /** Home::characters 用的公开包装：索引里没有这个角色的 loop.mp4 就返回 '' */
    public static function loopUrlForName(string $name): string
    {
        return self::homeLoopUrl($name);
    }

    /**
     * 首页卡片悬停预览视频：只有对象存储里真有 chat_gifts/home-<id>/preview_sd.mp4 才下发。
     *
     * 与 loop 不同，这里不能退化成「猜路径」：老角色根本没有该目录，给了就是必然 404。
     * 索引缺失（本地模式 / S3 不可达）时返回 ''，宁可不给预览。
     */
    public static function previewUrlForHomeId(int $id): string
    {
        if ($id <= 0) {
            return '';
        }
        $index = self::homeMediaIndex();
        if (!isset($index['previews'][$id])) {
            return '';
        }

        return '/storage/chat_gifts/home-' . $id . '/preview_sd.mp4';
    }

    /** Media::enabled() 的安全包装：CLI / 无 app 上下文抛错时按「未启用」处理 */
    private static function mediaEnabled(): bool
    {
        try {
            return Media::enabled();
        } catch (\Throwable $e) {
            return false;
        }
    }

    /**
     * 首页素材索引：一次 list 得出全量 loops / previews，避免逐行 HEAD。
     *
     * 结构：['loops' => ['<name 小写>' => true], 'previews' => [<home id> => true]]
     * 命中顺序：进程内缓存 → runtime/cache/home_media_index.json → 现建（两次 list）。
     * 任何异常（未接对象存储 / CLI 无 app 上下文 / config() 未定义 / S3 不可达）都吞掉并
     * 降级为空索引，接口绝不因此 500；失败的空结果只缓存 60 秒（ok=false），成功缓存 600 秒。
     *
     * @return array{loops: array<string, bool>, previews: array<int, bool>}
     */
    private static function homeMediaIndex(): array
    {
        $now = time();
        if (self::$homeMediaIndex !== null && $now < self::$homeMediaIndexExpire) {
            return self::$homeMediaIndex;
        }

        // 未启用独立存储：本地 /storage 目录就是事实，不需要也不该去 list 对象存储
        if (!self::mediaEnabled()) {
            return ['loops' => [], 'previews' => []];
        }

        $file = self::homeMediaIndexFile();
        if ($file !== '') {
            $cached = self::readMediaIndexCache($file, $now);
            if ($cached !== null) {
                self::$homeMediaIndex       = $cached['index'];
                self::$homeMediaIndexExpire = $cached['expires'];

                return self::$homeMediaIndex;
            }
            // 过期但还能解析：先用旧索引把响应发出去，响应结束后再重建。
            // 建索引要两次 list（线上实测 ~3s），绝不能压在这个请求的 TTFB 上。
            $stale = self::readMediaIndexCache($file, $now, true);
            if ($stale !== null) {
                self::$homeMediaIndex       = $stale['index'];
                self::$homeMediaIndexExpire = $now + 5; // 本进程内 5 秒内不重复重建
                self::scheduleIndexRebuild();

                return self::$homeMediaIndex;
            }
        }

        $built = self::buildHomeMediaIndex();
        $ttl   = $built['ok'] ? self::MEDIA_INDEX_TTL : self::MEDIA_INDEX_FAIL_TTL;
        $index = ['loops' => $built['loops'], 'previews' => $built['previews']];

        if ($file !== '') {
            self::writeMediaIndexCache($file, [
                'loops'    => $index['loops'],
                'previews' => $index['previews'],
                'at'       => $now,
                'ok'       => $built['ok'],
            ]);
        }

        self::$homeMediaIndex       = $index;
        self::$homeMediaIndexExpire = $now + $ttl;

        return $index;
    }

    /** 后台重建是否已排队（同一请求只排一次） */
    private static bool $indexRebuildScheduled = false;

    /**
     * 把索引重建排到响应之后：php-fpm 下先 fastcgi_finish_request() 把页面发给浏览器，
     * 再花 ~3s 去 list 对象存储。拿不到 php-fpm（CLI / 其它 SAPI）就不排，交给下个请求同步建。
     */
    private static function scheduleIndexRebuild(): void
    {
        if (self::$indexRebuildScheduled) {
            return;
        }
        self::$indexRebuildScheduled = true;
        if (PHP_SAPI === 'cli' || !function_exists('fastcgi_finish_request')) {
            return;
        }
        register_shutdown_function(static function (): void {
            try {
                @fastcgi_finish_request();
            } catch (\Throwable $e) {
                // 非 php-fpm 环境没有这个函数：忽略，索引下次请求再建
            }
            self::rebuildMediaIndexNow();
        });
    }

    /**
     * 立刻重建并落盘：后台重建与运维手动刷新用。
     * 失败时按 ok=false 写盘（只顶 60 秒），不会把「没素材」钉死 10 分钟。
     */
    public static function rebuildMediaIndexNow(): void
    {
        if (!self::mediaEnabled()) {
            return;
        }
        $built = self::buildHomeMediaIndex();
        $index = ['loops' => $built['loops'], 'previews' => $built['previews']];
        $file  = self::homeMediaIndexFile();
        if ($file !== '') {
            self::writeMediaIndexCache($file, [
                'loops'    => $index['loops'],
                'previews' => $index['previews'],
                'at'       => time(),
                'ok'       => $built['ok'],
            ]);
        }
        self::$indexRebuildScheduled = false;
        self::$homeMediaIndex        = $index;
        self::$homeMediaIndexExpire  = time() + ($built['ok'] ? self::MEDIA_INDEX_TTL : self::MEDIA_INDEX_FAIL_TTL);
    }

    /**
     * 现建索引：两个目录各 list 一次。
     *
     * - ai_media/：key 以 /loop.mp4 结尾 → 倒数第二段目录名就是角色名（小写做键）；
     * - chat_gifts/：key 形如 .../chat_gifts/home-<N>/preview_sd.mp4 → 把 N 放进 previews。
     *
     * list() 内部出错只 break 不抛异常，所以「一条都没列到」也按失败处理（ok=false），
     * 只短缓存 60 秒，避免 S3 静默故障被当成「全站没有素材」记 10 分钟。
     *
     * @return array{loops: array<string, bool>, previews: array<int, bool>, ok: bool}
     */
    private static function buildHomeMediaIndex(): array
    {
        $loops    = [];
        $previews = [];
        try {
            foreach (Media::s3()->list(Media::keyFor('/storage/ai_media/')) as $key) {
                $key = (string) $key;
                if (substr($key, -9) !== '/loop.mp4') {
                    continue;
                }
                $dir  = substr($key, 0, -9); // .../ai_media/<Name>
                $pos  = strrpos($dir, '/');
                $name = $pos === false ? $dir : substr($dir, $pos + 1);
                if ($name !== '') {
                    $loops[strtolower($name)] = true;
                }
            }
            foreach (Media::s3()->list(Media::keyFor('/storage/chat_gifts/')) as $key) {
                if (preg_match('#(?:^|/)chat_gifts/home-(\d+)/preview_sd\.mp4$#', (string) $key, $m) === 1) {
                    $previews[(int) $m[1]] = true;
                }
            }
        } catch (\Throwable $e) {
            // S3 挂了 / 没有 config()：宁可这一轮不下发动图，也不要给前端必然 404 的地址
            return ['loops' => [], 'previews' => [], 'ok' => false];
        }

        return [
            'loops'    => $loops,
            'previews' => $previews,
            'ok'       => $loops !== [] || $previews !== [],
        ];
    }

    /**
     * 索引文件 runtime/cache/home_media_index.json；拿不到 runtime 目录时返回 ''（只用进程内缓存）。
     * CLI（`php tests/...` 只 require autoload）里 runtime_path() 通常不存在，这里必须能降级。
     * 读 / 写失败都不抛错。
     */
    private static function homeMediaIndexFile(): string
    {
        if (self::$homeMediaIndexFile !== null) {
            return self::$homeMediaIndexFile;
        }
        $root = '';
        try {
            if (function_exists('runtime_path')) {
                $root = (string) runtime_path();
            } elseif (function_exists('app')) {
                $root = (string) app()->getRuntimePath();
            }
        } catch (\Throwable $e) {
            $root = '';
        }
        if ($root === '') {
            return self::$homeMediaIndexFile = '';
        }
        $dir = rtrim($root, '/\\') . DIRECTORY_SEPARATOR . 'cache';
        if (!is_dir($dir)) {
            @mkdir($dir, 0755, true);
        }
        if (!is_dir($dir) || !is_writable($dir)) {
            return self::$homeMediaIndexFile = '';
        }

        return self::$homeMediaIndexFile = $dir . DIRECTORY_SEPARATOR . 'home_media_index.json';
    }

    /**
     * 读索引缓存；缺失 / 过期 / 结构不对都返回 null（调用方现建）。
     *
     * `ok` 缺省按成功算：手工写入的索引（测试 / 运维刷新）都当有效，有效期 600 秒。
     *
     * @return array{index: array{loops: array<string, bool>, previews: array<int, bool>}, expires: int}|null
     */
    private static function readMediaIndexCache(string $file, int $now, bool $allowStale = false): ?array
    {
        if (!is_file($file)) {
            return null;
        }
        $raw = @file_get_contents($file);
        if (!is_string($raw) || $raw === '') {
            return null;
        }
        $data = json_decode($raw, true);
        if (!is_array($data)
            || !is_array($data['loops'] ?? null)
            || !is_array($data['previews'] ?? null)
            || !isset($data['at'])) {
            return null;
        }
        $at  = (int) $data['at'];
        $ttl = (bool) ($data['ok'] ?? true) ? self::MEDIA_INDEX_TTL : self::MEDIA_INDEX_FAIL_TTL;
        $age = $now - $at;
        // at 缺失 / 来自未来（时钟回拨）：一律重建
        if ($at <= 0 || $age < 0) {
            return null;
        }
        // 过期：默认重建；$allowStale 时允许拿旧索引先服务（stale-while-revalidate），
        // 但超过 STALE_MAX_AGE 的旧数据不再可信，宁可等重建
        if ($age >= $ttl && (!$allowStale || $age > self::MEDIA_INDEX_STALE_MAX_AGE)) {
            return null;
        }

        $loops = [];
        foreach ($data['loops'] as $name => $flag) {
            if ($flag && is_string($name) && $name !== '') {
                $loops[strtolower($name)] = true;
            }
        }
        $previews = [];
        foreach ($data['previews'] as $id => $flag) {
            if ($flag && (int) $id > 0) {
                $previews[(int) $id] = true;
            }
        }

        return [
            'index'   => ['loops' => $loops, 'previews' => $previews],
            'expires' => $at + $ttl,
        ];
    }

    /**
     * 写索引缓存：<file>.<pid>.tmp + rename（与文件里既有缓存写法一致），写失败静默。
     *
     * @param array{loops: array<string, bool>, previews: array<int, bool>, at: int, ok: bool} $data
     */
    private static function writeMediaIndexCache(string $file, array $data): void
    {
        $tmp = $file . '.' . getmypid() . '.tmp';
        $ok  = @file_put_contents($tmp, json_encode($data, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));
        if ($ok === false) {
            return;
        }
        if (!@rename($tmp, $file)) {
            @unlink($tmp);
        }
    }

    /**
     * 仅供测试 / 运维手动刷新：清进程内索引并删掉文件缓存。
     * 正常请求路径不要调用（下一次调用会重新 list 两次对象存储）。
     */
    public static function resetHomeMediaCacheForTests(): void
    {
        self::$homeMediaIndex       = null;
        self::$homeMediaIndexExpire = 0;
        $file = self::homeMediaIndexFile();
        if ($file !== '' && is_file($file)) {
            @unlink($file);
        }
    }

    /**
     * 填充平台内容角色（lp_ai_content）。纯数字 role_key 的旧行为与字段保持不变。
     *
     * @param array<string, mixed>       $out
     * @param array<string, mixed>|null  $row
     */
    public static function applyContentRow(array &$out, ?array $row): void
    {
        if ($row === null) {
            return;
        }
        $out['name']        = (string) ($row['title'] ?? '');
        $out['description'] = (string) ($row['description'] ?? '');
        $out['cover']       = (string) ($row['cover_url'] ?? '');
        // 动态图（loop.mp4）：相对路径交由全局中间件转签名 URL。
        // 与首页角色同源：内容角色（纯数字 role_key，如 99 → Rita）也可能没有这个对象，
        // 签名后必然 404（浏览器侧 ERR_BLOCKED_BY_ORB 重试），所以同样按素材索引过滤。
        $out['loop_url']    = self::homeLoopUrl((string) $out['name']);

        $rawP = $row['personality'] ?? null;
        if (is_array($rawP)) {
            $p = $rawP; // 驱动/接口已解码时直接用，避免 array→string 警告
        } elseif (is_string($rawP) && $rawP !== '') {
            $p = json_decode($rawP, true);
        } else {
            $p = [];
        }
        if (is_array($p)) {
            $map = [
                '年龄' => 'age',
                '族裔' => 'ethnicity',
                '性格' => 'personality',
                '爱好' => 'hobbies',
                '关系' => 'relationship',
                '场景' => 'scenario',
            ];
            foreach ($map as $k => $field) {
                if (isset($p[$k]) && is_string($p[$k]) && $p[$k] !== '') {
                    $out[$field] = $p[$k];
                }
            }
        }
    }

    /**
     * 空资料骨架（保持 API data 结构不变）。
     *
     * @return array<string, string>
     */
    public static function blankProfile(string $raw): array
    {
        return [
            'role_key'     => $raw,
            'name'         => '',
            'age'          => '',
            'ethnicity'    => '',
            'personality'  => '',
            'hobbies'      => '',
            'relationship' => '',
            'scenario'     => '',
            'description'  => '',
            'cover'        => '',
            'loop_url'     => '',
        ];
    }
}
