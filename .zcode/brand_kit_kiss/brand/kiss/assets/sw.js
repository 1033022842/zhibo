/* kisss.ai 的 service worker —— 只为「可安装」服务，不做缓存拦截。
 *
 * 为什么需要它：Chrome 桌面/安卓把站点当成「可安装应用」，要求 manifest 之外还有一个
 * 带 fetch 处理器的 SW。这里显式注册一个空处理器（不调用 respondWith），请求仍按浏览器
 * 默认走网络，因此不会缓存 HTML/接口、也不会影响登录态（JWT 在 localStorage）。
 *
 * 以后要做离线壳再加缓存策略；不要在这里写全站 network-first 缓存——
 * 站点是 /ai/ 下的多页应用，接口带 Authorization 头，缓存会串账号。
 */
self.addEventListener('install', function () { self.skipWaiting() })

self.addEventListener('activate', function (e) {
  e.waitUntil(self.clients.claim())
})

self.addEventListener('fetch', function () { /* 交给浏览器默认处理 */ })
