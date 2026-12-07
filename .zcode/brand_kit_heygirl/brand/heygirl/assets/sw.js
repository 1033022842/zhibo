/* Service worker: 只为让 Chrome 判定站点可安装。
 * 故意不缓存任何请求 —— 站点把 JWT 放在 localStorage，缓存 HTML/JS 会串账号，
 * fetch 处理器留空即可满足可安装的三个条件之一（有 SW + 有 fetch 监听）。 */
self.addEventListener('install', function () { self.skipWaiting(); });
self.addEventListener('activate', function (e) { e.waitUntil(self.clients.claim()); });
self.addEventListener('fetch', function () { /* 不调用 respondWith，走浏览器默认网络路径 */ });
