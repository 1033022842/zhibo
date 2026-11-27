<?php
declare (strict_types=1);

namespace app\common\middleware;

use Closure;
use think\Request;
use think\Response;

/**
 * 接口响应禁止 CDN 缓存兜底
 *
 * 2026-11-27 事故：Throttle 中间件的「访问过于频繁」响应没有带 Cache-Control，
 * Bunny 边缘把它当成静态对象缓存了 30 天（响应头 `Cache-Control: public, max-age=2592000`，
 * `CDN-Cache: HIT`，`CDN-CachedAt` 停在限流发生的那一刻）。此后所有访客请求同一 URL
 * 都拿到那条限流 JSON —— 前端 personaProfile 拿不到数据，Chat 页右栏没有 Scenario、
 * 没有 loop_url 也就不自动播动图；而正常响应带 no-store，故只有被限流过的 URL 中招。
 *
 * 本中间件给 api 应用的响应统一兜底：任何出口响应只要没自己声明 Cache-Control，
 * 就补上 no-store，避免「错误响应被 CDN 长期缓存」。已有声明的不覆盖（签名地址等
 * 场景自己写了 no-store）。
 */
class NoStoreResponse
{
    private const FALLBACK = 'no-store, no-cache, must-revalidate';

    /**
     * @param Request $request
     * @param Closure $next
     * @return Response
     */
    public function handle(Request $request, Closure $next): Response
    {
        /** @var Response $response */
        $response = $next($request);

        if ($response instanceof Response && $response->getHeader('Cache-Control') === '') {
            $response->header([
                'Cache-Control' => self::FALLBACK,
                'Pragma'        => 'no-cache',
            ]);
        }

        return $response;
    }
}
