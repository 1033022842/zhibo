/* chat-gift.js — 聊天礼物：登录后输入框左侧送礼按钮 + 礼物卡片 + 送礼（扣费/好感/消息/轮播追加收礼视频）
   与 chat.js 通过 DOM 解耦，不直接引用其闭包。 */
(function () {
  'use strict'

  var API = '/api/live'
  var giftsCache = null       // [{id,gift_key,name,icon,price}]
  var enabledCache = null     // 当前角色是否有素材
  var checkedKey = ''         // 已查询 enabled 的角色键
  var sending = false
  var lastGiftRole = ''

  function token() {
    try { return localStorage.getItem('live_access_token') || '' } catch (e) { return '' }
  }

  function roleKey() {
    var id = '';
    try { id = new URLSearchParams(location.search).get('id') || '' } catch (e) {}
    if (id === '') {
      var active = document.querySelector('#message-list a.chat-obj.active');
      if (active) id = String(active.getAttribute('data-id') || '');
    }
    if (id === '' || id === 'chat-default') return '';
    return id;
  }

  function esc(s) { return String(s == null ? '' : s).replace(/[&<>"']/g, function (c) {
    return { '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c];
  }) }

  /* ---------- 礼物按钮：与输入框同一行（输入框自动缩短，不挤布局） ---------- */
  function ensureButton() {
    var input = document.getElementById('message_body');
    var holder = input && input.parentElement;      // .bg-[#252525] 输入行容器（flex）
    var btn = document.getElementById('cg-gift-btn');
    if (!holder || !input) return;
    if (!btn) {
      btn = document.createElement('button');
      btn.type = 'button';
      btn.id = 'cg-gift-btn';
      btn.title = 'Send a gift';
      btn.innerHTML = '<svg width="19" height="19" viewBox="0 0 24 24" fill="none" stroke="#fff" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"><rect x="3" y="8" width="18" height="4" rx="1"/><path d="M12 8v13M5 12v7a2 2 0 0 0 2 2h10a2 2 0 0 0 2-2v-7"/><path d="M7.5 8a2.5 2.5 0 0 1 0-5C11 3 12 8 12 8s1-5 4.5-5a2.5 2.5 0 0 1 0 5"/></svg>';
      btn.addEventListener('click', function (e) { e.preventDefault(); e.stopPropagation(); openPanel() });
      holder.insertBefore(btn, input);
      // 输入框改为弹性填充（覆盖模板写死的 w-[87%]，按钮不出现时也不影响）
      input.style.flex = '1 1 auto';
      input.style.width = 'auto';
      input.style.minWidth = '0';
    }
    btn.style.cssText = 'flex:0 0 auto;width:34px;height:34px;margin-right:8px;border:none;border-radius:10px;' +
      'background:linear-gradient(268deg,#fc768a,#e65073);cursor:pointer;display:none;align-items:center;justify-content:center;' +
      'box-shadow:0 3px 10px rgba(231,82,117,.3)';
    refresh();
  }

  /* 拉礼物配置 + 当前角色是否可用；决定按钮显示 */
  function refresh() {
    var btn = document.getElementById('cg-gift-btn');
    if (!btn) return;
    var tk = token();
    var rk = roleKey();
    // 游客也显示礼物按钮（点开后送礼时才引导登录），与 candy 一致：先看到能力，再要账号
    if (rk === '') { btn.style.display = 'none'; return }
    // 切角色后旧角色的礼物按钮不能继续挂着，等新 key 的结果再决定显示
    if (checkedKey !== rk) btn.style.display = 'none';
    if (giftsCache && checkedKey === rk) {
      btn.style.display = enabledCache && giftsCache.length ? 'flex' : 'none';
      return;
    }
    fetch(API + '/chatGifts?role_key=' + encodeURIComponent(rk))
      .then(function (r) { return r.json() })
      .then(function (d) {
        if (!d || d.code !== '00000' || !d.data) return;
        // 过期响应保护：弱网下角色已切走，旧角色的 enabled/礼物列表不能写回新按钮
        if (rk !== roleKey()) return;
        giftsCache = d.data.gifts || [];
        enabledCache = !!d.data.enabled;
        checkedKey = rk;
        btn.style.display = enabledCache && giftsCache.length ? 'flex' : 'none';
      })
      .catch(function () {});
  }

  /* ---------- 礼物卡片 ---------- */
  /* 统一收起入口：不论成功/失败/取消都走这里，保证面板不会残留在屏幕上 */
  function hidePanel(panel) {
    var el = panel || document.getElementById('cg-panel');
    if (el && el.parentNode) el.parentNode.removeChild(el);
  }

  /* 对外：给聊天页其它交互调用（切会话、上滑看历史时收起礼物列表） */
  window.hideChatGiftPanel = hidePanel;

  function openPanel() {
    var old = document.getElementById('cg-panel');
    if (old) { old.remove(); return }
    var gifts = giftsCache || [];
    var cards = gifts.map(function (g) {
      return '<button type="button" class="cg-item" data-id="' + esc(g.id) + '" data-price="' + esc(g.price) + '" data-name="' + esc(g.name) + '" data-icon="' + esc(g.icon) + '">' +
        '<img src="' + esc(g.icon) + '" alt="" loading="lazy" data-gift-icon="1">' +
        '<div class="cg-name">' + esc(g.name) + '</div>' +
        '<div class="cg-price"><svg width="11" height="11" viewBox="0 0 24 24" fill="#fbbf24"><polygon points="13 2 3 14 12 14 11 22 21 10 12 10 13 2"/></svg>' + esc(g.price) + '</div>' +
        '</button>';
    }).join('');
    var el = document.createElement('div');
    el.id = 'cg-panel';
    /* 后台配的图标地址可能是失效的历史路径（403）：收起破图，只留礼物名与价格 */
    el.addEventListener('error', function (e) {
      var t = e.target
      if (t && t.getAttribute && t.getAttribute('data-gift-icon')) t.style.visibility = 'hidden'
    }, true);
    el.innerHTML =
      '<div class="cg-mask" data-close="1"></div>' +
      '<div class="cg-box">' +
      '<button type="button" class="cg-x" data-close="1">✕</button>' +
      '<div class="cg-title">Send a gift 🎁</div>' +
      '<div class="cg-sub">She\'ll love it — a special moment unlocked</div>' +
      '<div class="cg-grid">' + cards + '</div>' +
      '</div>';
    document.body.appendChild(el);
    el.addEventListener('click', function (e) {
      if (e.target.closest('[data-close]')) { el.remove(); return }
      var item = e.target.closest('.cg-item');
      if (item) { sendGift(item, el) }
    });
  }

  /* 站内风格确认框（原生 confirm 兜底） */
  function confirmSend(name, price) {
    return new Promise(function (resolve) {
      var msg = 'Send "' + name + '" for ' + price + ' tokens?'
      if (window.SugusDialog) {
        SugusDialog.confirm({
          title: 'Send a gift',
          message: msg,
          confirmText: 'Send 🎁',
          cancelText: 'Cancel'
        }).then(resolve)
      } else {
        resolve(window.confirm(msg))
      }
    })
  }

  /* ---------- 送礼：扣费 → 消息区礼物气泡 + 好感刷新 + 轮播追加收礼视频 ---------- */
  function sendGift(item, panel) {
    if (sending) return;
    var tk = token();
    if (!tk) {
      var back = location.pathname + location.search;
      var gateway = window.FyLogin && typeof window.FyLogin.open === 'function' ? window.FyLogin : window.LiveLogin;
      if (gateway && typeof gateway.open === 'function') gateway.open({ mode: 'signin', redirect: back });
      else location.href = './Login.html?redirect=' + encodeURIComponent(back);
      return;
    }
    var rk = roleKey();
    var id = item.getAttribute('data-id');
    var name = item.getAttribute('data-name');
    var price = item.getAttribute('data-price');
    confirmSend(name, price).then(function (ok) {
      // 取消也收起礼物列表：面板留在原地会让再次点礼物按钮只是把它关掉，像「没反应」
      if (!ok) { hidePanel(panel); return; }
      sending = true;
      item.style.opacity = .5;
      var fd = new FormData();
      fd.append('role_key', rk);
      fd.append('gift_id', id);
      fd.append('lang', (function () {
        try {
          var m = document.cookie.match(/(?:^|;\s*)googtrans=([^;]*)/);
          if (m) { var p = decodeURIComponent(m[1]).split('/'); var c = (p[p.length - 1] || '').toLowerCase(); if (/^[a-z]{2}$/.test(c)) return c }
        } catch (e) {}
        return (document.documentElement.getAttribute('lang') || 'en').slice(0, 2)
      })());
      fd.append('device_id', (function () { try { return localStorage.getItem('live_device_id') || 'web' } catch (e) { return 'web' } })());
      fetch(API + '/sendChatGift', { method: 'POST', headers: { Authorization: 'Bearer ' + tk }, body: fd })
        .then(function (r) { return r.json() })
        .then(function (d) {
          sending = false;
          item.style.opacity = 1;
          if (!d || d.code !== '00000' || !d.data) {
            hidePanel(panel);
            var failMsg = (d && d.msg) || 'Please try again later';
            if (window.SugusDialog) {
              SugusDialog.alert(failMsg, { title: 'Send failed' })
            } else {
              alert(failMsg)
            }
            return;
          }
          // 送出成功：先收起礼物列表，再把气泡滚到可见位置
          hidePanel(panel);
          onGiftSent(d.data, name);
          // 顶栏余额实时刷新
          try { if (window.refreshTokenBalance) window.refreshTokenBalance() } catch (e) {}
        })
        .catch(function () {
          sending = false; item.style.opacity = 1;
          hidePanel(panel);
          alert('Network error, please try again');
        });
    });
  }

    // 送礼消息的小头像（candy 同款元信息行）
    function giftAvatarSrc() {
      var im = document.getElementById('chat-img') || document.getElementById('chat-img-mobile')
      return im ? (im.getAttribute('src') || '') : ''
    }

    // 元信息小头像裂图兜底：换成「渐变 + 首字母」占位（顶部头像可能引用失效的缓存地址）
    function bindGiftAvatarFallback(root) {
      var name = String((document.getElementById('chat-name') || {}).textContent || 'AI');
      var letter = (name.trim()[0] || 'A').toUpperCase();
      var ph = 'data:image/svg+xml;charset=utf-8,' + encodeURIComponent(
        '<svg xmlns="http://www.w3.org/2000/svg" width="52" height="52">' +
        '<defs><linearGradient id="g" x1="0" y1="0" x2="1" y2="1">' +
        '<stop offset="0" stop-color="#6143E6"/><stop offset="1" stop-color="#4346E6"/></linearGradient></defs>' +
        '<rect width="52" height="52" fill="url(#g)"/>' +
        '<text x="26" y="34" font-family="Arial,sans-serif" font-size="22" font-weight="700" fill="#fff" text-anchor="middle">' + letter + '</text></svg>');
      var imgs = root.querySelectorAll('.fy-meta-avatar img');
      for (var i = 0; i < imgs.length; i++) {
        imgs[i].addEventListener('error', function () { this.onerror = null; this.src = ph; });
      }
    }

    /* 送礼成功：消息气泡 + 好感进度 + 轮播追加 */
  /* 礼物气泡追加进 #messages_turbo_frame，但真正的滚动容器是外层 #messages：
     以前对 turbo-frame 设 scrollTop 是无效操作，新气泡落在可视区外，看起来像「送礼没反应」。 */
  function scrollChatToBottom() {
    var scroller = document.getElementById('messages');
    if (scroller) scroller.scrollTop = scroller.scrollHeight;
    document.body.classList.remove('fy-composer-hidden');
  }

  function onGiftSent(data, name) {
    var media = (data && data.media) || {};

    // 1) 消息区：右侧 = 送礼文字标签；左侧 = 角色侧展示收礼视频（她展示收到的礼物瞬间）
    // candy 同款气泡：用户紫渐变 / AI 深灰 #252525，气泡下方元信息行
    var box = document.getElementById('messages_turbo_frame') || document.getElementById('messages');
    if (box && media.url) {
      var row = document.createElement('div');
      row.innerHTML =
        '<div class="fy-msg fy-msg-user"><div class="fy-msg-col">' +
        '<div class="fy-bubble fy-bubble-user">🎁 You sent a <b style="color:#fbbf24">' + esc(media.title || name) + '</b>' +
        (data.affection && data.affection.gain ? ' <span style="color:#F97187">+' + esc(data.affection.gain) + ' ❤</span>' : '') +
        '</div>' +
        '<div class="fy-msg-meta fy-meta-user"><span class="fy-meta-time">now</span></div>' +
        '</div></div>' +
        '<div class="fy-msg fy-msg-ai"><div class="fy-msg-col">' +
        '<div style="background:#252525;border-radius:24px 24px 24px 4px;overflow:hidden;max-width:100%;padding:6px">' +
        '<video src="' + esc(media.url) + '" controls playsinline preload="metadata" style="display:block;width:260px;max-width:100%;height:auto;border-radius:18px;background:#000"></video></div>' +
        '<div class="fy-msg-meta"><span class="fy-meta-avatar"><img src="' + esc(giftAvatarSrc()) + '" alt=""></span><span class="fy-meta-time">now</span></div>' +
        '</div></div>';
      bindGiftAvatarFallback(row);
      box.appendChild(row);
      scrollChatToBottom();
    }

    // 1.5) 角色的收礼回应（按人设 + 好感度生成的 LLM 回复，assistant 风格气泡）
    if (data.reply) {
      var replyRow = document.createElement('div');
      replyRow.className = 'fy-msg fy-msg-ai';
      replyRow.innerHTML =
        '<div class="fy-msg-col">' +
        '<div class="js-bubble fy-bubble fy-bubble-ai"></div>' +
        '<div class="fy-msg-meta"><span class="fy-meta-avatar"><img src="' + esc(giftAvatarSrc()) + '" alt=""></span><span class="fy-meta-time">now</span></div>' +
        '</div>';
      replyRow.querySelector('.js-bubble').textContent = data.reply;
      bindGiftAvatarFallback(replyRow);
      box.appendChild(replyRow);
      scrollChatToBottom();
    }

    // 2) 右侧好感进度条刷新（与 chat.js 的 spendBox 同一套 DOM）
    if (data.affection) {
      var affBox = document.getElementById('js-spend');
      if (affBox) {
        var max = Number(data.affection.max || 100) || 100;
        var val = Math.max(0, Math.min(max, Number(data.affection.affection || 0)));
        var affEl = affBox.querySelector('.js-sp-aff');
        var valEl = affBox.querySelector('.js-sp-aff-val');
        var fillEl = affBox.querySelector('.js-sp-aff-fill');
        if (affEl) affEl.style.display = 'block';
        if (valEl) valEl.textContent = val + ' / ' + max;
        if (fillEl) fillEl.style.width = Math.round(val / max * 100) + '%';
      }
    }

    // 3) 右侧资料轮播：追加收礼视频并重绑导航（新 item 可切换，视频静音自动循环播放）
    if (media.url) {
      giftSlides.push(media.url);
      appendCarouselSlide(media.url);
      watchCarousel();
    }
  }

  /* 本页送礼的收礼视频（Turbo 二次初始化会重置 carousel，观察变化后重放） */
  var giftSlides = [];
  var carouselWatched = false;
  var selfMutating = false;

  function appendCarouselSlide(url) {
    var carousel = document.querySelector('.carousel');
    if (!carousel) return;
    var slide = document.createElement('div');
    slide.className = 'carousel-item';
    slide.innerHTML = '<video src="' + esc(url) + '" muted autoplay loop playsinline style="width:100%;height:100%;object-fit:cover;background:#000"></video>';
    selfMutating = true;
    carousel.appendChild(slide);
    rebindCarousel();
    setTimeout(function () { selfMutating = false }, 0);
  }

  /* carousel 被外部重置（chat.js 的 getDetail 用角色图重建）时，把礼物视频补回去 */
  function watchCarousel() {
    if (carouselWatched) return;
    var carousel = document.querySelector('.carousel');
    if (!carousel || typeof MutationObserver === 'undefined') return;
    carouselWatched = true;
    var observer = new MutationObserver(function () {
      if (selfMutating) return;
      // 外部重置：检查礼物视频是否还在，不在则重放
      var urls = Array.prototype.map.call(carousel.querySelectorAll('video'), function (v) { return v.getAttribute('src') || '' });
      var missing = giftSlides.filter(function (u) { return urls.indexOf(u) === -1 });
      if (missing.length) {
        missing.forEach(appendCarouselSlide);
      } else if (carousel.querySelectorAll('.carousel-item').length > 1 && carousel.querySelectorAll('.dot').length !== carousel.querySelectorAll('.carousel-item').length) {
        rebindCarousel();   // item 数与圆点数不一致 → 只需重绑
      }
    });
    observer.observe(carousel, { childList: true });
  }

  /* 轮播导航重绑：application.js 的旧绑定按快照工作（看不到新 item），这里 off 后统一接管 + 重建圆点 */
  function rebindCarousel() {
    var $items = document.querySelectorAll('.carousel-item');
    var dotsWrap = document.querySelector('.carousel-dots');
    var prev = document.getElementById('prevBtn');
    var next = document.getElementById('nextBtn');
    if (!$items.length || !prev || !next) return;
    // 重建圆点
    if (dotsWrap) {
      dotsWrap.innerHTML = '';
      for (var i = 0; i < $items.length; i++) {
        var d = document.createElement('span');
        d.className = 'dot inline-block w-[10px] h-[10px] bg-gray-400 rounded-full mx-1 cursor-pointer';
        d.setAttribute('data-index', i);
        dotsWrap.appendChild(d);
      }
    }
    // 解除旧绑定（含 application.js 的），统一接管
    prev.outerHTML = prev.outerHTML;
    next.outerHTML = next.outerHTML;
    prev = document.getElementById('prevBtn');
    next = document.getElementById('nextBtn');
    var cur = document.querySelector('.carousel-item.active');
    var curIdx = Array.prototype.indexOf.call($items, cur);
    if (curIdx < 0) curIdx = 0;

    function show(i) {
      curIdx = (i + $items.length) % $items.length;
      for (var k = 0; k < $items.length; k++) $items[k].classList.toggle('active', k === curIdx);
      var dots = document.querySelectorAll('.dot');
      for (var j = 0; j < dots.length; j++) dots[j].classList.toggle('active', j === curIdx);
      // 当前视频静音循环播放
      var v = $items[curIdx] && $items[curIdx].querySelector('video');
      if (v) { v.muted = true; try { v.play() } catch (e) {} }
    }
    next.addEventListener('click', function () { show(curIdx + 1) });
    prev.addEventListener('click', function () { show(curIdx - 1) });
    if (dotsWrap) dotsWrap.addEventListener('click', function (e) {
      var t = e.target.closest('.dot');
      if (t) show(parseInt(t.getAttribute('data-index'), 10) || 0);
    });
    show(curIdx);
  }

  /* ---------- 样式 + 启动 ---------- */
  var css = document.createElement('style');
  css.textContent =
    '#cg-panel{position:fixed;inset:0;z-index:150;font-family:Poppins,-apple-system,sans-serif}' +
    '#cg-panel .cg-mask{position:absolute;inset:0;background:rgba(0,0,0,.72);-webkit-backdrop-filter:blur(4px);backdrop-filter:blur(4px)}' +
    '#cg-panel .cg-box{position:absolute;left:50%;top:50%;transform:translate(-50%,-50%);width:calc(100vw - 32px);max-width:480px;' +
      'max-height:min(78vh,640px);display:flex;flex-direction:column;background:linear-gradient(180deg,#1e181d 0%,#141013 100%);' +
      'border:1px solid rgba(255,255,255,.1);border-radius:20px;padding:20px 18px 16px;box-shadow:0 24px 60px rgba(0,0,0,.65)}' +
    '#cg-panel .cg-x{position:absolute;top:12px;right:14px;width:32px;height:32px;border:none;border-radius:50%;background:rgba(255,255,255,.1);color:#fff;cursor:pointer;font-size:13px;line-height:1}' +
    '#cg-panel .cg-title{color:#fff;font-size:17px;font-weight:800;margin-bottom:4px;padding-right:40px}' +
    '#cg-panel .cg-sub{color:rgba(255,255,255,.45);font-size:12px;line-height:1.45;margin-bottom:14px;padding-right:40px}' +
    '#cg-panel .cg-grid{display:grid;grid-template-columns:repeat(3,1fr);grid-auto-rows:minmax(104px,auto);align-content:start;' +
      'gap:10px;flex:1 1 auto;min-height:0;' +
      'overflow-y:auto;overscroll-behavior:contain;-webkit-overflow-scrolling:touch;padding:2px 2px 4px}' +
    '#cg-panel .cg-item{background:#241d22;border:1px solid rgba(255,255,255,.07);border-radius:14px;padding:12px 6px 10px;cursor:pointer;' +
      'display:flex;flex-direction:column;align-items:center;justify-content:center;gap:6px;height:auto;' +
      'transition:transform .12s,border-color .12s;-webkit-tap-highlight-color:transparent;width:100%}' +
    '#cg-panel .cg-item:active{transform:scale(.97)}' +
    '#cg-panel .cg-item:hover{transform:translateY(-2px);border-color:rgba(249,113,135,.5)}' +
    '#cg-panel .cg-item img{flex:0 0 auto;width:54px;height:54px;object-fit:cover;border-radius:12px;pointer-events:none}' +
    '#cg-panel .cg-name{flex:0 0 auto;color:#fff;font-size:12px;line-height:16px;font-weight:600;max-width:100%;white-space:nowrap;overflow:hidden;text-overflow:ellipsis;text-align:center}' +
    '#cg-panel .cg-price{flex:0 0 auto;color:#fbbf24;font-size:12px;line-height:16px;font-weight:700;display:flex;align-items:center;gap:3px}' +
    /* 手机端：改成底部抽屉，宽度满屏、可滚动、留出安全区，符合触屏习惯 */
    '@media (max-width:560px){' +
      '#cg-panel .cg-box{left:0;right:0;bottom:0;top:auto;transform:none;width:100%;max-width:none;max-height:82vh;' +
        'border-radius:22px 22px 0 0;padding:14px 14px calc(14px + env(safe-area-inset-bottom,0px))}' +
      '#cg-panel .cg-box::before{content:"";display:block;width:38px;height:4px;border-radius:999px;background:rgba(255,255,255,.22);margin:0 auto 10px}' +
      '#cg-panel .cg-x{top:10px;right:12px;width:34px;height:34px}' +
      '#cg-panel .cg-title{font-size:16px;margin-bottom:2px}' +
      '#cg-panel .cg-sub{font-size:11.5px;margin-bottom:10px}' +
      '#cg-panel .cg-grid{gap:9px;grid-template-columns:repeat(3,1fr);padding-bottom:6px}' +
      '#cg-panel .cg-item{min-height:104px;padding:10px 5px 9px;border-radius:16px;gap:5px}' +
      '#cg-panel .cg-item img{width:50px;height:50px;border-radius:11px}' +
      '#cg-panel .cg-name{font-size:11.5px}' +
    '}';
  document.head.appendChild(css);

  function boot() { ensureButton() }

  /* SPA 切换会话不会重新 turbo:load：礼物按钮/缓存必须跟当前 URL 角色键走，
     并把上一位角色的收礼视频列表清空，避免 chat.js 重建轮播时把旧视频补到新角色。 */
  function watchGiftRole() {
    lastGiftRole = roleKey()
    setInterval(function () {
      var rk = roleKey()
      if (!rk || rk === lastGiftRole) return
      lastGiftRole = rk
      giftSlides = []
      hidePanel()
      var btn = document.getElementById('cg-gift-btn')
      if (btn) btn.style.display = 'none'
      refresh()
    }, 500)
  }

  if (document.readyState === 'loading') document.addEventListener('DOMContentLoaded', function () { boot(); watchGiftRole() });
  else { boot(); watchGiftRole() }
  document.addEventListener('turbo:load', function () { boot(); refresh() });
  // 切换会话后刷新按钮可见性
  document.addEventListener('click', function (e) {
    if (e.target.closest && e.target.closest('#message-list a.chat-obj')) setTimeout(refresh, 60);
  }, true);
})();
