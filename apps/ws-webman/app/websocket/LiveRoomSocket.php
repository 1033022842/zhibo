<?php
declare(strict_types=1);

namespace app\websocket;

use app\service\ChatService;
use app\service\GiftService;
use app\service\GreetingPushService;
use app\service\JwtAuthService;
use app\service\PresenceService;
use app\service\RoomRealtimeService;
use app\service\WsSessionManager;
use app\websocket\protocol\ClientMessageType;
use app\websocket\protocol\MessageBuilder;
use app\websocket\protocol\ServerMessageType;
use Workerman\Connection\TcpConnection;
use Workerman\Protocols\Http\Request;
use Workerman\Timer;

final class LiveRoomSocket
{
    private ChatService $chatService;
    private GiftService $giftService;
    private GreetingPushService $greetingPushService;
    private JwtAuthService $jwtAuthService;
    private RoomRealtimeService $roomRealtimeService;
    private PresenceService $presenceService;

    public function __construct()
    {
        $this->chatService = new ChatService();
        $this->giftService = new GiftService();
        $this->greetingPushService = new GreetingPushService();
        $this->jwtAuthService = new JwtAuthService();
        $this->roomRealtimeService = new RoomRealtimeService();
        $this->presenceService = new PresenceService();
    }

    public function onWorkerStart(): void
    {
        Timer::add((int) config('live_ws.heartbeat_check_interval', 5), function () {
            WsSessionManager::closeExpired(
                (int) config('live_ws.heartbeat_ttl', 30),
                (int) config('live_ws.auth_timeout', 10)
            );
        });

        Timer::add((int) config('live_ws.aggregate_flush_interval', 60), function () {
            try {
                $this->roomRealtimeService->flushMinuteStats();
            } catch (\Throwable) {
            }
        });

        Timer::add((int) config('live_ws.broadcast_poll_interval', 1), function () {
            try {
                $this->pollBroadcasts();
            } catch (\Throwable) {
            }
        });
    }

    public function onConnect(TcpConnection $connection): void
    {
        WsSessionManager::boot($connection);
    }

    /**
     * 握手钩子（worker_bind 自动挂到 onWebSocketConnect）。
     *
     * 记下握手域名：nginx 把 /ws/ 反代到 127.0.0.1:8788 后，问候回源请求必须
     * 带上站点域名当 Host，否则 PHP 侧会落到默认站点。Workerman 5 不把握手
     * Request 留在连接上，只能在这里抄一份。
     */
    public function onWebSocketConnect(TcpConnection $connection, Request $request): void
    {
        $this->context($connection)->handshakeHost = (string) ($request->host(true) ?? '');
    }

    /** 进程退出前清掉所有问候定时器 */
    public function onWorkerStop($worker = null): void
    {
        $this->greetingPushService->forgetAll();
    }

    public function onMessage(TcpConnection $connection, $payload): void
    {
        $message = json_decode((string) $payload, true);
        if (!is_array($message)) {
            $connection->send(MessageBuilder::error('', '消息格式错误'));
            return;
        }

        $type = (string) ($message['type'] ?? '');
        $traceId = (string) ($message['trace_id'] ?? '');
        if (!in_array($type, ClientMessageType::all(), true)) {
            $connection->send(MessageBuilder::error($traceId, '未知消息类型'));
            return;
        }

        if ($type === ClientMessageType::AUTH) {
            $this->handleAuth($connection, $message, $traceId);
            return;
        }

        if (!WsSessionManager::isAuthenticated($connection)) {
            $connection->send(MessageBuilder::error($traceId, '未鉴权', 'WS0401'));
            return;
        }

        $session = $this->sessionOf($connection);

        // 权限隔离：站点游客（首页浮层那种只凭 guest_id 进来的身份）只买通了
        // 「鉴权 / 心跳 / 问候订阅」三条通道，进房、弹幕、送礼一律拒掉，
        // 免得一个随手可造的 guest_id 蹭到房间能力。
        if (($session['auth_mode'] ?? '') === 'site_guest'
            && !in_array($type, [
                ClientMessageType::AUTH,
                ClientMessageType::HEARTBEAT,
                ClientMessageType::GREETING_WATCH,
            ], true)) {
            $connection->send(MessageBuilder::error($traceId, '无权限', 'WS0403'));
            return;
        }

        match ($type) {
            ClientMessageType::HEARTBEAT => $this->handleHeartbeat($connection, $traceId),
            ClientMessageType::JOIN_ROOM => $this->handleJoinRoom($connection, $message, $traceId),
            ClientMessageType::LEAVE_ROOM => $this->handleLeaveRoom($connection, $traceId),
            ClientMessageType::SEND_CHAT => $this->handleSendChat($connection, $message, $traceId),
            ClientMessageType::SEND_GIFT => $this->handleSendGift($connection, $message, $traceId),
            ClientMessageType::GREETING_WATCH => $this->greetingPushService->watch($connection, $session, $traceId),
            default => $connection->send(MessageBuilder::error($traceId, '暂不支持的消息类型')),
        };
    }

    public function onClose(TcpConnection $connection): void
    {
        // 连接没了，问候定时器必须一起撤：否则到点后往已关闭的连接 send
        $this->greetingPushService->forget($connection);

        // 先把用户连接拆下来：remaining 为 0 说明是该用户的最后一个连接
        [$userId, $remaining] = WsSessionManager::detachUser($connection);

        $leftRoomId = WsSessionManager::leaveRoom($connection);
        if ($leftRoomId > 0) {
            $snapshot = $this->roomRealtimeService->leaveRoom($leftRoomId);
            WsSessionManager::broadcastRoom($leftRoomId, MessageBuilder::encode(
                ServerMessageType::ROOM_SNAPSHOT,
                '',
                $snapshot
            ));
        }

        WsSessionManager::destroy($connection);

        // 关页面 / 退出登录 → 立即置为离线（多标签页时以最后一个连接为准）
        if ($userId > 0 && $remaining === 0) {
            $this->presenceService->offline($userId, $connection->id);
        }
    }

    private function handleAuth(TcpConnection $connection, array $message, string $traceId): void
    {
        $token = (string) ($message['token'] ?? '');
        $payload = $this->jwtAuthService->verifyAccessToken($token);
        if (!$payload || empty($payload['user_id'])) {
            $payload = $this->verifyGuestPlayToken($message);
        }

        if (!$payload) {
            // 首页浮层这类「站点游客」：本地生成 guest_id 即可鉴权，但只拿到问候推送权限
            $payload = $this->verifySiteGuestIdentity($message);
        }

        if (!$payload) {
            $connection->send(MessageBuilder::error($traceId, 'Token 无效', 'WS0401'));
            $connection->close();
            return;
        }

        WsSessionManager::authenticate($connection, $payload);
        // WsSessionManager 只落 user_id/user_no/nickname，鉴权扩展字段另存一份在连接上
        $this->rememberAuthExtras($connection, $payload, $token);

        // 鉴权通过即登记为在线（后台会员列表的「在线」）
        $userId = (int) ($payload['user_id'] ?? 0);
        if ($userId > 0) {
            $this->presenceService->online($userId);
        }

        $connection->send(MessageBuilder::encode(ServerMessageType::AUTH_OK, $traceId, [
            'user_id' => $payload['user_id'],
            'user_no' => $payload['user_no'],
            'nickname' => $payload['nickname'],
            'auth_mode' => $payload['auth_mode'] ?? 'user',
        ]));
    }

    /**
     * 站点游客身份：auth_mode=site_guest + 合法 guest_id 即通过。
     *
     * guest_id 由前端本地生成（localStorage），只当「同一访客分桶」用，不是安全凭证；
     * 所以这里给它单独的 auth_mode，路由层据此把房间能力全部挡掉。
     */
    private function verifySiteGuestIdentity(array $message): ?array
    {
        if ((string) ($message['auth_mode'] ?? '') !== 'site_guest') {
            return null;
        }

        $guestId = (string) ($message['guest_id'] ?? '');
        if (preg_match('/^[A-Za-z0-9_-]{1,64}$/', $guestId) !== 1) {
            return null;
        }

        $payload = [
            'user_id' => 0,
            'user_no' => 'guest_' . substr(sha1($guestId), 0, 12),
            'nickname' => 'Guest',
            'auth_mode' => 'site_guest',
            'guest_id' => $guestId,
        ];

        // 登录态也可能走这条路（JWT 过期时前端不阻塞问候），原始 token 一并留着
        $token = trim((string) ($message['token'] ?? ''));
        if ($token !== '') {
            $payload['access_token'] = $token;
        }

        return $payload;
    }

    private function verifyGuestPlayToken(array $message): ?array
    {
        $roomId = (int) ($message['room_id'] ?? 0);
        $expireAt = (int) ($message['expire_at'] ?? 0);
        $token = trim((string) ($message['play_token'] ?? ''));
        if ($roomId <= 0 || $expireAt <= time() || $token === '') {
            return null;
        }

        $streamAlias = 'room/' . $roomId;
        $expected = sha1($streamAlias . '|' . $expireAt . '|' . config('jwt.secret'));
        if (!hash_equals($expected, $token)) {
            return null;
        }

        $nickname = trim((string) ($message['nickname'] ?? ''));
        if ($nickname === '') {
            $nickname = '观众' . substr(sha1($streamAlias . '|' . $expireAt), 0, 4);
        }

        return [
            'user_id' => 0,
            'user_no' => 'guest_' . substr(sha1($streamAlias . '|' . $token), 0, 12),
            'nickname' => $nickname,
            'auth_mode' => 'guest',
        ];
    }

    private function handleHeartbeat(TcpConnection $connection, string $traceId): void
    {
        WsSessionManager::touch($connection);

        // 心跳续期在线状态（内部有 20s 写库节流，避免每个心跳都写一次库）
        $userId = (int) (WsSessionManager::session($connection)['user_id'] ?? 0);
        if ($userId > 0) {
            $this->presenceService->online($userId, $connection->id);
        }

        $connection->send(MessageBuilder::encode(ServerMessageType::HEARTBEAT_ACK, $traceId, [
            'server_ts' => time(),
        ]));
    }

    private function handleJoinRoom(TcpConnection $connection, array $message, string $traceId): void
    {
        $roomId = (int) ($message['room_id'] ?? 0);
        if ($roomId <= 0) {
            $connection->send(MessageBuilder::error($traceId, 'room_id 非法', 'WS0002'));
            return;
        }

        $currentRoomId = (int) (WsSessionManager::session($connection)['room_id'] ?? 0);
        if ($currentRoomId === $roomId) {
            WsSessionManager::touch($connection);
            $snapshot = $this->roomRealtimeService->snapshot($roomId);
            $connection->send(MessageBuilder::encode(ServerMessageType::JOINED_ROOM, $traceId, [
                'room_id' => $roomId,
            ]));
            WsSessionManager::broadcastRoom($roomId, MessageBuilder::encode(ServerMessageType::ROOM_SNAPSHOT, $traceId, $snapshot));
            return;
        }

        if ($currentRoomId > 0) {
            WsSessionManager::leaveRoom($connection);
            $leftSnapshot = $this->roomRealtimeService->leaveRoom($currentRoomId);
            WsSessionManager::broadcastRoom($currentRoomId, MessageBuilder::encode(
                ServerMessageType::ROOM_SNAPSHOT,
                $traceId,
                $leftSnapshot
            ));
        }

        WsSessionManager::joinRoom($connection, $roomId);
        $snapshot = $this->roomRealtimeService->joinRoom($roomId);

        $connection->send(MessageBuilder::encode(ServerMessageType::JOINED_ROOM, $traceId, [
            'room_id' => $roomId,
        ]));
        WsSessionManager::broadcastRoom($roomId, MessageBuilder::encode(ServerMessageType::ROOM_SNAPSHOT, $traceId, $snapshot));
    }

    private function handleLeaveRoom(TcpConnection $connection, string $traceId): void
    {
        $roomId = WsSessionManager::leaveRoom($connection);
        $connection->send(MessageBuilder::encode(ServerMessageType::LEFT_ROOM, $traceId, [
            'room_id' => $roomId,
        ]));

        if ($roomId > 0) {
            $snapshot = $this->roomRealtimeService->leaveRoom($roomId);
            WsSessionManager::broadcastRoom($roomId, MessageBuilder::encode(
                ServerMessageType::ROOM_SNAPSHOT,
                $traceId,
                $snapshot
            ));
        }
    }

    private function handleSendChat(TcpConnection $connection, array $message, string $traceId): void
    {
        try {
            $result = $this->chatService->create(WsSessionManager::session($connection), $message);
        } catch (\Throwable) {
            $connection->send(MessageBuilder::error($traceId, '弹幕发送失败', 'WS5000'));
            return;
        }

        if (!($result['ok'] ?? false)) {
            $connection->send(MessageBuilder::error($traceId, (string) $result['msg'], (string) $result['code']));
            return;
        }

        if ((int) ($result['status'] ?? 0) !== 1) {
            $connection->send(MessageBuilder::error($traceId, '消息包含敏感词，已拦截', 'WS2005', [
                'message_id' => $result['message_id'] ?? 0,
                'status' => $result['status'] ?? 0,
            ]));
            return;
        }

        $payload = (array) ($result['broadcast'] ?? []);
        WsSessionManager::broadcastRoom(
            (int) ($payload['room_id'] ?? 0),
            MessageBuilder::encode(ServerMessageType::CHAT_MESSAGE, $traceId, $payload)
        );
    }

    private function handleSendGift(TcpConnection $connection, array $message, string $traceId): void
    {
        try {
            $result = $this->giftService->create(WsSessionManager::session($connection), $message);
        } catch (\Throwable $e) {
            $this->logError('send_gift failed: ' . $e->getMessage() . ' | trace: ' . $e->getTraceAsString());
            $connection->send(MessageBuilder::error($traceId, '送礼失败', 'WS5001'));
            return;
        }

        if (!($result['ok'] ?? false)) {
            $connection->send(MessageBuilder::error($traceId, (string) $result['msg'], (string) $result['code']));
            return;
        }

        $payload = (array) ($result['broadcast'] ?? []);
        WsSessionManager::broadcastRoom(
            (int) ($payload['room_id'] ?? 0),
            MessageBuilder::encode(ServerMessageType::GIFT_MESSAGE, $traceId, $payload)
        );
    }

    private function pollBroadcasts(): void
    {
        $redis = null;
        try {
            $redis = new \Predis\Client([
                'scheme'   => 'tcp',
                'host'     => (string) config('redis.default.host', '127.0.0.1'),
                'port'     => (int) config('redis.default.port', 6379),
                'password' => config('redis.default.password') ?: null,
                'database' => (int) config('redis.default.database', 0),
            ]);
        } catch (\Throwable) {
            return;
        }

        $maxBatch = 50;
        for ($i = 0; $i < $maxBatch; $i++) {
            $payload = $redis->lpop('list:room:broadcast');
            if ($payload === null || $payload === false) {
                break;
            }

            $data = json_decode((string) $payload, true);
            if (!is_array($data)) {
                continue;
            }

            $roomId = (int) ($data['room_id'] ?? 0);
            $eventType = (string) ($data['event_type'] ?? '');
            $eventData = (array) ($data['data'] ?? []);

            if ($roomId <= 0 || $eventType === '') {
                continue;
            }

            $this->dispatchBroadcast($roomId, $eventType, $eventData);
        }
    }

    private function dispatchBroadcast(int $roomId, string $eventType, array $data): void
    {
        $traceId = 'svr_' . time();

        match ($eventType) {
            'privilege_started' => WsSessionManager::broadcastRoom(
                $roomId,
                MessageBuilder::encode(ServerMessageType::PRIVILEGE_STARTED, $traceId, $data)
            ),
            'privilege_ended' => WsSessionManager::broadcastRoom(
                $roomId,
                MessageBuilder::encode(ServerMessageType::PRIVILEGE_ENDED, $traceId, $data)
            ),
            'stream_reload' => WsSessionManager::broadcastRoom(
                $roomId,
                MessageBuilder::encode(ServerMessageType::STREAM_RELOAD, $traceId, $data)
            ),
            'interaction_ready' => WsSessionManager::broadcastRoom(
                $roomId,
                MessageBuilder::encode(ServerMessageType::INTERACTION_READY, $traceId, $data)
            ),
            'interaction_ended' => WsSessionManager::broadcastRoom(
                $roomId,
                MessageBuilder::encode(ServerMessageType::INTERACTION_ENDED, $traceId, $data)
            ),
            default => null,
        };
    }

    /**
     * 连接的临时上下文（Workerman 在 TcpConnection 构造时就建好了，这里只做空值兜底）。
     */
    private function context(TcpConnection $connection): \stdClass
    {
        if ($connection->context === null) {
            $connection->context = new \stdClass();
        }

        return $connection->context;
    }

    /**
     * 记住鉴权扩展字段：session 只存 user_id/user_no/nickname，
     * 但权限隔离和问候回源还要 auth_mode / guest_id / access_token。
     */
    private function rememberAuthExtras(TcpConnection $connection, array $payload, string $token): void
    {
        $context = $this->context($connection);
        $context->authMode = (string) ($payload['auth_mode'] ?? 'user');
        $context->guestId = (string) ($payload['guest_id'] ?? '');

        // 登录用户：把原始 token 留着，回源 PHP 时用 Authorization 识别本人
        $accessToken = (string) ($payload['access_token'] ?? '');
        if ($accessToken === '') {
            $accessToken = $token;
        }
        $context->accessToken = $accessToken;
    }

    /**
     * 合并出「完整 session」：WsSessionManager 的会话 + 连接上的鉴权扩展字段。
     *
     * @return array<string, mixed>
     */
    private function sessionOf(TcpConnection $connection): array
    {
        $session = WsSessionManager::session($connection);
        $context = $connection->context;

        $session['auth_mode'] = (string) ($context->authMode ?? 'user');
        $session['guest_id'] = (string) ($context->guestId ?? '');
        $session['access_token'] = (string) ($context->accessToken ?? '');

        return $session;
    }

    private function logError(string $msg): void
    {
        $line = date('Y-m-d H:i:s') . ' ' . $msg . PHP_EOL;
        @file_put_contents(runtime_path('logs') . '/error.log', $line, FILE_APPEND);
    }
}
