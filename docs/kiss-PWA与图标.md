# kisss.ai 图标与「装到桌面」能力（2026-12-07）

## 一、两类图标，分工不同

| 位置 | 素材 | 产物 | 为什么这么分 |
| --- | --- | --- | --- |
| 浏览器标签页 | `source/kisss-logo2.jpg`（白底彩色 K） | `kisss-favicon-v5.png` 512²、`favicon.ico` 16/32/48 | 标签页只有 16–32px，必须透明底、图形占满，否则白方块糊成一片 |
| 手机/电脑桌面 | `source/kiss-logo3.jpg`（深底霓虹圆角 K） | `apple-touch-icon-kisss-v5.png` 180²、`kisss-icon-192.png`、`kisss-icon-512.png` | 桌面图标要整块深色卡面，iOS/Android 自己再套遮罩才有质感 |

生成脚本 `tools/make_icons.py`，两个关键处理：

- **白底抠图**：`alpha = clamp((255 - min(r,g,b))/200)`，再做反预乘 `F = (obs - (1-a)·255)/a`，
  否则浅粉/浅蓝的高光边会留一圈灰边，缩到 16px 就是脏点。
- **深底不抠**：原图自带圆角与边缘辉光，居中裁掉四边各 8% 再缩放 —— 裁掉的正是辉光外沿，
  交给系统遮罩去圆角，避免「双层圆角」在浅色壁纸上露出黑角。
  `kisss-icon-512.png` 在 manifest 里同时标 `any` 与 `maskable`：图形本身只占中央 ~62%，
  圆形遮罩裁不到主体（做过 maskable 单独出图，反而因为采样底色偏紫而露边，已弃用）。

## 二、让浏览器认为「这站可以装」

Chrome 的判定（本地用 Playwright 驱动真实 Chromium，读 CDP `Page.getInstallabilityErrors`）：

1. HTTPS ✔
2. 有 manifest：`name` / `short_name` / `start_url` / `display: standalone` / 192 + 512 图标 ✔
3. 注册了带 `fetch` 处理器的 service worker ✔

`brand/kiss/assets/sw.js` 是**空处理器**：`install` 直接 `skipWaiting`、`fetch` 不调用 `respondWith`。
这样浏览器把站点当成可安装应用，但请求仍走默认网络栈，不会缓存 HTML/接口、不会串登录态
（JWT 在 localStorage，缓存版本一旦全站 network-first 就会串账号）。

`tools/pwa_head.py` 负责把下面这段塞进每个 HTML 的 `</head>` 前（带 `<!-- pwa:kisss:start -->` 标记，重跑只替换块内内容）：

```html
<link rel="manifest" href="./site-manifest.json">
<meta name="theme-color" content="#18181b">
<meta name="mobile-web-app-capable" content="yes">
<meta name="apple-mobile-web-app-capable" content="yes">
<meta name="apple-mobile-web-app-status-bar-style" content="black-translucent">
<script>if('serviceWorker' in navigator){window.addEventListener('load',function(){navigator.serviceWorker.register('./sw.js').catch(function(){})})}</script>
```

`rel="icon"` / `rel="apple-touch-icon"` 只在页面**原本没有**时才补 —— 站点本来就有这两行，
sed 会把 `v4 → v5` 改名，块里不再重复插一份，避免每页两个 apple-touch-icon。

## 三、nginx：这两个文件不能吃 30 天缓存

`/ai/` 那条 location 给 `.js` 打 `public, max-age=2592000, immutable`，service worker 被一起带走后，
换图标 / 改 manifest 要等一个月（Bunny 边缘也按这个头存）。已加两条 exact-match 覆盖：

- `/etc/nginx/sites-enabled/kiss.conf`（443 vhost）
- `/etc/nginx/sites-enabled/kiss-cdn-origin.conf`（8081，Bunny 回源口）

片段见 `brand/kiss/nginx-pwa.conf.example`（`.zcode/.gitignore` 忽略 `*.conf`，所以带 `.example` 后缀入库）；改完 `nginx -t && nginx -s reload`，再 purge pullzone 6840502。
漏掉回源口那份配置时，源站已经返回 `no-cache`，但公网仍是 `immutable` —— 排查时先看**回源口**的头。

## 四、实测结论（2026-12-07）

Playwright + CDP，三份持久化 profile（非隐身）：

| 环境 | manifest 错误 | installability 错误 | SW |
| --- | --- | --- | --- |
| desktop Chrome | 0 | **0（可安装）** | activated，scope `/ai/` |
| Pixel 5（Android） | 0 | **0（可安装）** | activated |
| iPhone 14（Safari UA） | 0 | —（iOS 不走这套判定） | activated |

- 桌面 Chrome/Edge：地址栏右侧出「安装」图标，装完是独立窗口 + 任务栏图标（512 素材）。
- Android Chrome：菜单「安装应用 / 添加到主屏幕」，图标与启动图为深底霓虹 K。
- iOS Safari：分享 →「添加到主屏幕」，用 `apple-touch-icon` 180、`apple-mobile-web-app-capable` 决定全屏打开。
  （iOS 的判定没法自动化，只能靠这两个标签 + 真机点一次；标签已就位。）
- 资源自检：`site-manifest.json` 978B、`kisss-favicon-v5.png` 171854B、`kisss-icon-192/512` 47763/222638B、
  `apple-touch-icon-kisss-v5.png` 42979B、`sw.js` 874B、`favicon.ico` 6820B，全部 200 且 MIME 正确。

## 五、回滚

- 站点整站备份：`/root/site_backup_before_pwa_202612071439.tgz`（178M，含 `ai-girl-malaysia.com` 与 `admin/dist`）
- 品牌包备份：`/root/brandkit_bak_20261207/`
- nginx 备份：`/root/kiss.conf.bak_2026120714xx`、`/root/kiss-cdn-origin.conf.bak_2026120714xx`
- 旧图标 `kisss-favicon-v4.png` / `apple-touch-icon-kisss-v4.png` 仍留在站点根，未被引用，可直接回指。
