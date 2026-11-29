/* 落地页入口配置：landing.html 打开时读 /api/live/landingConfig
     redirect → 立刻 location.replace(target)，落地页不留停留
     landing  → 只把页内 CTA（./Home.html / index.html / Chat.html，或带 data-cta 的 a）改写成 target
   后台：内容运营 → 落地页设置；接口失败 / 超时 / 配置不合法一律按 landing 处理，页面照常可用。
   调试：landing.html?fy_lp=landing 强制留在落地页（后台「预览落地页」就用这个链接）。
   接口：GET /api/live/landingConfig → {code,msg,data:{mode,target}}（API 已带 no-store） */
(function () {
  'use strict'
  if (window.__fyLanding) return
  window.__fyLanding = true

  var API = '/api/live/landingConfig'
  var CTA_FILES = ['home.html', 'index.html', 'chat.html']
  var SELECTOR = 'a[data-cta], a[href]'
  var HIDE_ID = 'fy-landing-hide'
  var TIMEOUT_MS = 1500

  /* 等接口期间先把页面藏住，避免 redirect 模式下落地页闪一下；
     接口失败/超时/走 landing 都会立刻恢复，最长 1.5s。 */
  function hidePage() {
    try {
      if (document.getElementById(HIDE_ID)) return
      var st = document.createElement('style')
      st.id = HIDE_ID
      st.appendChild(document.createTextNode('html{visibility:hidden}'))
      ;(document.head || document.documentElement).appendChild(st)
    } catch (e) {}
  }

  function showPage() {
    try {
      var el = document.getElementById(HIDE_ID)
      if (el && el.parentNode) el.parentNode.removeChild(el)
    } catch (e2) {}
  }

  function forceLanding() {
    return /(^|[?&])fy_lp=landing(&|#|$)/.test(location.search || '')
  }

  function trim(s) {
    return String(s == null ? '' : s).replace(/^\s+|\s+$/g, '')
  }

  /* 只认「站内相对路径 / ./ / 绝对 http(s)://」，其它值一律不动页面 */
  function safeTarget(t) {
    if (!t || t.length > 255) return ''
    if (/[\s"'<>\\`]/.test(t)) return ''
    if (t.indexOf('//') === 0) return ''
    if (/^https?:\/\//i.test(t)) return t
    if (t.indexOf('/') !== 0 && t.indexOf('./') !== 0) return ''
    if (/(^|\/)\.\.(\/|$)/.test(t)) return ''
    return t
  }

  function withSearch(t) {
    if (t.indexOf('?') !== -1 || t.indexOf('#') !== -1) return t
    var s = location.search || ''
    return s ? t + s : t
  }

  /* './Home.html?px=1#top' → 'home.html'；外站绝对地址返回 '' */
  function normHref(a) {
    var href = a.getAttribute('href') || ''
    if (!href) return ''
    if (/^(mailto:|tel:|javascript:|data:|#)/i.test(href)) return ''
    if (/^https?:\/\//i.test(href)) {
      var host = ''
      try { host = new URL(href, location.href).host } catch (e) { return '' }
      if (host !== location.host) return ''
      href = href.replace(/^https?:\/\/[^/]+/i, '')
    }
    href = href.split('#')[0].split('?')[0]
    href = href.replace(/^\.\//, '').replace(/^\/+/, '')
    return href.toLowerCase()
  }

  function isCta(a) {
    if (a.hasAttribute('data-cta')) return true
    return CTA_FILES.indexOf(normHref(a)) !== -1
  }

  /* 把所有 CTA 指向 target，保留原链接自带的 ?utm/px 参数 */
  function applyTarget(target) {
    var list = document.querySelectorAll(SELECTOR)
    for (var i = 0; i < list.length; i++) {
      var a = list[i]
      if (!isCta(a)) continue
      var href = a.getAttribute('href') || ''
      var next = target
      var qi = href.indexOf('?')
      if (qi !== -1 && target.indexOf('?') === -1) next = target + href.slice(qi)
      if (a.getAttribute('href') !== next) a.setAttribute('href', next)
    }
  }

  function scheduleApply(target) {
    applyTarget(target)
    if (document.readyState === 'loading') {
      document.addEventListener('DOMContentLoaded', function () { applyTarget(target) })
    }
    window.addEventListener('load', function () {
      applyTarget(target)
      setTimeout(function () { applyTarget(target) }, 1200)
    })
  }

  function apply(cfg) {
    var mode = cfg && cfg.mode === 'redirect' ? 'redirect' : 'landing'
    var target = safeTarget(trim(cfg && cfg.target))

    if (!target) { showPage(); return }

    if (mode === 'redirect' && !forceLanding()) {
      location.replace(withSearch(target))
      setTimeout(showPage, 3000) /* 兜底：万一没跳走也别留白屏 */
      return
    }

    showPage()
    scheduleApply(target)
  }

  function run() {
    var preview = forceLanding()
    if (!preview && document.readyState === 'loading') hidePage()

    var done = false
    var finish = function (cfg) {
      if (done) return
      done = true
      clearTimeout(timer)
      apply(cfg)
    }
    var timer = setTimeout(function () { finish(null) }, TIMEOUT_MS)

    try {
      fetch(API, {
        cache: 'no-store',
        credentials: 'omit',
        headers: { Accept: 'application/json' }
      })
        .then(function (r) { return r.ok ? r.json() : null })
        .then(function (d) { finish(d && d.data ? d.data : null) })
        .catch(function () { finish(null) })
    } catch (e) {
      finish(null)
    }
  }

  run()
})()
