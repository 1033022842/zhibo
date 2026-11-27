/* Chat 右侧 Profile 面板：真实角色资料 + Scenario
 * 零侵入：不改 chat.js，只读 /api/live/personaProfile 填充面板。
 * role_key 取地址栏 id：home-12 / 12 / my-279
 */
(function () {
  'use strict';

  var CSS_ID = 'fyScenarioCss';
  var BLOCK_ID = 'fy-scenario';
  var apiBase = '/api/live';
  // 2026-11-27：Bunny 曾把「限流错误 JSON」缓存 30 天（限流响应当时没有 Cache-Control），
  // 这些 URL 对所有访客都返回错误，右栏没 Scenario、动图也不播。带上固定构建串后
  // 请求键变了，不再命中那些被污染的缓存对象；服务端现已强制 no-store。
  var CACHE_BUST = '20261127b';
  var lastRoleKey = '';
  var loadSeq = 0;
  var loadingKey = '';

  function urlRoleKey() {
    try {
      var p = new URLSearchParams(location.search);
      return (p.get('id') || '').trim();
    } catch (e) { return ''; }
  }

  function activeRoleKey() {
    var active = document.querySelector('#message-list a.chat-obj.active, #message-list a.chat-obj[data-active="1"]');
    if (!active) return '';
    return (active.getAttribute('data-id') || '').trim();
  }

  function currentRoleKey() {
    // 1) 地址栏的 home-* 才是用户点的那个角色：会话列表可能还停在旧角色上
    var u = urlRoleKey();
    if (/^home-\d+$/.test(u)) return u;
    // 2) 其次用会话列表当前选中项
    var a = activeRoleKey();
    if (a) return a;
    // 3) 最后回退到地址栏（my-* 等）
    return u;
  }

  function injectCss() {
    if (document.getElementById(CSS_ID)) return;
    var css = ''
      + '.fy-scenario{margin:14px 18px 0;padding:14px 16px;background:#1b1b1b;border:1px solid #2b2b2b;border-radius:12px;box-sizing:border-box;width:auto}'
      + '.fy-scenario-h{display:flex;align-items:center;gap:8px;font-size:11px;letter-spacing:.06em;text-transform:uppercase;color:#9a9a9a;font-weight:600}'
      + '.fy-scenario-h::before{content:"";width:6px;height:6px;border-radius:50%;background:#e75275;flex:0 0 auto}'
      + '.fy-scenario-t{margin-top:8px;font-size:13px;line-height:1.62;color:#e6e6e6;white-space:pre-wrap}'
      + '.fy-scenario-t.clamp{display:-webkit-box;-webkit-line-clamp:6;-webkit-box-orient:vertical;overflow:hidden}'
      + '.fy-scenario-more{margin-top:8px;font-size:12px;color:#e75275;cursor:pointer;user-select:none}'
      + '.fy-profile-meta{margin:12px 18px 0;display:flex;flex-wrap:wrap;gap:8px}'
      + '.fy-profile-chip{padding:5px 10px;border-radius:999px;background:#232323;color:#ddd;font-size:12px}'
      + '.fy-profile-chip b{color:#fff;font-weight:600}';
    var s = document.createElement('style');
    s.id = CSS_ID;
    s.textContent = css;
    document.head.appendChild(s);
  }

  function panelRoot() {
    var pc = document.querySelector('.profile-container');
    if (!pc) return null;
    var turbo = pc.querySelector('#profile-partial-turbo') || pc;
    return turbo;
  }

  function clearRoleBlocks() {
    var old = document.getElementById(BLOCK_ID);
    if (old) old.remove();
    var chips = document.querySelectorAll('.fy-profile-meta');
    for (var i = 0; i < chips.length; i++) chips[i].remove();
  }

  // 后台生成用的结构化提示串（Appearance: / Personality: ...）不能当 Scenario 或简介展示
  function isPromptText(text) {
    return /(^|\n)\s*(appearance|personality|speaking style|background|ethnicity|hobbies|relationship|body|scenario)\s*:/i.test(String(text || ''));
  }

  function normalizeScenario(text) {
    var t = String(text || '').trim();
    t = t.replace(/^\s*scenario\s*:\s*/i, '');
    if (!t || isPromptText(t)) return '';
    return t;
  }

  // alias 键（home-159）必须由后端返回同名角色才认：name 空/不一致时整包丢弃，
  // 防止后端 00000 空资料或精确行串号时把 candidate 的资料画到当前角色上。
  function aliasVerified(d, key) {
    if (!d) return false;
    try {
      var hit = window.__homeRoleFor && window.__homeRoleFor(key);
      if (!hit || !hit.viaAlias) return true;
      var expected = String(hit.role && hit.role.name || '').trim();
      var got = String(d.name || '').trim();
      return !!expected && got === expected;
    } catch (e) { return false; }
  }

  function fillBasics(d) {
    // 面板里已有静态占位（#age / #ethnicity / #hobbies / #relationship），有真实值就覆盖
    var set = function (id, v) {
      if (!v) return;
      var el = document.getElementById(id);
      if (el) el.textContent = v;
    };
    set('age', d.age);
    set('ethnicity', d.ethnicity);
    set('hobbies', d.hobbies);
    set('relationship', d.relationship);
  }

  function renderChips(root, d) {
    if (root.querySelector('.fy-profile-meta')) return;
    var chips = [];
    if (d.age) chips.push('<span class="fy-profile-chip">Age <b>' + esc(d.age) + '</b></span>');
    if (d.ethnicity) chips.push('<span class="fy-profile-chip">Ethnicity <b>' + esc(d.ethnicity) + '</b></span>');
    if (d.personality) chips.push('<span class="fy-profile-chip">Personality <b>' + esc(d.personality) + '</b></span>');
    if (d.hobbies) chips.push('<span class="fy-profile-chip">Into <b>' + esc(d.hobbies) + '</b></span>');
    if (!chips.length) return;
    var box = document.createElement('div');
    box.className = 'fy-profile-meta';
    box.innerHTML = chips.join('');
    var firstSection = root.querySelector('.flex-col.justify-start.items-start.gap-6');
    if (firstSection) firstSection.parentNode.insertBefore(box, firstSection);
    else root.appendChild(box);
  }

  function renderScenario(root, text) {
    var old = document.getElementById(BLOCK_ID);
    if (old) old.remove();
    if (!text) return;
    var wrap = document.createElement('div');
    wrap.className = 'fy-scenario';
    wrap.id = BLOCK_ID;
    wrap.innerHTML = '<div class="fy-scenario-h">Scenario</div>'
      + '<div class="fy-scenario-t clamp" id="fy-scenario-t"></div>'
      + '<div class="fy-scenario-more" id="fy-scenario-more">Read more</div>';
    // 需求：Scenario 做成独立整宽卡片，插在「名字 / 简介 / Call Me + Generate Image」那一块
    // 和 Age 胶囊行（.fy-profile-meta）之间，也就是 stack 的 child0 之后、胶囊之前。
    // 注意：不能再拿 #age 当锚点 —— 那是 Physical Attributes 网格里的小标签，
    // ageEl.closest('.flex-wrap') 为空，卡片会被塞进 .ml-2 单元格（109px 内嵌）。
    var stack = root.querySelector('.flex-col.justify-start.items-center.gap-6') || root.querySelector('.flex-col.justify-start.items-center');
    var chips = root.querySelector('.fy-profile-meta');
    var anchor = chips && chips.parentNode === stack ? chips : (stack ? stack.children[1] || null : null);
    // 极端情况：胶囊被插成 stack 第一个孩子（老版本 renderChips 顺序），改插到 child0 之后
    if (anchor && stack && anchor === stack.children[0]) anchor = stack.children[1] || null;
    if (stack) stack.insertBefore(wrap, anchor); else root.appendChild(wrap);
    var body = wrap.querySelector('#fy-scenario-t');
    body.textContent = text;
    var more = wrap.querySelector('#fy-scenario-more');
    // 内容不超长就不显示按钮
    requestAnimationFrame(function () {
      if (body.scrollHeight <= body.clientHeight + 2) {
        body.classList.remove('clamp');
        more.style.display = 'none';
      }
    });
    more.addEventListener('click', function () {
      var clamped = body.classList.toggle('clamp');
      more.textContent = clamped ? 'Read more' : 'Show less';
    });
  }

  function esc(s) {
    return String(s).replace(/[&<>"']/g, function (c) {
      return { '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c];
    });
  }


  /* 会话列表加载完会把「上一次会话」设成 active，从而把 URL 指定的角色顶掉。
     这里主动把目标项点一下，让 chat.js 自己走正确的加载流程。 */
  function lockActiveList(key) {
    var tries = 0;
    var tick = function () {
      if (currentRoleKey() !== key) return;
      var items = document.querySelectorAll('#message-list a.chat-obj');
      var target = null;
      for (var i = 0; i < items.length; i++) {
        if ((items[i].getAttribute('data-id') || '') === key) { target = items[i]; break; }
      }
      if (target && !target.classList.contains('active')) {
        target.click();
        return;
      }
      tries += 1;
      if (tries < 12) setTimeout(tick, 500);
    };
    setTimeout(tick, 300);
  }

  /* 头部名字/头像一旦被别的会话覆盖，立刻写回（20 秒后交还给页面） */
  function guardHeader(d, key) {
    var name = (d.name || '').trim();
    if (!name) return;
    var hits = 0;
    var apply = function () {
      if (currentRoleKey() !== key) return false;
      var h = document.getElementById('chat-name');
      var n = document.getElementById('name');
      if (h && h.textContent.trim() !== name) h.textContent = name;
      if (n && n.textContent.trim() !== name) n.textContent = name;
      if (d.cover) {
        ['chat-img', 'chat-img-mobile'].forEach(function (id) {
          var im = document.getElementById(id);
          if (im && im.getAttribute('src') !== d.cover) im.setAttribute('src', d.cover);
        });
      }
      return true;
    };
    var host = document.getElementById('chat-name');
    if (!host || !host.parentNode) return;
    var obs = new MutationObserver(function () {
      if (currentRoleKey() !== key) { obs.disconnect(); return; }
      apply();
      hits += 1;
      if (hits > 60) obs.disconnect();
    });
    obs.observe(host.parentNode, { childList: true, subtree: true, characterData: true });
    setTimeout(function () { obs.disconnect(); }, 20000);
  }

  function revealName() {
    try { document.documentElement.classList.remove('fy-await-name') } catch (e) {}
  }

  function syncHeader(d, key) {
    if (!d) return;
    var tries = 0;
    var apply = function () {
      if (currentRoleKey() !== key) return; // 用户已切到别的会话就别再改
      var name = (d.name || '').trim();
      if (name) {
        var h = document.getElementById('chat-name');
        if (h && h.textContent.trim() !== name) h.textContent = name;
        revealName();
      }
      if (d.cover) {
        ['chat-img', 'chat-img-mobile'].forEach(function (id) {
          var im = document.getElementById(id);
          if (im && im.getAttribute('src') !== d.cover) im.setAttribute('src', d.cover);
        });
        var big = document.querySelector('#pfp-carousel .carousel-item img');
        if (big && big.getAttribute('src') !== d.cover) big.setAttribute('src', d.cover);
      }
      var nameEl = document.getElementById('name');
      if (name && nameEl && nameEl.textContent.trim() !== name) nameEl.textContent = name;
      var descEl = document.getElementById('infomation');
      var desc = String(d.description || '').trim();
      if (isPromptText(desc)) {
        // 服务端没给可读简介时用目录 tagline，别把整段 Appearance 原样铺到右栏
        try {
          var hrf = window.__homeRoleFor && window.__homeRoleFor(key);
          desc = (hrf && hrf.role && String(hrf.role.tagline || '').trim()) || '';
        } catch (e) { desc = ''; }
      }
      if (desc && descEl && descEl.textContent.trim() !== desc) descEl.textContent = desc;
      tries += 1;
      if (tries < 4) setTimeout(apply, 700);
    };
    apply();
  }

  function load(retry) {
    var key = currentRoleKey();
    // 随机开场：chat.js 决定角色后才把 ?id=home-N 写回地址栏，这里等它就绪
    if (!key) {
      if ((retry || 0) < 25) setTimeout(function () { load((retry || 0) + 1) }, 240);
      return;
    }
    var url = apiBase + '/personaProfile?role_key=' + encodeURIComponent(key) + '&_v=' + CACHE_BUST;
    var seq = ++loadSeq;
    loadingKey = key;
    fetch(url, { headers: { 'Accept': 'application/json' } })
      .then(function (r) { return r.json(); })
      .then(function (res) {
        // 过期响应保护：弱网下用户已切到别的角色时，旧角色的名字/封面/简介/Scenario
        // 不允许再刷到当前面板（home-N 与数字 N 同号，串一次就是另一个人的资料）
        if (seq !== loadSeq || currentRoleKey() !== key) return;
        var d = (res && res.data) || null;
        var root = panelRoot();
        if (!root) return;
        injectCss();
        if (!aliasVerified(d, key)) {
          renderScenario(root, '');
          loadingKey = '';
          return;
        }
        if (d) {
          fillBasics(d);
          renderChips(root, d);
          var scenario = normalizeScenario(d.scenario);
          // 同一角色刷新拿不到剧情时也要拿走旧块，绝不留下上一个人的 Scenario
          renderScenario(root, scenario);
          syncHeader(d, key);
          lockActiveList(key);
          guardHeader(d, key);
        }
        loadingKey = '';
      })
      .catch(function () {
        // 面板资料失败不影响聊天；但遮罩要继续挡着静态默认角色会变成「空白页」，
        // 所以失败即放行，让 chat.js 自己的会话/缓存数据先把内容画出来
        revealName();
      });
  }

  function watchRole() {
    lastRoleKey = currentRoleKey();
    setInterval(function () {
      var key = currentRoleKey();
      if (!key || key === lastRoleKey) return;
      // 会话列表 SPA 切换：先撤掉上一位角色的剧情/胶囊，再按新 key 取资料
      lastRoleKey = key;
      clearRoleBlocks();
      load();
    }, 350);
  }

  if (document.readyState === 'loading') {
    document.addEventListener('DOMContentLoaded', function () { load(); watchRole(); });
  } else {
    load();
    watchRole();
  }
  // 弱网/首屏时序兜底：面板可能晚于脚本渲染
  window.addEventListener('load', function () { setTimeout(load, 600); });
})();
