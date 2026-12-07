<?php
declare(strict_types=1);

namespace app\live\service;

use GuzzleHttp\Client;
use think\facade\Db;
use think\facade\Log;

/**
 * Facebook 服务端回传（Conversions API）
 *
 * 浏览器端的 fbq 事件 + 服务端 CAPI 事件使用同一个 event_id 去重，避免重复计数。
 * 令牌来自「推广与像素」每条像素的「服务端回传令牌」字段（lp_promo_pixel.capi_token），
 * 只存在服务器，不会下发给前端。
 *
 * 全部逻辑都是「尽力而为」：配置缺失、网络失败都只会记日志，绝不影响注册/充值主流程。
 */
final class FbCapiService
{
    private const GRAPH   = 'https://graph.facebook.com/v21.0';
    private const TIMEOUT = 8;

    /** 与前端 tracking.js 的 PLATFORM_EVENTS 保持一致 */
    private const EVENTS = [
        'register'  => 'CompleteRegistration',
        'recharge'  => 'Purchase',
        'subscribe' => 'Subscribe',
        'login'     => 'Lead',
    ];

    /** 本次请求内缓存像素列表，避免重复查库 */
    private static ?array $pixels = null;

    /**
     * 回传一个转化事件
     *
     * @param string $key 事件键：register / recharge / subscribe / login
     * @param array  $ctx 上下文：
     *   email/phone/user_id/ip/ua/fbp/fbc/source_url  用户身份信息
     *   px        访客绑定的后台像素ID（?px=，可选）
     *   domain    来源域名（用于按域名匹配像素）
     *   event_id  与浏览器端相同的去重ID
     *   value/currency  金额（充值/订阅）
     *   test_code 测试事件编码（可选，只认显式传入；像素上的测试码仅给后台「测试回传」用）
     */
    public static function send(string $key, array $ctx = []): bool
    {
        $eventName = self::EVENTS[$key] ?? '';
        if ($eventName === '') {
            return false;
        }

        // 同一域名可能挂着多个像素（多个广告户各配一条域名），浏览器端 fbq 是逐个 init 的，
        // 服务端也必须逐个回传；只发第一条会让除排序最靠前以外的广告户永远收不到购物事件。
        $pixels = self::resolvePixels((string) ($ctx['px'] ?? ''), (string) ($ctx['domain'] ?? ''));
        if ($pixels === []) {
            Log::info('[capi] 跳过：未匹配到像素 key=' . $key
                . ' px=' . (string) ($ctx['px'] ?? '') . ' domain=' . (string) ($ctx['domain'] ?? ''));
            return false;
        }

        $userData = self::userData($ctx);
        if ($userData === []) {
            Log::info('[capi] 跳过：缺少用户标识 key=' . $key);
            return false;
        }

        $event = [
            'event_name'    => $eventName,
            'event_time'    => (int) ($ctx['event_time'] ?? time()),
            'action_source' => 'website',
            'user_data'     => $userData,
        ];
        $eventId = trim((string) ($ctx['event_id'] ?? ''));
        if ($eventId !== '') {
            $event['event_id'] = $eventId;
        }
        $sourceUrl = trim((string) ($ctx['source_url'] ?? ''));
        if ($sourceUrl !== '') {
            $event['event_source_url'] = $sourceUrl;
        }
        $custom = [];
        if (isset($ctx['value']) && is_numeric($ctx['value']) && (float) $ctx['value'] > 0) {
            $custom['value']    = (float) $ctx['value'];
            $custom['currency'] = (string) ($ctx['currency'] ?? 'USD');
        }
        if ($custom !== []) {
            $event['custom_data'] = $custom;
        }

        $payload = ['data' => [$event]];

        // 测试事件编码：只认调用方显式传入的值。
        // 像素的 test_code 只给后台「测试回传」(probe) 用，业务事件绝不能带，
        // 否则 Facebook 会把注册/购物当测试流量收下，广告户转化事件永远不激活。
        $testCode = trim((string) ($ctx['test_code'] ?? ''));
        if ($testCode !== '') {
            $payload['test_event_code'] = $testCode;
        }

        $okCount = 0;
        foreach ($pixels as $pixel) {
            $pixelId = trim((string) ($pixel['pixel_id'] ?? ''));
            $token   = trim((string) ($pixel['capi_token'] ?? ''));
            if ($pixelId === '' || $token === '') {
                Log::info('[capi] 跳过：像素未配置 pixel_id 或服务端回传令牌 key=' . $key . ' pixel_id=' . $pixelId);
                continue;
            }
            try {
                $client = new Client(['timeout' => self::TIMEOUT, 'http_errors' => false]);
                $resp   = $client->post(self::GRAPH . '/' . rawurlencode($pixelId) . '/events', [
                    'query' => ['access_token' => $token],
                    'json'  => $payload,
                ]);
                $body = (string) $resp->getBody();
                Log::info('[capi] ' . $key . ' → ' . $eventName
                    . ' pixel=' . $pixelId . ' http=' . $resp->getStatusCode()
                    . ' resp=' . mb_substr($body, 0, 300));
                if ($resp->getStatusCode() === 200) {
                    $okCount++;
                }
            } catch (\Throwable $e) {
                Log::warning('[capi] 回传失败 key=' . $key . ' pixel=' . $pixelId . ' err=' . $e->getMessage());
            }
        }
        return $okCount > 0;
    }

    /**
     * 后台「测试回传」：用该像素的 像素ID + 回传令牌 发一条测试事件，返回 Facebook 的原始响应
     * 返回：ok 是否成功 / http 状态码 / resp 原始响应（便于后台直接展示给运营排查）
     */
    public static function probe(array $pixel): array
    {
        $pixelId = trim((string) ($pixel['pixel_id'] ?? ''));
        $token   = trim((string) ($pixel['capi_token'] ?? ''));
        if ($pixelId === '' || $token === '') {
            return ['ok' => false, 'http' => 0, 'resp' => '该像素未配置「像素ID」或「服务端回传令牌」'];
        }

        $payload = ['data' => [[
            'event_name'    => 'CompleteRegistration',
            'event_time'    => time(),
            'action_source' => 'website',
            'event_id'      => 'admin-test-' . time(),
            'user_data'     => ['em' => [hash('sha256', 'capi-test@sugus.ai')]],
            'custom_data'   => ['value' => 0.01, 'currency' => 'USD'],
        ]]];
        $testCode = trim((string) ($pixel['test_code'] ?? ''));
        if ($testCode !== '') {
            $payload['test_event_code'] = $testCode;
        }

        try {
            $client = new Client(['timeout' => self::TIMEOUT, 'http_errors' => false]);
            $resp   = $client->post(self::GRAPH . '/' . rawurlencode($pixelId) . '/events', [
                'query' => ['access_token' => $token],
                'json'  => $payload,
            ]);
            $body = (string) $resp->getBody();
            $ok   = $resp->getStatusCode() === 200 && str_contains($body, '"events_received"');
            Log::info('[capi] probe pixel=' . $pixelId . ' http=' . $resp->getStatusCode() . ' resp=' . mb_substr($body, 0, 300));
            $out = ['ok' => $ok, 'http' => $resp->getStatusCode(), 'resp' => mb_substr($body, 0, 600)];
            // 失败时补一份自诊断：这个令牌属于谁、能不能读到这个像素
            if (!$ok) {
                $out['diag'] = self::diagnose($pixelId, $token);
            }
            return $out;
        } catch (\Throwable $e) {
            Log::warning('[capi] probe 异常 pixel=' . $pixelId . ' err=' . $e->getMessage());
            return ['ok' => false, 'http' => 0, 'resp' => $e->getMessage()];
        }
    }

    /**
     * 回传失败时的自诊断：确认「令牌身份」以及「该令牌能否读到这个像素」
     * 400 / code 100 / subcode 33 基本都是令牌与像素不属于同一资产
     */
    private static function diagnose(string $pixelId, string $token): string
    {
        $client = new Client(['timeout' => self::TIMEOUT, 'http_errors' => false]);
        $out    = [];

        // 1) 令牌属于哪个用户 / 系统用户
        try {
            $r = $client->get(self::GRAPH . '/me', [
                'query' => ['fields' => 'id,name', 'access_token' => $token],
            ]);
            $out[] = '① 令牌身份：HTTP ' . $r->getStatusCode() . ' → ' . mb_substr((string) $r->getBody(), 0, 200);
        } catch (\Throwable $e) {
            $out[] = '① 令牌身份查询异常：' . $e->getMessage();
        }

        // 2) 这个令牌能不能读到该像素（读不到 = 令牌不是在这个像素下生成的）
        try {
            $r = $client->get(self::GRAPH . '/' . rawurlencode($pixelId), [
                'query' => ['fields' => 'id,name', 'access_token' => $token],
            ]);
            $out[] = '② 读取像素：HTTP ' . $r->getStatusCode() . ' → ' . mb_substr((string) $r->getBody(), 0, 300);
        } catch (\Throwable $e) {
            $out[] = '② 读取像素异常：' . $e->getMessage();
        }

        $out[] = '③ 若②读不到该像素，说明令牌不是在这个像素的「设置 → 生成访问令牌」里生成的，需重新生成。';

        return implode("\n", $out);
    }

    /**
     * 选像素（复数）：px 精确命中只发那一条；否则把「域名命中的全部像素」都返回
     * （同一 pixel_id 配了多行时只留一条，避免重复计数）；都没命中时回落到
     * 「出现次数最多的 pixel_id」那一条，防止无归因订单彻底丢回传。
     *
     * 为什么要复数：同一个落地域名常被多个广告户各配一条像素，浏览器端 fbq 是
     * 逐个 init 的，服务端只发第一条就会出现「注册能收到、购物收不到」的错位。
     *
     * @return array<int, array<string, mixed>>
     */
    private static function resolvePixels(string $px, string $domain): array
    {
        $rows   = self::pixels();
        $px     = trim($px);
        $domain = self::normHost($domain);

        // ?px= 可能是渠道名之类的脏值（线上 reg_px 存过 "facebook"）
        if ($px !== '' && !ctype_digit($px)) {
            $isPixelId = false;
            foreach ($rows as $row) {
                if ((string) ($row['pixel_id'] ?? '') === $px) {
                    $isPixelId = true;
                    break;
                }
            }
            if (!$isPixelId) {
                $px = '';
            }
        }

        // 1) px 精确匹配（后台行 id 或像素 ID）：只认这一条
        if ($px !== '') {
            foreach ($rows as $row) {
                if ((string) $row['id'] === $px || (string) ($row['pixel_id'] ?? '') === $px) {
                    return [$row];
                }
            }
        }

        // 2) 来源域名匹配：收集全部命中行，按 pixel_id 去重
        if ($domain !== '') {
            $hits = [];
            $seen = [];
            foreach ($rows as $row) {
                $matched = false;
                foreach (preg_split('/[\s,;]+/', (string) ($row['domains'] ?? '')) ?: [] as $d) {
                    $d = trim($d);
                    if ($d === '') {
                        continue;
                    }
                    if ($d[0] === '*') {
                        $base = self::normHost(substr($d, 1));   // *.example.com → example.com
                        if ($base !== '' && ($domain === $base || str_ends_with($domain, '.' . $base))) {
                            $matched = true;
                            break;
                        }
                        continue;
                    }
                    if (self::normHost($d) === $domain) {
                        $matched = true;
                        break;
                    }
                }
                if (!$matched) {
                    continue;
                }
                $pid = trim((string) ($row['pixel_id'] ?? ''));
                if ($pid === '' || trim((string) ($row['capi_token'] ?? '')) === '') {
                    continue;
                }
                if (isset($seen[$pid])) {
                    continue;
                }
                $seen[$pid] = true;
                $hits[]     = $row;
            }
            if ($hits !== []) {
                usort($hits, static function (array $a, array $b): int {
                    return [(int) ($a['sort'] ?? 0), (int) ($a['id'] ?? 0)]
                        <=> [(int) ($b['sort'] ?? 0), (int) ($b['id'] ?? 0)];
                });
                if (count($hits) > 1) {
                    $pids = [];
                    foreach ($hits as $hit) {
                        $pids[] = (string) ($hit['pixel_id'] ?? '');
                    }
                    Log::info('[capi] 多像素分发 domain=' . $domain . ' pixels=' . implode(',', $pids));
                }
                return $hits;
            }
        }

        // 3) 兜底：选「同一 pixel_id 出现次数最多」的那一组（并列时 sort / id 升序取第一条）
        $usable = [];
        $counts = [];
        foreach ($rows as $row) {
            $pid = trim((string) ($row['pixel_id'] ?? ''));
            if ($pid === '' || trim((string) ($row['capi_token'] ?? '')) === '') {
                continue;
            }
            $usable[]     = $row;
            $counts[$pid] = ($counts[$pid] ?? 0) + 1;
        }
        if ($usable === []) {
            return [];
        }
        $bestPid  = '';
        $bestHits = 0;
        foreach ($counts as $pid => $hits) {
            if ($hits > $bestHits) {
                $bestHits = $hits;
                $bestPid  = (string) $pid;
            }
        }
        usort($usable, static function (array $a, array $b): int {
            return [(int) ($a['sort'] ?? 0), (int) ($a['id'] ?? 0)]
                <=> [(int) ($b['sort'] ?? 0), (int) ($b['id'] ?? 0)];
        });
        foreach ($usable as $row) {
            if ((string) ($row['pixel_id'] ?? '') !== $bestPid) {
                continue;
            }
            Log::info('[capi] 兜底像素 pixel=' . $bestPid . ' px=' . $px . ' domain=' . $domain);
            return [$row];
        }
        return [];
    }

    /**
     * 兼容入口：只要一条像素时用这个
     */
    private static function resolvePixel(string $px, string $domain): ?array
    {
        $pixels = self::resolvePixels($px, $domain);
        return $pixels === [] ? null : $pixels[0];
    }

    /** 域名归一化：去协议/路径、转小写、去首尾点（通配 *.xx 去 * 后剩 .xx）、去 www. 前缀，便于两侧对称比较 */
    private static function normHost(string $host): string
    {
        $host = strtolower(trim($host));
        if (str_contains($host, '//')) {
            $host = (string) (parse_url($host, PHP_URL_HOST) ?? '');
        }
        $host = trim($host, '.');
        if (str_starts_with($host, 'www.')) {
            $host = substr($host, 4);
        }
        return $host;
    }

    /** 启用中的 Facebook 像素 */
    private static function pixels(): array
    {
        if (self::$pixels === null) {
            try {
                self::$pixels = Db::connect('live_mysql')->table('lp_promo_pixel')
                    ->where('platform', 'facebook')
                    ->where('status', 1)
                    ->order('sort', 'asc')->order('id', 'asc')
                    ->select()->toArray();
            } catch (\Throwable $e) {
                self::$pixels = [];
            }
        }
        return self::$pixels;
    }

    /**
     * 按 FB 要求做规范化 + SHA256（邮箱小写去空格、手机号只留数字）
     */
    private static function userData(array $ctx): array
    {
        $ud = [];

        $em = strtolower(trim((string) ($ctx['email'] ?? '')));
        if ($em !== '') {
            $ud['em'] = [hash('sha256', $em)];
        }
        $ph = preg_replace('/\D+/', '', (string) ($ctx['phone'] ?? ''));
        if (is_string($ph) && $ph !== '') {
            $ud['ph'] = [hash('sha256', $ph)];
        }
        $uid = trim((string) ($ctx['user_id'] ?? ''));
        if ($uid !== '') {
            $ud['external_id'] = [hash('sha256', $uid)];
        }
        $ip = trim((string) ($ctx['ip'] ?? ''));
        if ($ip !== '') {
            $ud['client_ip_address'] = $ip;
        }
        $ua = trim((string) ($ctx['ua'] ?? ''));
        if ($ua !== '') {
            $ud['client_user_agent'] = $ua;
        }
        $fbp = trim((string) ($ctx['fbp'] ?? ''));
        if ($fbp !== '') {
            $ud['fbp'] = $fbp;
        }
        $fbc = trim((string) ($ctx['fbc'] ?? ''));
        if ($fbc !== '') {
            $ud['fbc'] = $fbc;
        }

        return $ud;
    }
}
