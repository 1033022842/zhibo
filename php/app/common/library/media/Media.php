<?php
declare(strict_types=1);

namespace app\common\library\media;

/**
 * 素材存储门面
 *
 * 数据库里依旧只存站内相对路径 /storage/xxx（保持历史数据零改动），
 * 对外输出时由 url() 统一转成对象存储 + 签名 URL：
 *
 *   /storage/chat_media/home-1/1.jpg
 *     → https://<endpoint>/sec/<project>/chat_media/home-1/1.jpg?e=<exp>&s=<sig>
 *
 * 公开素材（封面/头图/礼物动效等，见 public_prefixes）走 /pub/，可被 CDN 长缓存；
 * 其余一律 /sec/，由存储端 nginx secure_link 校验签名。
 */
final class Media
{
    private static ?S3Client $s3 = null;
    private static array $cfg = [];

    public static function config(): array
    {
        if (self::$cfg) {
            return self::$cfg;
        }
        $cfg = (array) config('media');
        self::$cfg = $cfg;
        return $cfg;
    }

    public static function enabled(): bool
    {
        $cfg = self::config();
        return !empty($cfg['enabled'])
            && (string) ($cfg['endpoint'] ?? '') !== ''
            && (string) ($cfg['sign_secret'] ?? '') !== '';
    }

    /** 对象存储是否接入写路径（上传落 S3） */
    public static function storageEnabled(): bool
    {
        return !empty(self::config()['storage_enabled']) && self::s3Configured();
    }

    /** S3 连接参数是否齐全（迁移命令等运维工具用它，不看业务开关） */
    public static function s3Configured(): bool
    {
        $cfg = self::config();
        return (string) ($cfg['s3_endpoint'] ?? '') !== ''
            && (string) ($cfg['bucket'] ?? '') !== '';
    }

    public static function s3(): S3Client
    {
        if (self::$s3 === null) {
            $cfg = self::config();
            self::$s3 = new S3Client([
                'endpoint'   => $cfg['s3_endpoint'] ?? '',
                'bucket'     => $cfg['bucket'] ?? '',
                'region'     => $cfg['region'] ?? 'us-east-1',
                'access_key' => $cfg['access_key'] ?? '',
                'secret_key' => $cfg['secret_key'] ?? '',
                'headers'    => $cfg['s3_headers'] ?? [],
                'verify'     => $cfg['s3_verify'] ?? true,
                'path_mode'  => $cfg['s3_path_mode'] ?? 'key',
            ]);
        }
        return self::$s3;
    }

    /**
     * /storage/xxx → 对象 key（带 项目前缀 + 公开/私有两级）
     */
    public static function keyFor(string $path): string
    {
        $rel = self::relPath($path);
        $cfg = self::config();
        $project = trim((string) ($cfg['project'] ?? 'sugus'), '/');
        $tier    = self::isPublic($rel) ? 'pub' : 'sec';
        return $tier . '/' . $project . '/' . $rel;
    }

    /**
     * 是否公开素材：首层目录在白名单内 **且** 是图片
     *
     * 「公开图 + 私有视频」—— 目录白名单只对图片生效，
     * 同目录里的 mp4/webm 仍然走 /sec/ 签名（防止付费视频被直接搬走）。
     */
    public static function isPublic(string $rel): bool
    {
        $rel = ltrim($rel, '/');
        $first = strtolower((string) (explode('/', $rel)[0] ?? ''));
        if ($first === '') {
            return false;
        }
        $prefixes = array_map('strtolower', (array) (self::config()['public_prefixes'] ?? []));
        if (!in_array($first, $prefixes, true)) {
            return false;
        }
        $ext = strtolower((string) pathinfo($rel, PATHINFO_EXTENSION));
        return in_array($ext, ['jpg', 'jpeg', 'png', 'webp', 'gif', 'svg', 'ico', 'avif'], true);
    }

    /** 去掉 /storage 或 /sec|<pub>/<project> 前缀，返回纯相对路径 */
    public static function relPath(string $path): string
    {
        $path = str_replace('\\', '/', trim($path));
        $path = preg_replace('/[?#].*$/', '', $path) ?? $path;
        // 剥域名：带协议头的（https://host/x）和不带协议的（host/x 或 //host/x）都要处理。
        // 上传链路（Upload → S3 驱动）有时会把站点域名或 X-Forwarded-Host 前缀拼进来，
        // 只认 http(s):// 会让 "kisss.ai/storage/..." 原样落到 keyFor()，
        // 生成 sec/kiss/kisss.ai/storage/... 这种双前缀 key（文件写进去但前端按单前缀取不到）。
        $path = preg_replace('#^(?:https?:)?//[^/]+/#i', '', $path) ?? $path;
        $path = preg_replace('#^[^/]+\.(?:[a-z]{2,}\.)?[a-z]{2,}/storage/#i', '', $path) ?? $path;
        $path = preg_replace('#^/?(?:public/)?storage/#i', '', $path) ?? $path;
        $project = preg_quote(trim((string) (self::config()['project'] ?? 'sugus'), '/'), '#');
        $path = preg_replace('#^/?(?:sec|pub)/' . $project . '/#i', '', $path) ?? $path;
        return ltrim($path, '/');
    }

    /**
     * 站内路径 → 对外的（签名）URL
     * 已带签名参数的 URL 原样返回，避免重复签名。
     */
    public static function url(string $path): string
    {
        $path = trim($path);
        if ($path === '') {
            return '';
        }
        // 外链（非本站 storage）保持原样
        if (!self::isStoragePath($path)) {
            return $path;
        }
        if (!self::enabled()) {
            return $path;
        }
        // 已经是存储端的地址（签名过的 /sec|/pub）直接返回，避免二次签名
        if (self::isSignedUrl($path)) {
            return $path;
        }
        // 历史库里的地址可能带无关查询串，去掉后再签
        $path = preg_replace('/[?#].*$/', '', $path) ?? $path;

        $key  = self::keyFor($path);
        $base = rtrim((string) self::config()['endpoint'], '/');

        // 素材版本号：同名对象覆盖后靠它换缓存键（见 config/media.php 的 version 注释）
        $ver = trim((string) (self::config()['version'] ?? ''));
        $verQs = $ver !== '' ? '?v=' . rawurlencode($ver) : '';

        // 公开素材不加签名（/pub/ 本来就不校验，且未签名更适合 CDN 长缓存）
        if (self::isPublic(self::relPath($path))) {
            return $base . '/' . self::encodePath($key) . $verQs;
        }

        // 桶必须 ≥ CDN 缓存 max-age，否则 URL 频繁变化会让缓存全部失效（见 config/media.php）
        $ttl    = (int) (self::config()['sign_ttl'] ?? 691200);
        $bucket = max(60, (int) (self::config()['sign_bucket_sec'] ?? 604800));

        // 过期时间对齐到时间桶，同一桶内所有请求拿到同一个 URL（利于浏览器/CDN 缓存）
        $now  = time();
        $exp  = (int) (ceil(($now + 1) / $bucket) * $bucket) + $ttl;
        $sig  = self::sign('/' . $key, $exp);

        return $base . '/' . self::encodePath($key) . '?e=' . $exp . '&s=' . $sig
            . ($ver !== '' ? '&v=' . rawurlencode($ver) : '');
    }

    /** 是否已经是存储端地址（/sec|/pub/<project>/...） */
    private static function isSignedUrl(string $url): bool
    {
        $project = preg_quote(trim((string) (self::config()['project'] ?? 'sugus'), '/'), '#');
        return (bool) preg_match('#^(?:https?:)?//[^/]+/(?:sec|pub)/' . $project . '/#i', $url)
            || (bool) preg_match('#^/(?:sec|pub)/' . $project . '/#i', $url);
    }

    /** 生成 nginx secure_link 签名：base64url(md5("$exp$uri $secret")) */
    public static function sign(string $uri, int $exp): string
    {
        $secret = (string) (self::config()['sign_secret'] ?? '');
        $raw    = md5($exp . $uri . ' ' . $secret, true);
        return rtrim(strtr(base64_encode($raw), '+/', '-_'), '=');
    }

    /**
     * 签名 URL（或任意带 /storage/ 的地址）→ 站内规范路径 /storage/xxx
     * 用于把后台表单回传的临时签名地址还原成可入库的稳定路径。
     */
    public static function toStoragePath(string $url): string
    {
        $url = trim($url);
        if ($url === '' || !self::isStoragePath($url)) {
            return $url;
        }
        $rel = self::relPath($url);
        // 去掉残留的查询串（签名参数）
        $rel = preg_replace('/[?#].*$/', '', $rel) ?? $rel;
        return '/storage/' . ltrim($rel, '/');
    }

    /** 判定是否本站存储路径（/storage/xxx、/public/storage/xxx、带本站域名的同款路径、已签名地址） */
    public static function isStoragePath(string $url): bool
    {
        if (str_starts_with($url, 'data:') || str_starts_with($url, 'blob:')) {
            return false;
        }
        // 只有本站域名（或存储服务器域名）才当作自有素材，避免误改第三方外链
        if (preg_match('#^(?:https?:)?//([^/]+)/(?:public/)?storage/#i', $url, $m)) {
            return self::isOwnHost($m[1]);
        }
        if (preg_match('#^/?(?:public/)?storage/#i', $url)) {
            return true;
        }
        $project = preg_quote(trim((string) (self::config()['project'] ?? 'sugus'), '/'), '#');
        return (bool) preg_match('#^(?:https?:)?//[^/]+/(?:sec|pub)/' . $project . '/#i', $url)
            || (bool) preg_match('#^/(?:sec|pub)/' . $project . '/#i', $url);
    }

    /** 是否本站/存储服务器的域名 */
    private static function isOwnHost(string $host): bool
    {
        $host = strtolower(preg_replace('/:\d+$/', '', $host) ?? $host);
        $cfgHost = strtolower((string) parse_url((string) (self::config()['endpoint'] ?? ''), PHP_URL_HOST));
        if ($cfgHost !== '' && $host === $cfgHost) {
            return true;
        }
        if (in_array($host, ['localhost', '127.0.0.1', '::1'], true)) {
            return true;
        }
        try {
            if (function_exists('request')) {
                $req = request();
                if ($req && strtolower((string) $req->host()) === $host) {
                    return true;
                }
            }
        } catch (\Throwable) {
            // CLI / 无请求上下文
        }
        return false;
    }

    /**
     * URL 路径编码（逐段 rawurlencode，保留 "/" 分隔）。
     *
     * 关键：先 rawurldecode 再编码 —— 库里的路径可能已经是编码形态
     * （例如上传时把 `(1).png` 存成了 `%281%29.png`），直接 rawurlencode
     * 会把 `%` 再编码成 `%25`，得到 `%25281%2529.png` → 前端 404。
     * 先解码让两种形态收敛到同一结果，保证幂等。
     */
    public static function encodePath(string $key): string
    {
        return implode('/', array_map(static function (string $seg): string {
            // 最多剥 3 层历史编码（库里有 %28 / %2528 / %252528 三种形态），再统一编码一次
            for ($i = 0; $i < 3 && str_contains($seg, '%25'); $i++) {
                $seg = rawurldecode($seg);
            }
            return rawurlencode(rawurldecode($seg));
        }, explode('/', $key)));
    }

    // ────────────────────────── 写路径 ──────────────────────────

    public static function putFile(string $localPath, string $storagePath, string $contentType = ''): bool
    {
        $contentType = $contentType !== '' ? $contentType : self::guessMime($localPath);
        return self::s3()->putFile($localPath, self::keyFor($storagePath), $contentType);
    }

    public static function putContents(string $body, string $storagePath, string $contentType = 'application/octet-stream'): bool
    {
        return self::s3()->putContents($body, self::keyFor($storagePath), $contentType);
    }

    public static function exists(string $storagePath): bool
    {
        return self::s3()->exists(self::keyFor($storagePath));
    }

    public static function delete(string $storagePath): bool
    {
        return self::s3()->delete(self::keyFor($storagePath));
    }

    /** 列出某个目录下的对象 key，返回相对该目录的文件名（带本地短缓存） */
    public static function listDir(string $storageDir): array
    {
        $prefix = self::keyFor(rtrim($storageDir, '/') . '/');
        $ttl    = max(0, (int) (self::config()['list_cache_ttl'] ?? 60));
        $cache  = $ttl > 0 ? self::cacheFile('list_' . md5($prefix) . '.json') : '';

        if ($cache !== '' && is_file($cache) && (time() - (int) filemtime($cache)) < $ttl) {
            $cached = json_decode((string) @file_get_contents($cache), true);
            if (is_array($cached)) {
                return $cached;
            }
        }

        $keys = self::s3()->list($prefix);
        $out  = [];
        foreach ($keys as $k) {
            $name = substr($k, strlen($prefix));
            if ($name !== '' && !str_contains($name, '/')) {
                $out[] = $name;
            }
        }
        sort($out);

        if ($cache !== '') {
            @file_put_contents($cache . '.tmp', json_encode($out));
            @rename($cache . '.tmp', $cache);
        }
        return $out;
    }

    /** 目录列举的本地缓存路径（默认放 runtime，可被清理） */
    private static function cacheFile(string $name): string
    {
        try {
            $dir = app()->getRuntimePath() . 'media_cache';
            if (!is_dir($dir)) {
                @mkdir($dir, 0755, true);
            }
            return is_writable($dir) ? $dir . DIRECTORY_SEPARATOR . $name : '';
        } catch (\Throwable) {
            return '';
        }
    }

    public static function guessMime(string $file): string
    {
        $ext = strtolower(pathinfo($file, PATHINFO_EXTENSION));
        return match ($ext) {
            'jpg', 'jpeg' => 'image/jpeg',
            'png'         => 'image/png',
            'webp'        => 'image/webp',
            'gif'         => 'image/gif',
            'mp4'         => 'video/mp4',
            'webm'        => 'video/webm',
            'mp3'         => 'audio/mpeg',
            'wav'         => 'audio/wav',
            'svg'         => 'image/svg+xml',
            default       => 'application/octet-stream',
        };
    }
}
