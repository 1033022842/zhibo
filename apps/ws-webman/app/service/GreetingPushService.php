<?php
declare(strict_types=1);

namespace app\service;

use app\websocket\protocol\MessageBuilder;
use app\websocket\protocol\ServerMessageType;
use Workerman\Connection\TcpConnection;
use Workerman\Timer;

/**
 * 首页角色「主动来消息」的服务端推送。
 *
 * 站点游客 / 登录用户在 /ws/ 上鉴权后发一次 greeting_watch，服务端去本机 PHP
 * 接口（默认 http://127.0.0.1/api/live/greeting）取一条问候，按 data.delay 秒后
 * 单次推给该连接：
 *   - code=00000 且 data 非空 → 定时推送（1..30 秒，非法回落 6 秒）；
 *   - data 为空（频控命中 / 没有可发角色）→ 立刻推一条 data=null，前端什么都不做；
 *   - 任何异常（curl 不存在、超时、坏 JSON、发送失败）→ 同样立刻推 data=null，
 *     绝不让异常冒到连接层。
 *
 * 每个连接最多一个定时器：重复 watch 覆盖旧的，onClose 必须 forget()。
 */
class GreetingPushService
{
    /** delay 合法区间与非法时的回落值（秒） */
    private const DELAY_MIN = 1;
    private const DELAY_MAX = 30;
    private const DELAY_FALLBACK = 6;

    /** 回源超时：连接 1 秒、整体 2 秒，宁可这次不弹也不能拖住事件循环 */
    private const CONNECT_TIMEOUT = 1;
    private const REQUEST_TIMEOUT = 2;

    private const DEFAULT_API = 'http://127.0.0.1/api/live/greeting';

    /** @var array<int, int> 连接 id => Timer id（每个连接最多一个） */
    private static array $timers = [];

    /**
     * 取一条问候并按 delay 定时推送；失败一律降级成 data=null，不抛异常。
     *
     * @param array<string, mixed> $session 完整 session（含 auth_mode/guest_id/access_token）
     */
    public function watch(TcpConnection $connection, array $session, string $traceId): void
    {
        // 重复 watch：先撤掉上一个定时器，保证「每连接最多一个」
        $this->forget($connection);

        try {
            $headers = $this->buildHeaders($connection, $session);
            $data = $this->extractGreetingData($this->fetchGreeting($headers));
            if ($data === null) {
                // 这次没有可发的问候：立即回一条 data=null，前端据此不动作
                $connection->send($this->encodeGreeting($traceId, null));
                return;
            }

            $delay = $this->clampDelay($data['delay'] ?? null);
            $this->scheduleSend($connection, $delay, $traceId, $data);
        } catch (\Throwable $e) {
            $this->logWarning('greeting push failed: ' . $e->getMessage());
            try {
                $connection->send($this->encodeGreeting($traceId, null));
            } catch (\Throwable) {
                // 连接刚好断了：什么都不用做
            }
        }
    }

    /**
     * 挂一个单次定时器，到点把问候推给连接。
     *
     * 抽成 protected 方法同上：测试里用子类覆盖它，就能在不跑事件循环的前提下
     * 断言「解析出的 delay 和 data」是否真的进了发送队列。
     *
     * @param array<string, mixed> $data
     */
    protected function scheduleSend(TcpConnection $connection, int $delay, string $traceId, array $data): void
    {
        $connectionId = (int) $connection->id;
        self::$timers[$connectionId] = Timer::add($delay, function () use (
            $connectionId,
            $connection,
            $traceId,
            $data
        ): void {
            // 单次定时器，触发后自己从表里摘掉，避免连接 id 表无限增长
            unset(self::$timers[$connectionId]);
            try {
                $connection->send(MessageBuilder::encode(ServerMessageType::GREETING, $traceId, $data));
            } catch (\Throwable $e) {
                // 到点时连接可能已经断了，忽略即可
                $this->logWarning('greeting push send failed: ' . $e->getMessage());
            }
        }, [], false);
    }

    /**
     * 撤掉该连接上的问候定时器（onClose 调用）。
     */
    public function forget(TcpConnection $connection): void
    {
        $connectionId = (int) $connection->id;
        $timerId = self::$timers[$connectionId] ?? null;
        if ($timerId === null) {
            return;
        }

        unset(self::$timers[$connectionId]);
        Timer::del($timerId);
    }

    /**
     * 进程退出前清掉所有定时器（onWorkerStop 调用）。
     */
    public function forgetAll(): void
    {
        foreach (self::$timers as $timerId) {
            Timer::del($timerId);
        }
        self::$timers = [];
    }

    /**
     * 组装回源请求头。
     *
     * Host 必须是握手时的站点域名：nginx 把 /ws/ 反代到 127.0.0.1:8788 之后，
     * 只有握手请求还带着浏览器地址栏里的域名，缺了它 PHP 侧会落到默认站点。
     * X-Guest-Id 让 PHP 侧按游客分桶，Authorization 让 PHP 侧认出登录用户，
     * X-Real-IP 让限流按真实访客计数（8788 是回环地址，PHP 看不到真实来源）。
     *
     * @param array<string, mixed> $session
     * @return array<int, string>
     */
    private function buildHeaders(TcpConnection $connection, array $session): array
    {
        $headers = ['Accept: application/json'];

        $host = $this->handshakeHost($connection);
        if ($host !== '') {
            $headers[] = 'Host: ' . $host;
        }

        $guestId = (string) ($session['guest_id'] ?? '');
        if ($guestId !== '') {
            $headers[] = 'X-Guest-Id: ' . $guestId;
        }

        // 只转发「已登录用户」的 token；游客即便带了串东西也不回源，免得污染鉴权
        $token = (string) ($session['access_token'] ?? '');
        if ($token !== '' && (int) ($session['user_id'] ?? 0) > 0) {
            $headers[] = 'Authorization: Bearer ' . $token;
        }

        $remoteIp = (string) $connection->getRemoteIp();
        if (filter_var($remoteIp, FILTER_VALIDATE_IP) !== false) {
            $headers[] = 'X-Real-IP: ' . $remoteIp;
        }

        return $headers;
    }

    /**
     * 握手域名（不含端口）；没抓到就退回接口自身的 host，保证 curl 不因空 Host 出错。
     */
    private function handshakeHost(TcpConnection $connection): string
    {
        $host = (string) ($connection->context->handshakeHost ?? '');
        if ($host !== '') {
            return $host;
        }

        return (string) (parse_url($this->apiUrl(), PHP_URL_HOST) ?: '');
    }

    /**
     * 只负责 HTTP 传输：GET 本机接口并返回解码后的 JSON 数组（整份响应）。
     * 抽成 protected 方法是为了让测试用子类覆盖它，避免真的发请求。
     *
     * @param array<int, string> $headers
     * @return array<string, mixed>|null
     */
    protected function fetchGreeting(array $headers): ?array
    {
        if (!function_exists('curl_init')) {
            $this->logWarning('greeting push failed: curl extension not available');
            return null;
        }

        // 站点可能把 80 端口整体 301 到 443（例如 kisss.ai），此时 http 回源拿到的是
        // 跳转页而不是 JSON。依次尝试：http 回源 → https 回源 → https + 站点域名（解析到本机）。
        // 最后一种带上了正确 SNI 与 Host，能穿过只认域名的 vhost。
        $attempts = [[$this->apiUrl(), null]];

        $httpsUrl = preg_replace('#^http://#i', 'https://', $this->apiUrl());
        if (is_string($httpsUrl) && $httpsUrl !== $this->apiUrl()) {
            $attempts[] = [$httpsUrl, null];
            $siteHost = $this->hostFromHeaders($headers);
            if ($siteHost !== '') {
                $byName = preg_replace('#^https?://[^/]+#i', 'https://' . $siteHost, $this->apiUrl());
                if (is_string($byName)) {
                    $attempts[] = [$byName, [$siteHost . ':443:127.0.0.1']];
                }
            }
        }

        foreach ($attempts as $attempt) {
            $decoded = $this->requestJson($attempt[0], $headers, $attempt[1]);
            if ($decoded !== null) {
                return $decoded;
            }
        }

        return null;
    }

    /**
     * 从请求头里取出 Host（去掉端口），拿不到就返回空串。
     *
     * @param array<int, string> $headers
     */
    protected function hostFromHeaders(array $headers): string
    {
        foreach ($headers as $line) {
            if (stripos($line, 'Host:') === 0) {
                $host = trim(substr($line, 5));
                $host = preg_replace('#:\d+$#', '', $host);
                if (is_string($host) && preg_match('#^[A-Za-z0-9.-]+$#', $host)) {
                    return $host;
                }
            }
        }

        return '';
    }

    /**
     * 请求单个地址并解析 JSON；任何异常形态都返回 null。
     *
     * @param array<int, string> $headers
     * @return array<string, mixed>|null
     */
    protected function requestJson(string $url, array $headers, ?array $resolve = null): ?array
    {
        $ch = curl_init($url);
        if ($ch === false) {
            $this->logWarning('greeting push failed: curl_init returned false');
            return null;
        }

        $options = [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT => self::REQUEST_TIMEOUT,
            CURLOPT_CONNECTTIMEOUT => self::CONNECT_TIMEOUT,
            CURLOPT_HTTPHEADER => $headers,
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_SSL_VERIFYPEER => false,
            CURLOPT_SSL_VERIFYHOST => 0,
            CURLOPT_HTTPGET => true,
        ];
        if ($resolve !== null && $resolve !== []) {
            $options[CURLOPT_RESOLVE] = $resolve;
        }

        curl_setopt_array($ch, $options);

        $body = curl_exec($ch);
        $status = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        unset($ch);

        if (!is_string($body) || $body === '') {
            $this->logWarning('greeting push failed: empty response');
            return null;
        }

        if ($status !== 200) {
            $this->logWarning('greeting push failed: http ' . $status);
            return null;
        }

        $decoded = json_decode($body, true);
        if (!is_array($decoded)) {
            $this->logWarning('greeting push failed: invalid json');
            return null;
        }

        return $decoded;
    }

    /**
     * 业务判读：code 必须是 '00000'（字符串比较），data 必须是非空数组。
     * 不满足就返回 null，表示「这次没有问候」。
     *
     * @param array<string, mixed>|null $response
     * @return array<string, mixed>|null
     */
    protected function extractGreetingData(?array $response): ?array
    {
        if ($response === null) {
            return null;
        }

        if ((string) ($response['code'] ?? '') !== '00000') {
            return null;
        }

        $data = $response['data'] ?? null;
        if (!is_array($data) || $data === []) {
            return null;
        }

        return $data;
    }

    /**
     * delay 夹取：只接受 1..30 的整数，缺失/不是数字/越界一律回落 6 秒。
     */
    protected function clampDelay(mixed $raw): int
    {
        if (!is_numeric($raw)) {
            return self::DELAY_FALLBACK;
        }

        $delay = (int) $raw;
        if ($delay < self::DELAY_MIN || $delay > self::DELAY_MAX) {
            return self::DELAY_FALLBACK;
        }

        return $delay;
    }

    /**
     * greeting 消息信封。
     *
     * data=null 表示「这次没有可发的问候」；但 MessageBuilder::encode() 的 $data
     * 声明为 array，表达不了 null，所以这里按同一信封手写一次（字段顺序与 MessageBuilder 一致）。
     */
    protected function encodeGreeting(string $traceId, ?array $data): string
    {
        if ($data !== null && $data !== []) {
            return MessageBuilder::encode(ServerMessageType::GREETING, $traceId, $data);
        }

        return (string) json_encode([
            'type' => ServerMessageType::GREETING,
            'trace_id' => $traceId,
            'code' => '00000',
            'msg' => 'ok',
            'data' => null,
            'ts' => time(),
        ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    }

    private function apiUrl(): string
    {
        $url = (string) config('live_ws.greeting_api', self::DEFAULT_API);

        return $url !== '' ? $url : self::DEFAULT_API;
    }

    /**
     * 与 LiveRoomSocket::logError() 同一套落盘方式：本项目没走 support\Log，
     * 单独一个文件，方便和业务错误分开看。
     */
    private function logWarning(string $message): void
    {
        try {
            $line = date('Y-m-d H:i:s') . ' ' . $message . PHP_EOL;
            @file_put_contents(runtime_path('logs') . '/greeting.log', $line, FILE_APPEND);
        } catch (\Throwable) {
            // 日志本身不能再抛
        }
    }
}
