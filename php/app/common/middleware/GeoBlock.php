<?php
declare(strict_types=1);

namespace app\common\middleware;

use app\live\service\GeoBlockService;
use Closure;
use think\Request;
use think\Response;

/**
 * 地区封禁中间件：只拦 /api/ 下的接口，静态页放行（避免整页 403 影响 CDN 缓存）。
 * 开关和名单都走 lp_platform_config，支持按站点单独开启。
 */
final class GeoBlock
{
    public function handle(Request $request, Closure $next): Response
    {
        if (!GeoBlockService::enabled()) {
            return $next($request);
        }
        if (stripos(ltrim($request->pathinfo(), '/'), 'api/') !== 0) {
            return $next($request);
        }
        $ip = GeoBlockService::clientIp($request);
        if (GeoBlockService::isBlocked($ip)
            || GeoBlockService::isBlockedLanguage((string) $request->server('HTTP_ACCEPT_LANGUAGE', ''))) {
            return json([
                'code' => 'A0403',
                'msg'  => GeoBlockService::message(),
                'time' => time(),
                'data' => null,
            ], 403);
        }
        return $next($request);
    }
}
