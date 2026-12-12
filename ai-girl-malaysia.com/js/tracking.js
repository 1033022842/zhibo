/**
 * 全站追踪与客服（各页面 <head> 引入）
 *
 * 1) 像素：从后台「营销推广」拉配置，动态注入多条像素（Meta / TikTok / Google / 自定义代码，条数不限）
 *    每条像素可单独设置要接收的事件与生效的推广域名（像素上的测试码只给后台「测试回传」用，前端不带）
 * 2) 转化事件：window.SugusTrack.event('register'|'recharge'|'subscribe', {value, currency})
 * 3) 客服：右下角悬浮按钮 + 统一客服弹窗；页面里原有的 Contact Us 入口改为打开同一个弹窗
 * 4) 渠道点击会回写计数（后台「客服渠道」列表可看）
 *
 * 配置来源：GET /api/v1/site/config（后台保存后 60 秒内生效，无需重新发版）
 * 全部逻辑都做了降级：拿不到配置、脚本被拦截、接口报错都不影响页面本身。
 *
 * @version 20261212geo1 业务事件不再携带 test_event_code，避免被 Facebook 当测试流量
 */
(function () {
  'use strict'

  var CFG_URL = '/api/v1/site/config'
  var CLICK_URL = '/api/v1/site/csClick'
  var CACHE_KEY = 'sugus.site.cfg.v2'
  var CACHE_TTL = 60000

  var cfg = null

  /* ---------------- 来源归因（域名 / ?ch，与任何像素无关） ----------------
     首次落地时记录来源域名、渠道参数、以及广告归因明细（utm_* 与 FB 宏参数），
     注册时由 main.js 一起提交给后端。首触归因：已记录过就不再覆盖。 */
  var ATTR_KEYS = [
    'utm_source', 'utm_medium', 'utm_campaign', 'utm_term', 'utm_content',
    'campaign_id', 'campaign_name', 'adset_id', 'adset_name', 'ad_id', 'ad_name', 'fbclid',
    // 各广告平台点击 ID：Google(gclid/gbraid/wbraid) / TikTok(ttclid) / Microsoft(msclkid)
    'gclid', 'gbraid', 'wbraid', 'ttclid', 'msclkid'
  ]

  /* ---------------- 平台识别（与后端 PromoService 规则保持一致） ----------------
     X / TikTok / Instagram / Reddit / Threads / YouTube 等社媒的内置浏览器经常不带 Referer，
     所以最可靠的是「每个平台一条推广链接」（链接带 ?px= 或 ?ch=）。
     这里先根据参数 + Referer 识别一次，注册时作为 reg_platform 提交。 */
  function detectPlatform(text, refHost) {
    var s = String(text || '').toLowerCase()
    var rules = [
      ['youtube', /youtube|youtu\.be|(?:^|[^a-z])yt\d*(?:[^a-z]|$)/i],
      ['instagram', /instagram|insta|(?:^|[^a-z])(?:ig|ins)\d*(?:[^a-z]|$)/i],
      ['threads', /threads/i],
      ['reddit', /reddit|redd\.it/i],
      ['x', /twitter|x-twitter|x\.com|t\.co|(?:^|[\s_])x\d*(?:[-\s_]|$)/i],
      ['tiktok', /tiktok|douyin|(?:^|[^a-z])tt\d*(?:[^a-z]|$)/i],
      ['facebook', /facebook|(?:^|[^a-z])fb\d*(?:[^a-z]|$)|meta|messenger/i],
      ['snapchat', /snapchat|(?:^|[^a-z])snap\d*(?:[^a-z]|$)/i],
      ['kwai', /kwai|kuaishou/i],
      ['pinterest', /pinterest|pin\.it/i],
      ['bing', /bing/i],
      ['linkedin', /linkedin|lnkd\.in/i],
      ['quora', /quora/i],
      ['telegram', /telegram|t\.me|(?:^|[^a-z])tg\d*(?:[^a-z]|$)/i],
      ['whatsapp', /whatsapp|wa\.me|(?:^|[^a-z])wa\d*(?:[^a-z]|$)/i],
      ['line', /(?:^|[^a-z])line\d*(?:[^a-z]|$)/i],
      ['discord', /discord/i],
      ['google', /google|adwords|(?:^|[^a-z])(?:gdn|gg)\d*(?:[^a-z]|$)/i]
    ]
    for (var i = 0; i < rules.length; i++) {
      if (rules[i][1].test(s)) return rules[i][0]
    }

    var h = String(refHost || '').toLowerCase().replace(/^www\./, '')
    if (!h) return ''
    var map = {
      x: ['x.com', 'twitter.com', 't.co'],
      tiktok: ['tiktok.com'],
      instagram: ['instagram.com', 'ig.me'],
      reddit: ['reddit.com', 'redd.it'],
      threads: ['threads.net', 'threads.com'],
      youtube: ['youtube.com', 'youtu.be'],
      facebook: ['facebook.com', 'fb.com', 'fb.me'],
      snapchat: ['snapchat.com'],
      kwai: ['kwai.com', 'kwai-video.com'],
      pinterest: ['pinterest.com', 'pin.it'],
      bing: ['bing.com'],
      linkedin: ['linkedin.com', 'lnkd.in'],
      quora: ['quora.com'],
      telegram: ['t.me', 'telegram.me'],
      whatsapp: ['wa.me', 'whatsapp.com'],
      line: ['line.me', 'line.com'],
      discord: ['discord.com', 'discord.gg']
    }
    var keys = Object.keys(map)
    for (var k = 0; k < keys.length; k++) {
      var hosts = map[keys[k]]
      for (var j = 0; j < hosts.length; j++) {
        if (h === hosts[j] || h.slice(-(hosts[j].length + 1)) === '.' + hosts[j]) return keys[k]
      }
    }
    if (/^google\.[a-z.]+$/.test(h)) return 'google'
    return ''
  }

  function refererHost() {
    try {
      var h = document.referrer ? new URL(document.referrer).hostname : ''
      return String(h || '').toLowerCase()
    } catch (e) { return '' }
  }

  ;(function captureSource() {
    try {
      var q = new URLSearchParams(location.search)

      /* 首次到访，或本次落地显式带了渠道参数，才写归因：
         同一域名下老访客点新渠道链接（如先 FB 再 ?ch=telegram）也要按最后一次显式点击归属，
         否则 reg_channel 会永远停在第一次的空值/旧渠道上。 */
      var explicitCh = String(q.get('ch') || q.get('src') || q.get('utm_source') || '').trim().slice(0, 64)
      if (localStorage.getItem('reg_domain') === null || explicitCh) {
        var host = (location.hostname || '').toLowerCase()
        if (!host || /^\d+\.\d+\.\d+\.\d+$/.test(host) || host === 'localhost') host = ''
        var ch = String(q.get('ch') || q.get('src') || q.get('utm_source') || '').slice(0, 64)
        var refH = refererHost()
        if (refH === (location.hostname || '').toLowerCase()) refH = ''
        var hint = [
          ch,
          String(q.get('name') || ''),
          String(q.get('utm_medium') || ''),
          refH
        ].join(' ')
        var platform = detectPlatform(hint, refH)
        if (!platform) platform = (refH === '' && hint.trim() === '') ? 'direct' : 'other'
        localStorage.setItem('reg_domain', host)
        localStorage.setItem('reg_platform', platform)
        if (ch) localStorage.setItem('reg_channel', ch)
        var exp = new Date(Date.now() + 90 * 864e5).toUTCString()
        document.cookie = 'reg_domain=' + encodeURIComponent(host) + ';expires=' + exp + ';path=/;SameSite=Lax'
        if (ch) document.cookie = 'reg_channel=' + encodeURIComponent(ch) + ';expires=' + exp + ';path=/;SameSite=Lax'
      }

      // 广告归因明细：广告系列 / 广告组 / 广告（FB 链接可在「网址参数」里带
      // campaign_name={{campaign.name}}&adset_name={{adset.name}}&ad_name={{ad.name}}）
      if (localStorage.getItem('sugus.attr') === null) {
        var attr = {}
        // 点击 ID 常超过 128 字符（ttclid 尤甚），单独放宽到 255，避免截断后无法回传平台
        var CLICK_IDS = { gclid: 1, gbraid: 1, wbraid: 1, ttclid: 1, msclkid: 1 }
        for (var i = 0; i < ATTR_KEYS.length; i++) {
          var v = String(q.get(ATTR_KEYS[i]) || '').trim()
          if (v) attr[ATTR_KEYS[i]] = v.slice(0, CLICK_IDS[ATTR_KEYS[i]] ? 255 : 128)
        }
        localStorage.setItem('sugus.attr', JSON.stringify(attr))
      }
    } catch (e) { /* 隐私模式忽略 */ }
  })()

  /* ---------------- 推广参数（?px= / ?l= / ?ch= / ?name=） ----------------
     推广链接可带 ?px=<后台像素ID 或 像素编号> 与 ?l=<推广链接ID>（短链接），
     也兼容旧版 ?ch=<渠道> 与 ?name=<链接名称>。落地后：
     1) 像素绑定写 localStorage（90 天），站内切页面时继续只打这一个像素；
     2) 链接参数写 sessionStorage，站内切页面时继续带在 URL 上（标签页关闭即失效）；
     3) ?l= 为后台生成的推广链接 ID，注册时提交 reg_link，由服务端反解出链接名称。 */
  var PROMO_KEYS = ['px', 'l', 'ch', 'name']

  function readUrlPromo() {
    var out = {}
    try {
      var q = new URLSearchParams(location.search)
      for (var i = 0; i < PROMO_KEYS.length; i++) {
        var k = PROMO_KEYS[i]
        var raw = q.get(k)
        if (k === 'ch' && !raw) raw = q.get('src') || q.get('utm_source') || ''
        var v = String(raw || '').trim().slice(0, 64)
        if (v) out[k] = v
      }
      if (!out.px) {
        var p = String(q.get('pixel_id') || '').trim().slice(0, 64)
        if (p) out.px = p
      }
    } catch (e) { /* 忽略 */ }
    return out
  }

  function readStoredPromo(key) {
    var v = ''
    try { v = localStorage.getItem('promo_' + key) || '' } catch (e) { /* 忽略 */ }
    if (!v) {
      try {
        var m = document.cookie.match(new RegExp('(?:^|;\\s*)promo_' + key + '=([^;]*)'))
        if (m) v = decodeURIComponent(m[1])
      } catch (e) { /* 忽略 */ }
    }
    return v
  }

  var pxOverride = ''
  ;(function capturePromo() {
    var fromUrl = readUrlPromo()
    // 落地带参 → 写 localStorage + Cookie，之后其它页面继续生效
    for (var i = 0; i < PROMO_KEYS.length; i++) {
      var k = PROMO_KEYS[i]
      var v = fromUrl[k]
      if (!v || readStoredPromo(k) === v) continue
      try { localStorage.setItem('promo_' + k, v) } catch (e) { /* 忽略 */ }
      try {
        var exp = new Date(Date.now() + 90 * 864e5).toUTCString()
        document.cookie = 'promo_' + k + '=' + encodeURIComponent(v) + ';expires=' + exp + ';path=/;SameSite=Lax'
      } catch (e) { /* 忽略 */ }
    }
    // 本次会话带进来的链接参数（只活到标签页关闭）
    try {
      for (var j = 0; j < PROMO_KEYS.length; j++) {
        var sk = PROMO_KEYS[j]
        if (fromUrl[sk]) sessionStorage.setItem('sugus.promo.' + sk, fromUrl[sk])
      }
    } catch (e) { /* 忽略 */ }
    pxOverride = fromUrl.px || readStoredPromo('px') || ''
  })()

  /* ---------------- 流量来源：落地访问上报 ----------------
     每个标签页会话只上报一次（sessionStorage 标记），记录：
     平台 / 域名 / Referer / 渠道 / 推广链接 / 像素 / 广告宏参数。
     后台「流量来源」面板按平台统计 访问 → 注册 → 付费。
     任何异常都不影响页面。 */
  function newId(prefix) {
    try {
      if (window.crypto && window.crypto.randomUUID) return prefix + crypto.randomUUID()
    } catch (e) { /* 忽略 */ }
    return prefix + Date.now().toString(36) + Math.random().toString(36).slice(2, 10)
  }

  function readCookie(name) {
    try {
      var m = document.cookie.match(new RegExp('(?:^|;\\s*)' + name + '=([^;]*)'))
      return m ? decodeURIComponent(m[1]) : ''
    } catch (e) { return '' }
  }

  function visitorId() {
    var vid = ''
    try { vid = localStorage.getItem('sugus.vid') || '' } catch (e) { /* 忽略 */ }
    if (!vid) vid = readCookie('sugus_vid')
    if (!vid) {
      vid = newId('v_')
      try { localStorage.setItem('sugus.vid', vid) } catch (e) { /* 忽略 */ }
      try {
        var exp = new Date(Date.now() + 365 * 864e5).toUTCString()
        document.cookie = 'sugus_vid=' + encodeURIComponent(vid) + ';expires=' + exp + ';path=/;SameSite=Lax'
      } catch (e) { /* 忽略 */ }
    }
    return vid
  }

  function sessionId() {
    var sid = ''
    try { sid = sessionStorage.getItem('sugus.sid') || '' } catch (e) { /* 忽略 */ }
    if (!sid) {
      sid = newId('s_')
      try { sessionStorage.setItem('sugus.sid', sid) } catch (e) { /* 忽略 */ }
    }
    return sid
  }

  ;(function reportVisit() {
    try {
      if (/^\/(admin|api|storage)\//.test(location.pathname)) return
      if (sessionStorage.getItem('sugus.visit.sent') === '1') return
      sessionStorage.setItem('sugus.visit.sent', '1')

      var q = new URLSearchParams(location.search)
      var attr = {}
      try { attr = JSON.parse(localStorage.getItem('sugus.attr') || '{}') || {} } catch (e) { attr = {} }

      function first() {
        for (var i = 0; i < arguments.length; i++) {
          var v = arguments[i]
          if (v) return String(v)
        }
        return ''
      }

      // 本次落地 URL 自带推广参数时，只用本次参数；否则才回落到 90 天首触存储，
      // 避免「老 FB 首触」把新的 X 链接访问记成 FB。
      var urlHasPromo = !!(q.get('px') || q.get('pixel_id') || q.get('l') || q.get('ch') || q.get('name'))
      function promo(urlVal, storedKey) {
        if (urlHasPromo) return urlVal || ''
        return urlVal || readStoredPromo(storedKey)
      }

      var payload = {
        vid: visitorId(),
        sid: sessionId(),
        domain: (location.hostname || '').toLowerCase(),
        landing: location.pathname + location.search,
        referer: document.referrer || '',
        ch: promo(first(q.get('ch'), q.get('src'), q.get('utm_source')), 'ch'),
        l: promo(q.get('l'), 'l'),
        name: promo(q.get('name'), 'name'),
        px: promo(first(q.get('px'), q.get('pixel_id')), 'px'),
        utm_source: first(q.get('utm_source'), attr.utm_source),
        utm_medium: first(q.get('utm_medium'), attr.utm_medium),
        campaign: first(attr.campaign_name, attr.campaign_id, q.get('utm_campaign')),
        adset: first(attr.adset_name, attr.adset_id, q.get('utm_term')),
        ad: first(attr.ad_name, attr.ad_id, q.get('utm_content')),
        ua: navigator.userAgent || ''
      }

      fetch('/api/v1/site/visit', {
        method: 'POST',
        headers: { 'Content-Type': 'application/json' },
        body: JSON.stringify(payload),
        keepalive: true,
        credentials: 'omit'
      }).catch(function () { /* 统计失败不影响页面 */ })
    } catch (e) { /* 隐私模式 / API 不可用：忽略 */ }
  })()

  /* 站内切页面时把会话里的推广参数继续带上，避免「点几下导航参数就没了」 */
  ;(function passPromoToLinks() {
    function sessionPromo() {
      var out = []
      for (var i = 0; i < PROMO_KEYS.length; i++) {
        var k = PROMO_KEYS[i]
        var v = ''
        try { v = sessionStorage.getItem('sugus.promo.' + k) || '' } catch (e) { /* 忽略 */ }
        if (v) out.push([k, v])
      }
      return out
    }
    function withPromo(href) {
      var add = sessionPromo()
      if (!add.length) return null
      var u
      try { u = new URL(href, location.href) } catch (e) { return null }
      if (u.origin !== location.origin) return null
      if (/^\/(api|storage)\//.test(u.pathname)) return null
      var changed = false
      for (var i = 0; i < add.length; i++) {
        if (!u.searchParams.get(add[i][0])) { u.searchParams.set(add[i][0], add[i][1]); changed = true }
      }
      return changed ? (u.pathname + u.search + u.hash) : null
    }
    // 1) 当前地址栏补全（已有则不重复加）
    try {
      var cur = withPromo(location.pathname + location.search + location.hash)
      if (cur) history.replaceState(history.state, '', cur)
    } catch (e) { /* 忽略 */ }
    // 2) 站内链接：捕获阶段改写 href（Turbo 与普通跳转都会带上）
    if (window.__sugusPromoLinkBound) return
    window.__sugusPromoLinkBound = true
    document.addEventListener('click', function (e) {
      if (e.defaultPrevented || e.button !== 0 || e.metaKey || e.ctrlKey || e.shiftKey || e.altKey) return
      var a = e.target && e.target.closest ? e.target.closest('a[href]') : null
      if (!a) return
      if ((a.target && a.target !== '_self') || a.hasAttribute('download')) return
      var href = a.getAttribute('href') || ''
      if (!href || href.charAt(0) === '#' || /^(javascript:|mailto:|tel:|blob:|data:)/i.test(href)) return
      var next = withPromo(href)
      if (next) a.setAttribute('href', next)
    }, true)
  })()

  /* ---------------- 配置读取（带 60s 会话缓存，减少后台压力） ---------------- */

  function readCache() {
    try {
      var raw = sessionStorage.getItem(CACHE_KEY)
      if (!raw) return null
      var o = JSON.parse(raw)
      if (!o || !o.t || Date.now() - o.t > CACHE_TTL) return null
      return o.d
    } catch (e) { return null }
  }

  function writeCache(data) {
    try { sessionStorage.setItem(CACHE_KEY, JSON.stringify({ t: Date.now(), d: data })) } catch (e) { /* 隐私模式忽略 */ }
  }

  /* ---------------- 地区封禁（服务端 403 / A0403） ----------------
     /api/ 被 GeoBlock 拦下时返回 403 + A0403。页面本身是静态文件仍能打开，
     所以这里把提示直接盖在页面上，并记住本次会话，避免刷新后先闪一下站点。 */
  var GEO_KEY = 'sugus.geo.blocked'

  function showGeoOverlay(msg) {
    if (document.getElementById('fyGeoBlock')) return
    var box = document.createElement('div')
    box.id = 'fyGeoBlock'
    box.setAttribute('style', [
      'position:fixed', 'inset:0', 'z-index:2147483647', 'background:#0b0b0d',
      'display:flex', 'align-items:center', 'justify-content:center', 'padding:24px',
      'font-family:Poppins,-apple-system,BlinkMacSystemFont,"Segoe UI","PingFang SC",sans-serif',
      'color:#fff', 'text-align:center'
    ].join(';'))
    box.innerHTML = '<div style="max-width:430px">' +
      '<div style="width:56px;height:56px;border-radius:50%;margin:0 auto 18px;' +
        'background:linear-gradient(135deg,#fc768a,#e65073);display:flex;align-items:center;' +
        'justify-content:center;font-size:26px">&#127757;</div>' +
      '<div style="font-size:21px;font-weight:800;letter-spacing:-.2px">Not available in your region</div>' +
      '<div data-geo-msg style="margin-top:10px;font-size:14px;line-height:1.65;color:#a4a4a4"></div>' +
      '<div style="margin-top:24px;font-size:12px;color:#6b6b73"></div>' +
    '</div>'
    box.querySelector('[data-geo-msg]').textContent = msg || ''
    box.lastChild.lastChild.textContent = location.hostname || ''
    ;(document.body || document.documentElement).appendChild(box)
    try { document.documentElement.style.overflow = 'hidden' } catch (e) { /* 忽略 */ }
  }

  function geoBlocked(msg, remember) {
    pixelsReady = true
    pendingEvents.length = 0
    if (remember) {
      try { sessionStorage.setItem(GEO_KEY, msg || '1') } catch (e) { /* 忽略 */ }
    }
    showGeoOverlay(msg)
  }

  function start() {
    var remembered = ''
    try { remembered = sessionStorage.getItem(GEO_KEY) || '' } catch (e) { /* 忽略 */ }
    if (remembered) { geoBlocked(remembered === '1' ? '' : remembered, false); return }

    var cached = readCache()
    if (cached) { boot(cached); return }
    var url = CFG_URL + '?t=' + Math.floor(Date.now() / CACHE_TTL)
    var req
    try { req = fetch(url, { credentials: 'omit' }) } catch (e) { return }
    req.then(function (r) {
      // 地区封禁：403 且业务码 A0403，直接把提示盖在页面上
      if (r.status === 403) {
        return r.json().then(function (j) {
          if (j && j.code === 'A0403') { geoBlocked(j.msg || '', true); return null }
          return null
        }, function () { return null })
      }
      return r.json()
    })
      .then(function (d) {
        if (!d || d.code !== '00000' || !d.data) return
        writeCache(d.data)
        boot(d.data)
      })
      .catch(function () { /* 接口不可用则整站保持原样 */ pixelsReady = true; pendingEvents.length = 0 })
  }

  function boot(data) {
    cfg = data || {}
    try { injectPixels(cfg.pixels || {}) } catch (e) { /* 统计脚本失败不影响页面 */ }
    pixelsReady = true
    flushPending()
    onReady(function () { try { initCs(cfg.cs || {}) } catch (e) { /* 客服失败不影响页面 */ } })
  }

  /** 补发「像素就绪前」积压的转化事件 */
  function flushPending() {
    var q = pendingEvents.slice()
    pendingEvents.length = 0
    for (var i = 0; i < q.length; i++) {
      try { dispatchEvent(q[i][0], q[i][1], q[i][2]) } catch (e) { /* 单条失败忽略 */ }
    }
  }

  function onReady(fn) {
    if (document.readyState === 'loading') document.addEventListener('DOMContentLoaded', fn)
    else fn()
  }

  /* ---------------- 像素注入（支持多条像素，每条有自己的渠道 / 事件 / 域名 / 测试编码） ---------------- */

  // 各渠道在广告后台对应的事件名（与后端 PromoService::PLATFORM_EVENTS 保持一致）
  var PLATFORM_EVENTS = {
    facebook: { register: 'CompleteRegistration', recharge: 'Purchase',        subscribe: 'Subscribe',       login: 'Lead' },
    tiktok:   { register: 'CompleteRegistration', recharge: 'CompletePayment', subscribe: 'Subscribe',       login: 'Login' },
    google:   { register: 'sign_up',              recharge: 'purchase',        subscribe: 'subscribe',       login: 'login' },
    // X（Twitter）：标准事件名，twq('track', …)；会员开通没有对应标准事件，按 Purchase 计
    x:        { register: 'CompleteRegistration', recharge: 'Purchase',        subscribe: 'Purchase',        login: 'Lead' }
  }

  var ALL_EVENTS = ['register', 'recharge', 'subscribe']

  // 本次页面实际启用的像素：[{ platform, events, test }]
  var targets = []
  // 像素注入是异步的（要先拉 /api/v1/site/config）。付款成功往往在返回页面后立刻触发，
  // 早于像素就绪会导致 Purchase/Subscribe 被吞掉，所以先入队，注入完成后统一补发。
  var pixelsReady = false
  var pendingEvents = []
  var fbReady = false
  var ttReady = false
  var xReady = false
  var xLoaded = false
  var xInited = {}
  var xPending = []
  var xSent = {}
  var gtagReady = false

  function addScript(src, async) {
    var s = document.createElement('script')
    s.async = async !== false
    s.src = src
    document.head.appendChild(s)
    return s
  }

  /** 推广域名过滤：留空 = 全部域名；支持 a.com 与 *.a.com */
  function domainMatched(domains) {
    if (!domains || !domains.length) return true
    var host = (location.hostname || '').toLowerCase()
    for (var i = 0; i < domains.length; i++) {
      var d = String(domains[i] || '').toLowerCase().replace(/^https?:\/\//, '').replace(/[/:].*$/, '')
      if (!d || d === '*') return true
      if (d === host) return true
      if (d.charAt(0) === '*' && host.slice(-(d.length - 1)) === d.slice(1)) return true
    }
    return false
  }

  function ensureFb() {
    if (fbReady) return
    ;(function (f, b, e, v, n, t, s) {
      if (f.fbq) return
      n = f.fbq = function () { n.callMethod ? n.callMethod.apply(n, arguments) : n.queue.push(arguments) }
      if (!f._fbq) f._fbq = n
      n.push = n
      n.loaded = true
      n.version = '2.0'
      n.queue = []
      t = b.createElement(e)
      t.async = true
      t.src = v
      s = b.getElementsByTagName(e)[0]
      s.parentNode.insertBefore(t, s)
    })(window, document, 'script', 'https://connect.facebook.net/en_US/fbevents.js')
    fbReady = true
  }

  /**
   * X（Twitter）通用网站代码：uwt.js + twq('config', <pixelId>)
   * 事件用 twq('track', <标准事件名>, {...})，与 twitter 后台的转化事件对应。
   */
  function ensureX() {
    if (xReady) return
    ;(function (e, t, n, s, u, a) {
      e.twq || (s = e.twq = function () {
        s.exe ? s.exe.apply(s, arguments) : s.queue.push(arguments)
      },
        s.version = '1.1',
        s.queue = [],
        u = t.createElement(n),
        u.async = !0,
        u.src = 'https://static.ads-twitter.com/uwt.js',
        u.onload = function () {
          xLoaded = true
          for (var k in xInited) {
            if (xInited.hasOwnProperty(k)) {
              try { window.twq('config', k) } catch (err) {}
            }
          }
          flushX()
        },
        a = t.getElementsByTagName(n)[0],
        a.parentNode.insertBefore(u, a))
    })(window, document, 'script')
    xReady = true
  }

  /**
   * X 事件入队：uwt.js 没加载完先缓存，加载完统一补发。
   * 同一个 event_id 只发一次，避免重复 config 造成双发。
   */
  function queueX(evt, payload, eid) {
    var k = eid ? (evt + '|' + eid) : (evt + '|' + JSON.stringify(payload || {}))
    if (xSent[k]) return
    xSent[k] = 1
    if (xLoaded && window.twq) {
      try { window.twq('track', evt, payload, eid ? { event_id: eid } : undefined) } catch (e) {}
      return
    }
    xPending.push([evt, payload, eid])
  }

  function flushX() {
    while (xPending.length) {
      var it = xPending.shift()
      try { window.twq('track', it[0], it[1], it[2] ? { event_id: it[2] } : undefined) } catch (e) {}
    }
  }

  function ensureTt() {
    if (ttReady) return
    ;(function (w, d, t) {
      w.TiktokAnalyticsObject = t
      var ttq = w[t] = w[t] || []
      ttq.methods = ['page', 'track', 'identify', 'instances', 'debug', 'on', 'off', 'once', 'ready', 'alias', 'group', 'enableCookie', 'disableCookie', 'holdConsent', 'revokeConsent', 'grantConsent']
      ttq.setAndDefer = function (obj, method) {
        obj[method] = function () { obj.push([method].concat(Array.prototype.slice.call(arguments, 0))) }
      }
      for (var i = 0; i < ttq.methods.length; i++) ttq.setAndDefer(ttq, ttq.methods[i])
      ttq.instance = function (id) {
        var inst = ttq._i[id] || []
        for (var j = 0; j < ttq.methods.length; j++) ttq.setAndDefer(inst, ttq.methods[j])
        return inst
      }
      ttq.load = function (id) {
        var url = 'https://analytics.tiktok.com/i18n/pixel/events.js'
        ttq._i = ttq._i || {}
        ttq._i[id] = []
        ttq._i[id]._u = url
        ttq._t = ttq._t || {}
        ttq._t[id] = +new Date()
        ttq._o = ttq._o || {}
        ttq._o[id] = {}
        var s = d.createElement('script')
        s.type = 'text/javascript'
        s.async = true
        s.src = url + '?sdkid=' + id + '&lib=' + t
        var first = d.getElementsByTagName('script')[0]
        first.parentNode.insertBefore(s, first)
      }
    })(window, document, 'ttq')
    ttReady = true
  }

  /** GA4 / Ads：多个 ID 共用一个 gtag.js 与 dataLayer */
  function ensureGtag(firstId) {
    window.dataLayer = window.dataLayer || []
    window.gtag = window.gtag || function () { window.dataLayer.push(arguments) }
    if (gtagReady) return
    window.gtag('js', new Date())
    if (firstId) addScript('https://www.googletagmanager.com/gtag/js?id=' + encodeURIComponent(firstId))
    gtagReady = true
  }

  function loadGtm(id) {
    ;(function (w, d, s, l, i) {
      w[l] = w[l] || []
      w[l].push({ 'gtm.start': new Date().getTime(), event: 'gtm.js' })
      var f = d.getElementsByTagName(s)[0]
      var j = d.createElement(s)
      j.async = true
      j.src = 'https://www.googletagmanager.com/gtm.js?id=' + encodeURIComponent(i)
      f.parentNode.insertBefore(j, f)
    })(window, document, 'script', 'dataLayer', id)
  }

  /** 自定义像素代码：原样注入页面；含 <script> 的重新执行一次 */
  function injectCode(code) {
    var html = String(code || '').trim()
    if (!html) return
    var box = document.createElement('div')
    box.style.display = 'none'
    box.innerHTML = html
    var found = box.getElementsByTagName('script')
    var list = []
    for (var i = 0; i < found.length; i++) list.push(found[i])
    for (var j = 0; j < list.length; j++) {
      var old = list[j]
      var s = document.createElement('script')
      for (var k = 0; k < old.attributes.length; k++) {
        s.setAttribute(old.attributes[k].name, old.attributes[k].value)
      }
      s.text = old.text || old.innerHTML || ''
      document.head.appendChild(s)
      old.parentNode.removeChild(old)
    }
    if (box.childNodes.length) document.body.appendChild(box)
  }

  function injectPixels(px) {
    var items = (px && px.items) || []
    targets = []
    fbReady = !!window.fbq
    ttReady = !!window.ttq

    // 推广链接绑定像素（?px=）：独占，只打匹配的那一条，忽略域名与其余像素
    // 纯归因渠道（如 X / Reddit，没有像素）匹配不到时回落到域名规则，避免整站像素被关掉
    if (pxOverride) {
      var matchedPx = items.filter(function (it) {
        if (!it) return false
        return String(it.id || '') === pxOverride ||
               String(it.pixel || '').trim() === pxOverride
      })
      if (matchedPx.length) {
        items = matchedPx
      } else {
        pxOverride = ''
      }
    }

    // 同一像素被多条配置重复挂载时（多域名/重复录入）只上报一次，
    // 否则同一个事件会按配置条数重复计数
    var seen = {}
    for (var i = 0; i < items.length; i++) {
      var it = items[i] || {}
      if (!pxOverride && !domainMatched(it.domains)) continue

      var platform = String(it.platform || 'other')
      var pixel = String(it.pixel || '').trim()
      var code = String(it.code || '').trim()

      var dk = pixel ? (platform + '|' + pixel) : ''
      if (dk && seen[dk] != null) {
        var prev = targets[seen[dk]]
        var addEvts = (it.events && it.events.length) ? it.events : ALL_EVENTS
        for (var e = 0; e < addEvts.length; e++) {
          if (prev.events.indexOf(addEvts[e]) < 0) prev.events.push(addEvts[e])
        }
        continue
      }

      // 单条像素出问题不能影响其它像素（脚本被拦截、ID 非法等）
      try {
        if (platform === 'facebook' && pixel) {
          ensureFb()
          window.fbq('init', pixel)
        } else if (platform === 'tiktok' && pixel) {
          ensureTt()
          window.ttq.load(pixel)
        } else if (platform === 'google' && pixel) {
          if (pixel.toUpperCase().indexOf('GTM-') === 0) {
            loadGtm(pixel)
          } else {
            ensureGtag(pixel)
            window.gtag('config', pixel)
          }
        } else if (platform === 'x' && pixel) {
          ensureX()
          // 等 uwt.js 加载完成再 config，重复 config 会让同一事件发两遍
          xInited[pixel] = 1
        }
        if (code) injectCode(code)
      } catch (e) { /* 该条像素失败，继续处理下一条 */ }

      targets.push({
        platform: platform,
        events: (it.events && it.events.length) ? it.events.slice() : ALL_EVENTS.slice()
      })
      if (dk) seen[dk] = targets.length - 1
    }

    if (fbReady) { try { window.fbq('track', 'PageView') } catch (e) {} }
    if (ttReady) { try { window.ttq.page() } catch (e) {} }
  }

  /* ---------------- 转化事件 ---------------- */

  function eventEnabled(name) {
    var ev = (cfg && cfg.pixels && cfg.pixels.events) || {}
    if (name === 'register') return ev.register !== false
    if (name === 'recharge') return ev.recharge !== false
    if (name === 'subscribe') return ev.subscribe !== false
    return true
  }

  /**
   * 上报转化事件：像素没就绪时先入队，就绪后自动补发
   */
  function track(name, params, eventId) {
    if (!name) return
    if (!pixelsReady) {
      if (pendingEvents.length < 20) pendingEvents.push([name, params, eventId])
      return
    }
    dispatchEvent(name, params, eventId)
  }

  /**
   * 实际上报：只发给「事件选择里勾了这个事件」的像素
   * 浏览器端不再带 test_event_code：像素上的测试码只给后台「测试回传」用，
   * 业务事件一旦带上测试码，Facebook 会按测试流量收下，广告户转化永远不激活。
   */
  function dispatchEvent(name, params, eventId) {
    if (!eventEnabled(name)) return
    var p = params || {}
    var payload = {}
    if (p.value != null && isFinite(Number(p.value))) {
      payload.value = Number(p.value)
      payload.currency = p.currency || 'USD'
    }
    var eid = eventId ? String(eventId) : ''
    for (var i = 0; i < targets.length; i++) {
      var t = targets[i]
      if (t.events.indexOf(name) < 0) continue
      var map = PLATFORM_EVENTS[t.platform]
      if (!map || !map[name]) continue
      var evt = map[name]
      // eventID 与服务端 CAPI 回传用同一个值，FB 会自动去重，不会重复计数
      var fbOpt = {}
      if (eid) fbOpt.eventID = eid
      var ttOpt = {}
      if (eid) ttOpt.event_id = eid
      try {
        if (t.platform === 'facebook' && window.fbq) window.fbq('track', evt, payload, eid ? fbOpt : undefined)
        else if (t.platform === 'tiktok' && window.ttq) window.ttq.track(evt, payload, eid ? ttOpt : undefined)
        else if (t.platform === 'google' && window.gtag) window.gtag('event', evt, payload)
        else if (t.platform === 'x') queueX(evt, payload, eid)
      } catch (e) {}
    }
  }

  /** 生成一个去重 ID（与服务端 CAPI 的 event_id 对应） */
  function newEventId() {
    try {
      if (window.crypto && window.crypto.randomUUID) return window.crypto.randomUUID()
    } catch (e) { /* 忽略 */ }
    return 'ev' + Date.now().toString(36) + Math.random().toString(36).slice(2, 10)
  }

  window.SugusTrack = {
    event: track,
    newId: newEventId,
    config: function () { return cfg },
    pixels: function () { return targets }
  }

  /* ---------------- 客服 ---------------- */

  var CS_ICON = {
    telegram: '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.7" stroke-linecap="round" stroke-linejoin="round"><path d="M21.5 3.5 2.8 10.9c-.9.4-.9 1.6.1 1.9l4.3 1.3 1.6 4.8c.3.9 1.5 1 2 .2l2.2-3 4.3 3.2c.7.5 1.7.1 1.9-.8l3-12.6c.2-.9-.7-1.6-1.5-1.4Z"/><path d="m7.2 14.1 10.4-7.4-7.9 8.4"/></svg>',
    whatsapp: '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.7" stroke-linecap="round" stroke-linejoin="round"><path d="M20.5 11.6a8.5 8.5 0 0 1-12.6 7.5L3.5 20.5l1.4-4.4A8.5 8.5 0 1 1 20.5 11.6Z"/><path d="M9 8.6c.3-.6 1-.5 1.2 0l.6 1.4c.1.3 0 .6-.2.8l-.5.4c.5 1.1 1.4 2 2.5 2.5l.4-.5c.2-.2.5-.3.8-.2l1.4.6c.5.2.6.9 0 1.2-1 .6-2.3.5-3.4-.2a7 7 0 0 1-2.9-2.9c-.6-1.1-.7-2.4.1-3.1Z"/></svg>',
    line: '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.7" stroke-linecap="round" stroke-linejoin="round"><path d="M21 10.6c0 4.4-4 8-9 8-1 0-2-.1-2.9-.4L4 20.5l1.3-3.5A7.6 7.6 0 0 1 3 10.6c0-4.4 4-8 9-8s9 3.6 9 8Z"/><path d="M8 9v4M8 9l3 3.6V9"/></svg>',
    messenger: '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.7" stroke-linecap="round" stroke-linejoin="round"><path d="M12 3c4.9 0 8.8 3.4 8.8 7.7 0 4.2-3.9 7.6-8.8 7.6-1 0-2-.1-2.9-.4L5 20v-3.4A7.4 7.4 0 0 1 3.2 10.7C3.2 6.4 7.1 3 12 3Z"/><path d="m8.6 12.4 3-3.6 3 3.6"/></svg>',
    email: '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.7" stroke-linecap="round" stroke-linejoin="round"><rect x="2.5" y="4.5" width="19" height="15" rx="3"/><path d="m2.8 7.2 9.2 6 9.2-6"/></svg>',
    link: '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.7" stroke-linecap="round" stroke-linejoin="round"><path d="M10.5 13.5a4 4 0 0 0 5.7 0l2.6-2.6a4 4 0 0 0-5.7-5.7l-1 1"/><path d="M13.5 10.5a4 4 0 0 0-5.7 0l-2.6 2.6a4 4 0 1 0 5.7 5.7l1-1"/></svg>',
    embed: '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.7" stroke-linecap="round" stroke-linejoin="round"><path d="M21 11.5c0 4-4 7.2-9 7.2-1 0-2-.1-2.9-.4L4.5 20v-3.2A7 7 0 0 1 3 11.5c0-4 4-7.2 9-7.2s9 3.2 9 7.2Z"/><path d="M8.5 11.5h.01M12 11.5h.01M15.5 11.5h.01"/></svg>'
  }
  var CS_TYPE_LABEL = {
    telegram: 'Telegram', whatsapp: 'WhatsApp', line: 'LINE',
    messenger: 'Messenger', email: 'Email', link: 'Support', embed: 'Live chat'
  }

  var CSS = [
    '.fy-cs-fab{position:fixed;right:20px;bottom:24px;z-index:125;width:56px;height:56px;border:none;border-radius:50%;padding:0;cursor:pointer;background:linear-gradient(268deg,#fc768a,#e65073);box-shadow:0 10px 26px rgba(231,82,117,.42);display:flex;align-items:center;justify-content:center;transition:transform .18s,box-shadow .18s}',
    '.fy-cs-fab:hover{transform:translateY(-2px);box-shadow:0 14px 30px rgba(231,82,117,.55)}',
    '.fy-cs-fab img{width:100%;height:100%;border-radius:50%;object-fit:cover}',
    '.fy-cs-fab svg{width:26px;height:26px;color:#fff}',
    '.fy-cs-fab .fy-cs-dot{position:absolute;top:6px;right:6px;width:10px;height:10px;border-radius:50%;background:#28c76f;border:2px solid #e65073}',
    '.fy-cs-tip{position:fixed;right:86px;bottom:38px;z-index:125;padding:7px 12px;border-radius:10px;background:#18181b;border:1px solid #2f2f34;color:#fff;font-size:12.5px;font-weight:600;white-space:nowrap;opacity:0;pointer-events:none;transform:translateX(6px);transition:opacity .18s,transform .18s}',
    '.fy-cs-fab:hover + .fy-cs-tip{opacity:1;transform:translateX(0)}',
    /* 手机端底栏改为悬浮胶囊后，客服球抬到底栏上方，避免压住最右侧的导航格 */
    '@media (max-width:1023px){.fy-cs-fab{bottom:calc(92px + env(safe-area-inset-bottom,0px))}.fy-cs-tip{bottom:calc(106px + env(safe-area-inset-bottom,0px))}}',
    '.fy-cs-mask{position:fixed;inset:0;z-index:128;background:rgba(0,0,0,.66);-webkit-backdrop-filter:blur(3px);backdrop-filter:blur(3px)}',
    '.fy-cs-panel{position:fixed;z-index:129;left:50%;top:50%;transform:translate(-50%,-50%);width:calc(100vw - 32px);max-width:392px;max-height:calc(100vh - 60px);overflow:hidden;border-radius:18px;border:1px solid #2f2f34;background:#0f0f11;box-shadow:0 26px 64px rgba(0,0,0,.62);font-family:Poppins,-apple-system,BlinkMacSystemFont,"Segoe UI","PingFang SC","Microsoft YaHei",sans-serif;display:flex;flex-direction:column}',
    '.fy-cs-head{position:relative;padding:20px 20px 14px;background:linear-gradient(160deg,rgba(231,82,117,.16),rgba(15,15,17,0) 72%)}',
    '.fy-cs-headrow{display:flex;align-items:center;gap:12px}',
    '.fy-cs-avatar{width:46px;height:46px;border-radius:50%;object-fit:cover;flex:0 0 auto;background:#1c1c20;display:flex;align-items:center;justify-content:center}',
    '.fy-cs-avatar svg{width:24px;height:24px;color:#E75275}',
    '.fy-cs-title{font-size:16px;font-weight:800;color:#fff;line-height:1.3}',
    '.fy-cs-sub{font-size:12.5px;color:#a4a4a4;line-height:1.5;margin-top:2px}',
    '.fy-cs-x{position:absolute;top:12px;right:12px;width:32px;height:32px;border:none;border-radius:50%;background:rgba(255,255,255,.06);color:#fff;cursor:pointer;display:flex;align-items:center;justify-content:center;padding:6px}',
    '.fy-cs-x svg{width:18px;height:18px}',
    '.fy-cs-list{padding:4px 12px 14px;overflow-y:auto}',
    '.fy-cs-item{display:flex;align-items:center;gap:12px;width:100%;padding:12px 12px;border-radius:12px;border:1px solid #232327;background:#16161a;color:#fff;text-decoration:none;cursor:pointer;margin-top:8px;transition:border-color .16s,background .16s}',
    '.fy-cs-item:hover{border-color:rgba(231,82,117,.5);background:#1b1b20}',
    '.fy-cs-ic{width:34px;height:34px;border-radius:10px;background:rgba(231,82,117,.13);display:flex;align-items:center;justify-content:center;flex:0 0 auto}',
    '.fy-cs-ic svg{width:19px;height:19px;color:#f97187}',
    '.fy-cs-ic img{width:20px;height:20px;object-fit:contain}',
    '.fy-cs-name{font-size:14px;font-weight:600;flex:1;min-width:0;overflow:hidden;text-overflow:ellipsis;white-space:nowrap}',
    '.fy-cs-type{font-size:11px;color:#7d7d86;flex:0 0 auto}',
    '.fy-cs-arrow{color:#6b6b73;font-size:14px;flex:0 0 auto}',
    '.fy-cs-empty{padding:18px 4px;color:#8a8a92;font-size:13px;text-align:center}',
    '.fy-cs-frame{flex:1;min-height:min(70vh,560px);background:#fff}',
    '.fy-cs-frame iframe{width:100%;height:100%;border:0;display:block}',
    '.fy-cs-back{display:inline-flex;align-items:center;gap:6px;margin:10px 14px 12px;padding:7px 12px;border-radius:9px;border:1px solid #2f2f34;background:#16161a;color:#cfcfd6;font-size:12.5px;cursor:pointer}',
    '@media (max-width:1023px){.fy-cs-fab{right:16px;bottom:86px}}',
    '@media (max-height:640px){.fy-cs-panel{top:auto;bottom:0;transform:translateX(-50%);border-radius:18px 18px 0 0;max-height:88vh}}'
  ].join('')

  var csState = { items: [], panel: null }

  function initCs(cs) {
    if (!cs || cs.enabled === false) return
    csState.items = Array.isArray(cs.items) ? cs.items : []
    if (!csState.items.length) return // 没配渠道就当没启用，不打扰用户

    style()

    /* 部分页面不显示悬浮客服球（会遮住页面内容）：
       createCharacter（AI Girlfriend 创建向导）底部是选项卡片/CTA，
       右下角客服球会盖住操作区（2026-11-13 报障）。
       这些页面点 [data-contact-us] 仍能打开客服弹窗，只是没有常驻悬浮球。 */
    var HIDE_FAB_PAGES = [/\/createCharacter\.html$/i]
    var hideFab = false
    for (var i = 0; i < HIDE_FAB_PAGES.length; i++) {
      if (HIDE_FAB_PAGES[i].test(location.pathname || '')) { hideFab = true; break }
    }
    if (cs.float !== false && !hideFab) fab(cs)
    intercept()
  }

  function style() {
    if (document.getElementById('fyCsStyle')) return
    var s = document.createElement('style')
    s.id = 'fyCsStyle'
    s.textContent = CSS
    document.head.appendChild(s)
  }

  function avatarHtml(logo) {
    if (logo) return '<img src="' + esc(logo) + '" alt="">'
    return CS_ICON.embed
  }

  function fab(cs) {
    var btn = document.createElement('button')
    btn.type = 'button'
    btn.id = 'fyCsFab'
    btn.className = 'fy-cs-fab'
    btn.setAttribute('aria-label', cs.title || 'Contact us')
    btn.innerHTML = avatarHtml(cs.logo) + '<span class="fy-cs-dot"></span>'
    btn.addEventListener('click', function () { open(cs) })
    document.body.appendChild(btn)

    var hint = (cs.hint || '').trim()
    if (hint) {
      var tip = document.createElement('div')
      tip.className = 'fy-cs-tip'
      tip.textContent = hint
      document.body.appendChild(tip)
    }
  }

  /* 页面里原有的 Contact Us 入口（侧边栏/抽屉 data-contact-us）改开客服弹窗。
     必须挂在 window 的捕获阶段：各页面自己还留着一份「打开自带 contactUsModalContainer」的
     document 捕获监听，document 上的监听按注册顺序都会执行、stopPropagation 拦不住它，
     会出现两个客服弹窗同时弹出、互相重叠。window 捕获早于 document，
     这里 stopPropagation 后页面那份监听（以及元素自身的监听）都不会再触发。 */
  function intercept() {
    window.addEventListener('click', function (e) {
      var el = e.target && e.target.closest ? e.target.closest('[data-contact-us]') : null
      if (!el) return
      e.preventDefault()
      e.stopPropagation()
      var cs = (cfg && cfg.cs) || {}
      open(cs)
    }, true)
  }

  function open(cs) {
    if (csState.panel) { return }
    style()

    var mask = document.createElement('div')
    mask.className = 'fy-cs-mask'
    mask.addEventListener('click', close)

    var panel = document.createElement('div')
    panel.className = 'fy-cs-panel'
    panel.setAttribute('role', 'dialog')
    panel.innerHTML =
      '<div class="fy-cs-head">' +
        '<button type="button" class="fy-cs-x" aria-label="Close">' +
          '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round"><path d="M6 6l12 12M18 6 6 18"/></svg>' +
        '</button>' +
        '<div class="fy-cs-headrow">' +
          '<div class="fy-cs-avatar">' + avatarHtml(cs.logo) + '</div>' +
          '<div><div class="fy-cs-title">' + esc(cs.title || 'Contact us') + '</div>' +
          '<div class="fy-cs-sub">' + esc(cs.subtitle || '') + '</div></div>' +
        '</div>' +
      '</div>' +
      '<div class="fy-cs-list">' + listHtml() + '</div>'

    panel.querySelector('.fy-cs-x').addEventListener('click', close)
    panel.querySelector('.fy-cs-list').addEventListener('click', function (e) {
      var item = e.target.closest ? e.target.closest('.fy-cs-item') : null
      if (!item) return
      e.preventDefault()
      hit(Number(item.getAttribute('data-id')) || 0)
      var url = item.getAttribute('data-url') || ''
      var type = item.getAttribute('data-type') || 'link'
      if (type === 'embed') { showFrame(panel, url); return }
      if (type === 'email') { location.href = 'mailto:' + url.replace(/^mailto:/i, ''); close(); return }
      window.open(url, '_blank', 'noopener')
      close()
    })

    document.body.appendChild(mask)
    document.body.appendChild(panel)
    csState.panel = { mask: mask, panel: panel }
    document.addEventListener('keydown', onKey)
  }

  function listHtml() {
    if (!csState.items.length) return '<div class="fy-cs-empty">No channel configured yet.</div>'
    return csState.items.map(function (it) {
      var type = it.type || 'link'
      var icon = it.icon
        ? '<img src="' + esc(it.icon) + '" alt="">'
        : (CS_ICON[type] || CS_ICON.link)
      return '<a class="fy-cs-item" href="' + esc(it.url || '#') + '" data-id="' + (it.id || 0) + '"' +
        ' data-url="' + esc(it.url || '') + '" data-type="' + esc(type) + '" target="_blank" rel="noopener">' +
          '<span class="fy-cs-ic">' + icon + '</span>' +
          '<span class="fy-cs-name">' + esc(it.name || CS_TYPE_LABEL[type] || 'Support') + '</span>' +
          '<span class="fy-cs-type">' + esc(CS_TYPE_LABEL[type] || '') + '</span>' +
          '<span class="fy-cs-arrow">&rsaquo;</span>' +
        '</a>'
    }).join('')
  }

  /* 嵌入型客服（tawk.to 等）：在弹窗里用 iframe 打开 */
  function showFrame(panel, url) {
    if (!url) return
    panel.innerHTML =
      '<button type="button" class="fy-cs-x" aria-label="Close">' +
        '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round"><path d="M6 6l12 12M18 6 6 18"/></svg>' +
      '</button>' +
      '<button type="button" class="fy-cs-back">&lsaquo; Back</button>' +
      '<div class="fy-cs-frame"><iframe src="' + esc(url) + '" allow="microphone; camera; clipboard-write"></iframe></div>'
    panel.querySelector('.fy-cs-back').addEventListener('click', close)
    panel.querySelector('.fy-cs-x').addEventListener('click', close)
  }

  function hit(id) {
    if (!id) return
    try {
      fetch(CLICK_URL, {
        method: 'POST',
        headers: { 'Content-Type': 'application/json' },
        body: JSON.stringify({ id: id }),
        keepalive: true
      }).catch(function () {})
    } catch (e) { /* 统计失败无所谓 */ }
  }

  function onKey(e) { if (e.key === 'Escape') close() }

  function close() {
    if (!csState.panel) return
    csState.panel.mask.remove()
    csState.panel.panel.remove()
    csState.panel = null
    document.removeEventListener('keydown', onKey)
  }

  function esc(s) {
    return String(s == null ? '' : s).replace(/[&<>"']/g, function (c) {
      return { '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]
    })
  }

  /* ---------------- 行为埋点（自有库 lp_track_event） ----------------
   * PV / 停留时长 / 自定义事件（充值按钮点击等）→ POST /api/v1/track/collect
   * vid = 浏览器维度（localStorage），sid = 标签页维度（sessionStorage）
   * 全部失败静默，绝不阻塞页面。
   */
  var TK_KEY_VID = 'sugus_vid'
  var TK_KEY_SID = 'sugus_sid'
  var TK_SID_MEM = ''

  function tkGet(store, key) {
    try { return store.getItem(key) || '' } catch (e) { return '' }
  }
  function tkSet(store, key, val) {
    try { store.setItem(key, val) } catch (e) {}
  }
  function tkRand(prefix) {
    var s = ''
    try {
      if (window.crypto && window.crypto.randomUUID) s = window.crypto.randomUUID()
    } catch (e) {}
    if (!s) s = Date.now().toString(36) + Math.random().toString(36).slice(2, 10)
    return prefix + s
  }

  function tkVid() {
    var v = tkGet(window.localStorage, TK_KEY_VID)
    if (!v) { v = tkRand('v_'); tkSet(window.localStorage, TK_KEY_VID, v) }
    return v
  }

  function tkSid() {
    if (TK_SID_MEM) return TK_SID_MEM
    var s = tkGet(window.sessionStorage, TK_KEY_SID)
    if (!s) { s = tkRand('s_'); tkSet(window.sessionStorage, TK_KEY_SID, s) }
    TK_SID_MEM = s
    return s
  }

  function tkUserId() {
    try {
      var raw = tkGet(window.localStorage, 'live_user_info')
      if (!raw) return 0
      var o = JSON.parse(raw)
      return parseInt(o && o.id, 10) || 0
    } catch (e) { return 0 }
  }

  var tkQueue = []
  var tkTimer = null
  var tkEnterAt = Date.now()
  var tkEnterPage = location.pathname + location.search
  var tkLastPage = tkEnterPage

  function tkBase() {
    return { vid: tkVid(), sid: tkSid(), user_id: tkUserId(), domain: location.hostname }
  }

  function tkSend(events, useBeacon) {
    if (!events || !events.length) return
    var body = JSON.stringify({ events: events, vid: tkVid(), sid: tkSid(), domain: location.hostname })
    var url = '/api/v1/track/collect'
    try {
      if (useBeacon && navigator.sendBeacon) {
        navigator.sendBeacon(url, new Blob([body], { type: 'text/plain;charset=UTF-8' }))
        return
      }
    } catch (e) {}
    try {
      fetch(url, { method: 'POST', headers: { 'Content-Type': 'application/json' }, body: body, keepalive: true, credentials: 'same-origin' }).catch(function () {})
    } catch (e) {}
  }

  function tkFlush() {
    if (tkTimer) { clearTimeout(tkTimer); tkTimer = null }
    if (!tkQueue.length) return
    var batch = tkQueue.splice(0, 20)
    tkSend(batch, false)
  }

  function tkPush(ev) {
    tkQueue.push(ev)
    if (tkQueue.length >= 10) { tkFlush(); return }
    if (!tkTimer) tkTimer = setTimeout(tkFlush, 2500)
  }

  var tkLastPv = ''
  var tkLastPvAt = 0

  function tkPageview() {
    var pageKey = location.pathname + location.search
    var now = Date.now()
    // 同一页面 1.5 秒内不重复上报（初始化 + turbo:load 会各触发一次）
    if (pageKey === tkLastPv && now - tkLastPvAt < 1500) return
    tkLastPv = pageKey
    tkLastPvAt = now
    var b = tkBase()
    tkPush({
      type: 'pv', vid: b.vid, sid: b.sid, user_id: b.user_id, domain: b.domain,
      page: location.pathname + location.search, title: (document.title || '').slice(0, 120),
      props: JSON.stringify({ ref: document.referrer || '' })
    })
  }

  function tkLeave() {
    var secs = Math.max(0, Math.round((Date.now() - tkEnterAt) / 1000))
    if (secs < 1) return
    var b = tkBase()
    var ev = {
      type: 'leave', vid: b.vid, sid: b.sid, user_id: b.user_id, domain: b.domain,
      page: tkEnterPage, title: (document.title || '').slice(0, 120), duration: secs
    }
    // 离开页面优先 beacon，避免请求被取消
    tkSend([ev], true)
  }

  /** 对外：记录自定义事件，例如 SugusTrackEvt('pay_click', {amount: 25}) */
  function tkEvent(name, props) {
    if (!name) return
    var b = tkBase()
    tkPush({
      type: 'event', event: String(name).slice(0, 64),
      vid: b.vid, sid: b.sid, user_id: b.user_id, domain: b.domain,
      page: location.pathname + location.search, title: (document.title || '').slice(0, 120),
      props: props ? JSON.stringify(props).slice(0, 1900) : ''
    })
  }

  window.SugusTrackEvt = tkEvent

  // SPA/Turbo 切换页面时重置停留计时并补一条 PV
  document.addEventListener('turbo:load', function () {
    var now = location.pathname + location.search
    if (now !== tkLastPage) { tkLastPage = now; tkEnterPage = now }
    tkEnterAt = Date.now()
    tkPageview()
  })
  window.addEventListener('pagehide', tkLeave)
  document.addEventListener('visibilitychange', function () {
    if (document.visibilityState === 'hidden') tkFlush()
  })

  tkPageview()

  start()
})()

  /* ---------- 「已添加到桌面」上报（登录用户、每天最多一次） ----------
     standalone：用户从主屏图标以独立窗口打开（iOS/Android 都成立，最可靠的落地信号）
     installed ：浏览器 appinstalled 事件（需站点具备可安装条件） */
  ;(function () {
    try {
      var KEY = 'fy.pwa.report'
      var token = ''
      try { token = localStorage.getItem('live_access_token') || '' } catch (e) {}
      if (!token) return
      var day = new Date().toISOString().slice(0, 10)
      try { if (localStorage.getItem(KEY) === day) return } catch (e) {}

      var sent = false
      function report(mode) {
        if (sent) return
        sent = true
        try {
          fetch('/api/v1/site/pwaInstall', {
            method: 'POST',
            headers: { 'Content-Type': 'application/json', 'Authorization': 'Bearer ' + token },
            body: JSON.stringify({ mode: mode }),
            credentials: 'include',
            keepalive: true
          }).then(function (r) { return r.json() }).then(function (j) {
            if (j && j.code === '00000' && j.data && j.data.ok) {
              try { localStorage.setItem(KEY, day) } catch (e) {}
            }
          }).catch(function () {})
        } catch (e) {}
      }

      var standalone = false
      try {
        standalone = !!(window.matchMedia && window.matchMedia('(display-mode: standalone)').matches)
      } catch (e) {}
      if (!standalone && window.navigator && window.navigator.standalone === true) standalone = true
      if (standalone) report('standalone')
      window.addEventListener('appinstalled', function () { report('installed') })
    } catch (e) {}
  })()
