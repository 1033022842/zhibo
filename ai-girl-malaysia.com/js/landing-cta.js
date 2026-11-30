/* 落地页入口配置：landing.html 打开时读 /api/live/landingConfig
     redirect → 立刻 location.replace(target)，落地页不留停留
     landing  → 原样展示：不改写任何按钮（后台「正常展示落地页」时目标页是禁用的）
   后台：营销推广 → 推广与像素 → 落地页入口；接口失败 / 超时 / 配置不合法一律按 landing 处理，页面照常可用。
   调试：landing.html?fy_lp=landing 强制留在落地页（后台「预览落地页」就用这个链接）。
   接口：GET /api/live/landingConfig → {code,msg,data:{mode,target}}（API 已带 no-store） */
(function () {
  'use strict'
  if (window.__fyLanding) return
  window.__fyLanding = true

  var API = '/api/live/landingConfig'
  var MODE_KEY = 'fy.lp.mode'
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

  function cachedMode() {
    try { return localStorage.getItem(MODE_KEY) || '' } catch (e) { return '' }
  }

  function rememberMode(mode) {
    try { localStorage.setItem(MODE_KEY, mode) } catch (e) {}
  }

  function apply(cfg) {
    var mode = cfg && cfg.mode === 'redirect' ? 'redirect' : 'landing'
    rememberMode(mode)
    var target = safeTarget(trim(cfg && cfg.target))

    /* 「正常展示落地页」= 页面原样展示，不改按钮也不跳转；目标页只在 redirect 模式下生效 */
    if (mode !== 'redirect') { showPage(); return }
    if (!target || forceLanding()) { showPage(); return }

    location.replace(withSearch(target))
    setTimeout(showPage, 3000) /* 兜底：万一没跳走也别留白屏 */
  }

  function run() {
    var preview = forceLanding()
    /* 只有「上次已知是 redirect」才先藏页面，避免正常展示落地页时白屏 1.5s */
    if (!preview && cachedMode() === 'redirect' && document.readyState === 'loading') hidePage()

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
