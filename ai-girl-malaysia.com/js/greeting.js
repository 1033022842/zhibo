/* 角色主动来消息：进入站点后由后台挑一位角色，延迟弹出招呼卡片。
   交互：Reply / 点卡片 → entered + clicked 并跳转；Maybe later / × → dismissed；
   12 秒无交互自动收成 58px 角标，点角标重新展开。
   主路径：/ws/ 服务端推送（site_guest 认证 + greeting_watch，25s 心跳）；
   3 秒无 auth_ok / error / close → 关闭 WS 并降级 GET /api/live/greeting，
   整体最多重连 3 次（退避 1s/2s/4s），其后彻底放弃 WS。
   未读角标：localStorage sugus.greet.pending 存 24h，刷新 / 重开浏览器仍在。
   接口：GET /api/live/greeting → {code,data}；POST /api/live/greetingEvent {role_key,event,variant} */
(function () {
  'use strict'
  if (window.__sugusGreeting) return
  window.__sugusGreeting = true

  var SESSION_KEY = 'sugus.greet.session'
  var MUTE_KEY = 'sugus.greet.mute_until'
  var COUNT_KEY = 'sugus.greet.dismiss_count'
  var PENDING_KEY = 'sugus.greet.pending'
  var GUEST_KEY = 'sugus.guest_id'
  var MUTE_MS = 7 * 24 * 60 * 60 * 1000
  var PENDING_TTL = 24 * 60 * 60 * 1000
  var COLLAPSE_MS = 12000
  var WS_AUTH_MS = 3000
  var WS_HB_MS = 25000
  var WS_MAX_TRIES = 3
  var API = '/api/live/greeting'
  var API_EVENT = '/api/live/greetingEvent'
  var WS_PATH = '/ws/'

  var CSS = [
    '.sg-greet{position:fixed;right:24px;bottom:24px;z-index:130;box-sizing:border-box;width:342px;padding:14px;border:1px solid #33262e;border-radius:18px;background:linear-gradient(180deg,#171320 0%,#0d0a0f 100%);box-shadow:0 18px 46px rgba(0,0,0,.55);font-family:Poppins,-apple-system,BlinkMacSystemFont,"Segoe UI","PingFang SC","Microsoft YaHei",sans-serif;opacity:0;transform:translateY(10px);transition:opacity .26s ease,transform .26s ease;pointer-events:none}',
    '.sg-greet.sg-in{opacity:1;transform:translateY(0);pointer-events:auto}',
    '.sg-greet.sg-out{opacity:0;transform:translateY(6px);pointer-events:none}',
    '.sg-row{display:flex;align-items:flex-start;gap:12px}',
    '.sg-av{position:relative;flex:0 0 auto;width:44px;height:44px}',
    '.sg-av img{display:block;width:44px;height:44px;border-radius:50%;object-fit:cover;object-position:center 18%;background:#241a24}',
    '.sg-av-fb{display:none;width:44px;height:44px;border-radius:50%;background:#2b1f2a;color:#cfc7d6;font-size:16px;font-weight:700;line-height:44px;text-align:center;text-transform:uppercase}',
    '.sg-av.sg-err img{display:none}',
    '.sg-av.sg-err .sg-av-fb{display:block}',
    '.sg-dot{position:absolute;z-index:1;right:-1px;bottom:-1px;box-sizing:border-box;width:11px;height:11px;border:2px solid #171320;border-radius:50%;background:#3ddc84}',
    '.sg-main{flex:1 1 auto;min-width:0;padding-right:14px}',
    '.sg-head{display:flex;align-items:baseline;gap:6px;min-width:0}',
    '.sg-name{overflow:hidden;font-size:13.5px;font-weight:700;line-height:18px;color:#fff;white-space:nowrap;text-overflow:ellipsis}',
    '.sg-time{flex:0 0 auto;font-size:10.5px;line-height:14px;color:#8d8496}',
    '.sg-text{display:-webkit-box;overflow:hidden;margin:3px 0 0;font-size:12.5px;line-height:18px;color:#cfc7d6;-webkit-box-orient:vertical;-webkit-line-clamp:2}',
    '.sg-actions{display:flex;align-items:center;gap:14px;margin-top:10px}',
    '.sg-reply{height:32px;padding:0 15px;border:0;border-radius:10px;background:linear-gradient(268deg,#fc768a,#e65073);box-shadow:0 6px 16px rgba(231,82,117,.30);color:#fff;font-family:inherit;font-size:12.5px;font-weight:700;line-height:32px;cursor:pointer}',
    '.sg-later{padding:0;border:0;background:none;color:#8d8496;font-family:inherit;font-size:12px;line-height:18px;cursor:pointer}',
    '.sg-x{position:absolute;top:8px;right:8px;width:24px;height:24px;padding:0;border:0;border-radius:50%;background:transparent;color:#6f6678;font-family:inherit;font-size:16px;line-height:24px;text-align:center;cursor:pointer}',
    '.sg-grab{display:none;width:38px;height:4px;margin:0 auto 10px;border-radius:2px;background:#3a2e38}',
    '.sg-badge{position:fixed;right:24px;bottom:24px;z-index:130;width:58px;height:58px;padding:0;border:1px solid #3a2b34;border-radius:50%;background:#0d0a0f;box-shadow:0 14px 34px rgba(0,0,0,.55);cursor:pointer;opacity:0;transform:scale(.9);transition:opacity .22s ease,transform .22s ease}',
    '.sg-badge.sg-in{opacity:1;transform:scale(1)}',
    '.sg-badge img{position:absolute;inset:0;display:block;width:100%;height:100%;border-radius:50%;object-fit:cover;object-position:center 18%}',
    '.sg-badge .sg-av-fb{position:absolute;inset:0;display:none;width:100%;height:100%;border-radius:50%;background:#2b1f2a;color:#cfc7d6;font-size:19px;font-weight:700;line-height:56px;text-align:center;text-transform:uppercase}',
    '.sg-badge.sg-err img{display:none}',
    '.sg-badge.sg-err .sg-av-fb{display:block}',
    '.sg-num{position:absolute;z-index:2;top:-4px;right:-4px;box-sizing:border-box;min-width:18px;height:18px;padding:0 5px;border:2px solid #0d0a0f;border-radius:9px;background:#e65073;color:#fff;font-family:inherit;font-size:11px;font-weight:700;line-height:14px;text-align:center}',
    '.sg-tip{position:absolute;z-index:3;right:calc(100% + 12px);top:50%;overflow:hidden;max-width:200px;padding:8px 10px;border:1px solid #33262e;border-radius:10px;background:#171320;box-shadow:0 10px 24px rgba(0,0,0,.45);color:#b9b0c2;font-size:11.5px;line-height:15px;white-space:nowrap;text-overflow:ellipsis;transform:translateY(-50%)}',
    '@media (max-width:768px){.sg-greet{left:10px;right:10px;bottom:10px;width:auto;padding:10px 14px 14px}.sg-grab{display:block}.sg-text{-webkit-line-clamp:3}.sg-badge{right:10px;bottom:10px}}',
    /* 右下角有客服气泡（#fyCsFab, z125）的站点：整体让开，别压住也別被压住 */
    'html.sg-has-fab .sg-greet{right:100px}html.sg-has-fab .sg-badge{right:100px}',
    '@media (max-width:768px){html.sg-has-fab .sg-greet{right:10px;bottom:92px}html.sg-has-fab .sg-badge{right:10px;bottom:92px}}',
    '@media (prefers-reduced-motion:reduce){.sg-greet,.sg-badge{transform:none;transition:opacity .18s ease}.sg-greet.sg-in,.sg-badge.sg-in,.sg-greet.sg-out{transform:none}}'
  ].join('')

  var card = null
  var badge = null
  var payload = null
  var timer = null
  var collapseTimer = null
  var started = false
  var shown = false
  var collapsed = false
  var dismissed = false
  var navigating = false

  var ws = null
  var wsTries = 0
  var wsGaveUp = false
  var wsFellBack = false
  var wsAuthTimer = null
  var wsHbTimer = null

  function readL(k) { try { return localStorage.getItem(k) } catch (e) { return null } }
  function writeL(k, v) { try { localStorage.setItem(k, v) } catch (e) { /* 隐私模式忽略 */ } }
  function removeL(k) { try { localStorage.removeItem(k) } catch (e) { /* 忽略 */ } }
  function readS(k) { try { return sessionStorage.getItem(k) } catch (e) { return null } }
  function writeS(k, v) { try { sessionStorage.setItem(k, v) } catch (e) { /* 忽略 */ } }

  function reduced() {
    try { return !!(window.matchMedia && window.matchMedia('(prefers-reduced-motion: reduce)').matches) } catch (e) { return false }
  }

  function isChatPage() {
    try { return /Chat\.html$/i.test(location.pathname) } catch (e) { return false }
  }

  /** 关闭满 2 次 → 静音 7 天（计数归零） */
  function muted() {
    var until = parseInt(readL(MUTE_KEY), 10)
    return isFinite(until) && until > Date.now()
  }

  /** 任一条命中：不请求、不展示 */
  function skipped() {
    if (isChatPage()) return true
    if (muted()) return true
    var s = readS(SESSION_KEY)
    if (s !== null && s !== '') return true
    return false
  }

  /* ---------------- 未读角标（跨刷新保留） ---------------- */

  function clearPending() {
    removeL(PENDING_KEY)
  }

  function savePending(data) {
    if (!data || !data.role_key) return
    var rec = {
      role_key: data.role_key,
      name: data.name || '',
      text: data.text || '',
      href: data.href || '',
      cover: data.cover || '',
      variant: data.variant ? String(data.variant) : '',
      ts: Date.now()
    }
    writeL(PENDING_KEY, JSON.stringify(rec))
  }

  /** 只有 24h 内的 pending 才算数，过期就地清掉 */
  function readPending() {
    var raw = readL(PENDING_KEY)
    if (!raw) return null
    var o = null
    try { o = JSON.parse(raw) } catch (e) { o = null }
    if (!o || typeof o !== 'object' || !o.role_key) { clearPending(); return null }
    var ts = parseInt(o.ts, 10)
    if (!isFinite(ts) || ts <= 0) { clearPending(); return null }
    if (Date.now() - ts >= PENDING_TTL) { clearPending(); return null }
    return o
  }

  /* ---------------- DOM ---------------- */

  /** 营销弹窗在场时不叠层：等它关掉再弹，不直接放弃 */
  function promoOpen() {
    return !!document.querySelector('.c-promo.open')
  }

  function whenPromoClosed(fn) {
    var tries = 0
    var t = setInterval(function () {
      tries += 1
      if (!promoOpen()) {
        clearInterval(t)
        fn()
      } else if (tries > 75) {
        clearInterval(t)
      }
    }, 800)
  }

  function injectCss() {
    if (document.getElementById('sugusGreetCss')) return
    var st = document.createElement('style')
    st.id = 'sugusGreetCss'
    st.textContent = CSS
    ;(document.head || document.documentElement).appendChild(st)
  }

  function el(tag, cls) {
    var n = document.createElement(tag)
    if (cls) n.className = cls
    return n
  }

  /** 头像 + 首字母占位（onerror 不出破图） */
  function avatarInto(box, url, name) {
    var img = document.createElement('img')
    img.alt = ''
    img.decoding = 'async'
    img.addEventListener('error', function () { box.classList.add('sg-err') })
    if (url) img.src = url
    else box.classList.add('sg-err')
    var fb = document.createElement('span')
    fb.className = 'sg-av-fb'
    fb.setAttribute('aria-hidden', 'true')
    var ch = String(name || '?').trim().charAt(0)
    fb.textContent = ch || '?'
    box.appendChild(img)
    box.appendChild(fb)
  }

  /** 点击 / 跳转前上报，不阻塞导航；variant 原样带给后端 */
  function sendEvent(ev, roleKey, variant) {
    var key = roleKey || (payload && payload.role_key)
    if (!key) return
    var v = ''
    if (variant !== undefined && variant !== null && variant !== '') v = String(variant)
    else if (payload && payload.variant) v = String(payload.variant)
    // guest_id 必须随事件一起报：WS 主路径的服务端记录是按 guest_id 落库的，
    // 这里若只靠「IP+UA」推导，会和 WS 那条记录的 visitor 对不上，点击/进聊就统计不到。
    var o = { role_key: key, event: ev, guest_id: guestId() }
    if (v) o.variant = v
    var body = JSON.stringify(o)
    try {
      if (navigator.sendBeacon) {
        var blob = new Blob([body], { type: 'application/json' })
        if (navigator.sendBeacon(API_EVENT, blob)) return
      }
    } catch (e) { /* 降级到 fetch */ }
    try {
      fetch(API_EVENT, {
        method: 'POST',
        credentials: 'include',
        keepalive: true,
        headers: { 'Content-Type': 'application/json' },
        body: body
      }).catch(function () { /* 上报失败不打断用户 */ })
    } catch (e) { /* 忽略 */ }
  }

  function collapseMs() {
    var v = parseInt(window.__greetCollapseMs, 10)
    return (isFinite(v) && v > 0) ? v : COLLAPSE_MS
  }

  function scheduleCollapse() {
    if (!card || collapsed || dismissed) return
    clearTimeout(collapseTimer)
    collapseTimer = setTimeout(collapse, collapseMs())
  }

  /** 全 createElement 搭建，用户数据只走 textContent */
  function build(data) {
    injectCss()
    card = el('div', 'sg-greet')
    card.setAttribute('data-greet', '')
    card.setAttribute('role', 'status')
    card.setAttribute('aria-live', 'polite')

    var grab = el('span', 'sg-grab')
    grab.setAttribute('aria-hidden', 'true')
    card.appendChild(grab)

    var close = el('button', 'sg-x')
    close.type = 'button'
    close.setAttribute('data-greet-close', '')
    close.setAttribute('aria-label', 'Close')
    close.textContent = '\u00d7'
    card.appendChild(close)

    var row = el('div', 'sg-row')
    var av = el('div', 'sg-av')
    var dot = el('span', 'sg-dot')
    dot.setAttribute('aria-hidden', 'true')
    av.appendChild(dot)

    var main = el('div', 'sg-main')
    var head = el('div', 'sg-head')
    var nameEl = el('span', 'sg-name')
    nameEl.textContent = data.name || 'She'
    var timeEl = el('span', 'sg-time')
    timeEl.textContent = 'now'
    head.appendChild(nameEl)
    head.appendChild(timeEl)

    var textEl = el('p', 'sg-text')
    textEl.textContent = data.text || ''

    var actions = el('div', 'sg-actions')
    var reply = el('button', 'sg-reply')
    reply.type = 'button'
    reply.setAttribute('data-greet-reply', '')
    reply.textContent = 'Reply'
    var later = el('button', 'sg-later')
    later.type = 'button'
    later.setAttribute('data-greet-later', '')
    later.textContent = 'Maybe later'
    actions.appendChild(reply)
    actions.appendChild(later)

    main.appendChild(head)
    main.appendChild(textEl)
    main.appendChild(actions)

    row.appendChild(av)
    row.appendChild(main)
    card.appendChild(row)
    avatarInto(av, data.cover, data.name)

    card.addEventListener('click', function (e) {
      var t = e.target
      if (t && t.closest && t.closest('[data-greet-close]')) { e.preventDefault(); dismiss(); return }
      if (t && t.closest && t.closest('[data-greet-later]')) { e.preventDefault(); dismiss(); return }
      go()
    })
    ;['pointerenter', 'pointerdown', 'focusin', 'keydown'].forEach(function (ev) {
      card.addEventListener(ev, function () { scheduleCollapse() })
    })
  }

  function buildBadge(data) {
    injectCss()
    badge = el('button', 'sg-badge')
    badge.type = 'button'
    badge.setAttribute('data-greet-badge', '')
    var tipText = (data.name || 'She') + ' sent you a message'
    badge.setAttribute('aria-label', tipText)
    avatarInto(badge, data.cover, data.name)
    var num = el('span', 'sg-num')
    var unread = parseInt(data.unread, 10)
    num.textContent = String((isFinite(unread) && unread > 0) ? unread : 1)
    var tip = el('span', 'sg-tip')
    tip.textContent = tipText
    badge.appendChild(num)
    badge.appendChild(tip)
    badge.addEventListener('click', function (e) {
      e.preventDefault()
      expand()
    })
  }

  function collapse() {
    if (!card || collapsed || dismissed || !card.parentNode) return
    collapsed = true
    if (badge && badge.parentNode) badge.parentNode.removeChild(badge)
    buildBadge(payload || {})
    card.style.display = 'none'
    document.body.appendChild(badge)
    var b = badge
    window.requestAnimationFrame(function () { b.classList.add('sg-in') })
  }

  /* variant B / pending 复原：不盖大卡片，直接出角标（未读 1） */
  function showBadgeOnly(data) {
    collapsed = true
    if (badge && badge.parentNode) badge.parentNode.removeChild(badge)
    badge = null
    buildBadge(data)
    document.body.appendChild(badge)
    var b = badge
    window.requestAnimationFrame(function () { b.classList.add('sg-in') })
  }

  /* 用户主动点角标：不再自动收起，避免刚回来又被折叠 */
  function expand() {
    collapsed = false
    if (badge) {
      var b = badge
      badge = null
      b.classList.remove('sg-in')
      if (b.parentNode) b.parentNode.removeChild(b)
    }
    if (!card && payload) build(payload)
    if (!card) return
    if (!card.parentNode) document.body.appendChild(card)
    card.style.display = ''
    card.classList.add('sg-in')
    var reply = card.querySelector('[data-greet-reply]')
    if (reply && reply.focus) { try { reply.focus({ preventScroll: true }) } catch (e) { /* 忽略 */ } }
  }

  function fadeOut(node) {
    clearTimeout(collapseTimer)
    node.classList.remove('sg-in')
    node.classList.add('sg-out')
    setTimeout(function () {
      if (node.parentNode) node.parentNode.removeChild(node)
    }, reduced() ? 60 : 260)
  }

  function bumpDismiss() {
    var n = parseInt(readL(COUNT_KEY), 10)
    n = (isFinite(n) && n > 0 ? n : 0) + 1
    if (n >= 2) {
      writeL(MUTE_KEY, String(Date.now() + MUTE_MS))
      writeL(COUNT_KEY, '0')
    } else {
      writeL(COUNT_KEY, String(n))
    }
  }

  function dismiss() {
    if (dismissed) return
    dismissed = true
    sendEvent('dismissed')
    writeS(SESSION_KEY, '1')
    clearPending()
    bumpDismiss()
    if (badge) {
      var b = badge
      badge = null
      if (b.parentNode) b.parentNode.removeChild(b)
    }
    if (card) fadeOut(card)
    collapsed = false
  }

  function go() {
    if (navigating) return
    navigating = true
    var href = (payload && payload.href) ? payload.href : ('./Chat.html?id=' + ((payload && payload.role_key) || ''))
    sendEvent('clicked')
    sendEvent('entered', (payload && payload.role_key) || '', (payload && payload.variant) || '')
    clearPending()
    try { location.href = href } catch (e) { /* 忽略 */ }
  }

  function whenVisible(fn) {
    if (document.visibilityState !== 'hidden') { fn(); return }
    var onVis = function () {
      if (document.visibilityState !== 'hidden') {
        document.removeEventListener('visibilitychange', onVis)
        fn()
      }
    }
    document.addEventListener('visibilitychange', onVis)
  }

  /* ---------------- 展示 ---------------- */

  function show(data) {
    if (!data || !data.role_key) return
    if (shown || dismissed) return
    if (skipped()) return
    if (promoOpen()) {
      whenPromoClosed(function () { show(data) })
      return
    }
    shown = true
    payload = data
    writeS(SESSION_KEY, '1')
    savePending(data)
    var v = data.variant ? String(data.variant) : ''
    sendEvent('shown', data.role_key, v)
    if (v === 'B') { showBadgeOnly(data); return }
    build(data)
    document.body.appendChild(card)
    var c = card
    window.requestAnimationFrame(function () { c.classList.add('sg-in') })
    scheduleCollapse()
  }

  /* ---------------- HTTP 拉取（降级路径） ---------------- */

  function requestGreeting() {
    if (timer) { clearTimeout(timer); timer = null }
    var req
    try {
      req = fetch(API, {
        credentials: 'include',
        cache: 'no-store',
        headers: { Accept: 'application/json', 'X-Guest-Id': guestId() }
      })
    } catch (e) { return }
    if (!req || !req.then) return
    req.then(function (res) {
      if (!res || res.status !== 200) return null
      return res.json().then(function (json) { return json }, function () { return null })
    }).then(function (res) {
      if (!res || res.code !== '00000' || !res.data) return
      var data = res.data
      var delay = parseInt(data.delay, 10)
      if (!isFinite(delay) || delay < 0) delay = 5
      delay = Math.min(30, delay)
      clearTimeout(timer)
      timer = setTimeout(function () {
        whenVisible(function () { show(data) })
      }, delay * 1000)
    }).catch(function () { /* 接口异常静默退出 */ })
  }

  /* ---------------- WebSocket 主路径 ---------------- */

  function hasWs() {
    try { return typeof WebSocket !== 'undefined' && !!WebSocket } catch (e) { return false }
  }

  function guestId() {
    var id = readL(GUEST_KEY)
    if (id) return id
    id = 'g-' + Math.random().toString(36).slice(2, 10) + Date.now().toString(36)
    writeL(GUEST_KEY, id)
    return id
  }

  function wsEndpoint() {
    var proto = 'ws://'
    try { if (location.protocol === 'https:') proto = 'wss://' } catch (e) { /* 忽略 */ }
    var host = ''
    try { host = location.host || '' } catch (e) { /* 忽略 */ }
    return proto + host + WS_PATH
  }

  function wsSend(obj) {
    if (!ws) return
    try { ws.send(JSON.stringify(obj)) } catch (e) { /* 连接未就绪忽略 */ }
  }

  function stopWsTimers() {
    if (wsAuthTimer) { clearTimeout(wsAuthTimer); wsAuthTimer = null }
    if (wsHbTimer) { clearInterval(wsHbTimer); wsHbTimer = null }
  }

  function startHeartbeat() {
    if (wsHbTimer) clearInterval(wsHbTimer)
    wsHbTimer = setInterval(function () { wsSend({ type: 'heartbeat' }) }, WS_HB_MS)
  }

  /** 只降级一次：HTTP 兜底 + 关掉不健康的 WS */
  function fallbackHttp() {
    if (wsFellBack) return
    wsFellBack = true
    stopWsTimers()
    if (ws) {
      var s = ws
      ws = null
      try { s.onopen = null; s.onmessage = null; s.onerror = null; s.onclose = null } catch (e) { /* 忽略 */ }
      try { s.close() } catch (e) { /* 忽略 */ }
    }
    requestGreeting()
  }

  function retryOrGiveUp() {
    wsTries += 1
    if (wsTries > WS_MAX_TRIES) { wsGaveUp = true; return }
    var wait = 1000 * Math.pow(2, wsTries - 1)
    setTimeout(function () { connectWs() }, wait)
  }

  function connectWs() {
    if (wsGaveUp || ws || !started) return
    if (!hasWs()) { fallbackHttp(); return }

    var sock = null
    try { sock = new WebSocket(wsEndpoint()) } catch (e) { sock = null }
    if (!sock) { fallbackHttp(); retryOrGiveUp(); return }

    ws = sock
    var settled = false
    var dead = false

    function teardown() {
      stopWsTimers()
      if (ws === sock) ws = null
      try { sock.onopen = null; sock.onmessage = null; sock.onerror = null; sock.onclose = null } catch (e) { /* 忽略 */ }
      try { sock.close() } catch (e) { /* 忽略 */ }
    }

    function down() {
      if (dead) return
      dead = true
      teardown()
      fallbackHttp()
      retryOrGiveUp()
    }

    /* 从建连起 3 秒内必须拿到 auth_ok，否则按失败处理 */
    wsAuthTimer = setTimeout(function () {
      if (!settled) down()
    }, WS_AUTH_MS)

    sock.onopen = function () {
      wsSend({ type: 'auth', auth_mode: 'site_guest', guest_id: guestId() })
    }
    sock.onmessage = function (ev) {
      var msg = null
      try { msg = JSON.parse(ev.data) } catch (e) { return }
      if (!msg || !msg.type) return
      if (msg.type === 'auth_ok') {
        settled = true
        if (wsAuthTimer) { clearTimeout(wsAuthTimer); wsAuthTimer = null }
        wsSend({ type: 'greeting_watch', trace_id: 'g' + Date.now() })
        startHeartbeat()
        return
      }
      if (msg.type === 'greeting') {
        if (msg.data) show(msg.data)
      }
    }
    sock.onerror = function () { down() }
    sock.onclose = function () { down() }
  }

  /* ---------------- 启动 ---------------- */

  /** pending 存在：立刻出角标，不 delay、不请求接口 */
  function restorePending(p) {
    if (muted()) return
    payload = p
    shown = true
    writeS(SESSION_KEY, '1')
    showBadgeOnly(p)
  }

  function startChannel() {
    if (skipped()) return
    connectWs()
  }

  function boot() {
    if (started) return
    started = true
    try { if (document.getElementById('fyCsFab')) document.documentElement.classList.add('sg-has-fab') } catch (e) { /* 忽略 */ }
    if (isChatPage()) return
    var pending = readPending()
    if (pending) { restorePending(pending); return }
    if (muted()) return
    if (promoOpen()) whenPromoClosed(startChannel)
    else startChannel()
  }

  /* 用 DOMContentLoaded 而不是 load：首页图片多，load 可能 20s 后才触发，
     再叠加 delay 会让“她来找你”变成半分钟后才出现 */
  if (document.readyState === 'complete' || document.readyState === 'interactive') boot()
  else document.addEventListener('DOMContentLoaded', boot, { once: true })
})()
