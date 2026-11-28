<?php
// +----------------------------------------------------------------------
// | 节流设置
// +----------------------------------------------------------------------
use think\middleware\Throttle;
use think\middleware\throttle\CounterFixed;
use think\Request;
use think\Response;

return [
    // 缓存键前缀，防止键值与其他应用冲突
    'prefix'                       => 'throttle_',
    // 缓存的键，true 表示使用来源ip
    // 2026-11-28：WebSocket 网关（zhibo-ws，127.0.0.1）代访客请求 /api/live/greeting 时，
    // REMOTE_ADDR 永远是本机，若按 IP 分桶会把全站访客挤进同一个 120/m 桶。
    // 因此本机内部调用改为按它透传的 X-Real-IP（真实访客）分桶；拿不到就归到 local 桶。
    // 公网请求的 REMOTE_ADDR 是访客 IP，行为完全不变。
    'key'                          => function ($throttle, Request $request) {
        $ip = $request->ip();
        if ($ip === '127.0.0.1' || $ip === '::1') {
            $real = trim(explode(',', (string) $request->header('x-real-ip', ''))[0]);
            return 'ws:' . (filter_var($real, FILTER_VALIDATE_IP) ? $real : 'local');
        }
        return $ip;
    },
    // 要被限制的请求类型, eg: GET POST PUT DELETE HEAD 等
    'visit_method'                 => ['GET', 'HEAD'],
    // 设置访问频率，例如 '10/m' 指的是允许每分钟请求10次;'10/60'指允许每60秒请求10次。值 null 表示不限制， eg: null 10/m  20/h  300/d 200/300
    'visit_rate'                   => '120/m',
    /*
     * 设置节流算法，组件提供了四种算法：
     *  - CounterFixed ：计数固定窗口
     *  - CounterSlider: 滑动窗口
     *  - TokenBucket : 令牌桶算法
     *  - LeakyBucket : 漏桶限流算法
     */
    'driver_name'                  => CounterFixed::class,
    // 响应体中设置速率限制的头部信息，含义见：https://docs.github.com/en/rest/overview/resources-in-the-rest-api#rate-limiting
    'visit_enable_show_rate_limit' => true,
    // 访问受限时返回的响应
    'visit_fail_response'          => function (Throttle $throttle, Request $request, int $wait_seconds) {
        return Response::create([
            'code' => 0,
            'msg'  => 'Please do not request frequently. Try again in ' . $wait_seconds . ' seconds.',
        ], 'json')->header([
            'Access-Control-Allow-Credentials' => 'true',
            'Access-Control-Max-Age'           => 0,
            'Access-Control-Allow-Methods'     => '*',
            'Access-Control-Allow-Headers'     => '*',
            'Access-Control-Allow-Origin'      => '*',
            // 2026-11-27 事故：这条限流响应原先没有任何 Cache-Control，Bunny 边缘把它
            // 当成静态对象缓存了 30 天（public, max-age=2592000 + CDN-Cache: HIT），
            // 之后所有访客都拿到这条错误 JSON —— sugus 的 Chat 页因此长期没有
            // personaProfile（右栏无 Scenario、动图不自动播）。必须显式禁缓存。
            'Cache-Control'                    => 'no-store, no-cache, must-revalidate',
            'Pragma'                           => 'no-cache',
        ]);
    },
];
