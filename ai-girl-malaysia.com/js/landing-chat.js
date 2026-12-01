/* landing-chat.js — v20261201lc1
   landing.html 专用：
   1) hero 聊天卡里的输入框真实可用，发送/回车跳 ./Chat.html?id=home-<roleId>&msg=<text>
   2) 「Pick the one who matches your mood」6 张卡按 /api/v1/home/characters 动态填充
   接口失败 / 超时 / 数据不合法时，完全保留 HTML 里的硬编码文案与 ./Home.html 链接。
   依赖：无。不读写 localStorage，不做登录判断。 */
(function () {
  'use strict'
  if (window.__fyLandingChat) return
  window.__fyLandingChat = true

  var API = '/api/v1/home/characters?limit=200&category=girls'
  var CANON_LO = 88
  var CANON_HI = 135
  var FALLBACK_ROLE_ID = 1
  var TAG_MAX = 42
  var FETCH_TIMEOUT = 4000

  /* 六个情绪位。tags 命中记 3 分，tagline 命中记 1 分；
     全部 0 分时按接口顺序取下一个未使用的角色。 */
  var MOODS = [
    { key: 'sweet', words: ['sweet', 'gentle', 'shy', 'warm', 'soft', 'cute', 'cheerful', 'girl-next-door', 'calm', 'caring', 'kind'] },
    { key: 'confident', words: ['confident', 'bold', 'elegant', 'charming', 'powerful', 'mature', 'capable', 'aloof', 'cool', 'socialite', 'sharp', 'composed', 'poised', 'striking'] },
    { key: 'flirty', words: ['flirty', 'flirt', 'tease', 'tempting', 'sultry', 'seductive', 'naughty', 'dirty', 'roleplay', 'kiss', 'lace', 'lingerie', 'bedroom'] },
    { key: 'deep-talk', words: ['deep', 'night', 'quiet', 'listener', 'thoughtful', 'intellectual', 'serene', 'late', 'talk', 'soul', 'philosoph', 'listen', 'gothic', 'poetic', 'calm'] },
    { key: 'playful', words: ['playful', 'fun', 'energetic', 'bubbly', 'lively', 'quirky', 'sporty', 'adventure', 'game', 'cheerful', 'bright', 'smiling', 'sunny', 'holiday'] },
    { key: 'sweet-voice', words: ['voice', 'singer', 'sing', 'whisper', 'soft-spoken', 'melody', 'audio', 'call', 'accent', 'song', 'headphone'] }
  ]

  var firstRoleId = FALLBACK_ROLE_ID

  function cleanText(v) {
    return String(v == null ? '' : v).replace(/\s+/g, ' ').replace(/^\s+|\s+$/g, '')
  }

  function trimInput(v) {
    return String(v == null ? '' : v).replace(/^\s+|\s+$/g, '')
  }

  function clip(s, max) {
    s = cleanText(s)
    if (s.length <= max) return s
    var cut = s.slice(0, max)
    var sp = cut.lastIndexOf(' ')
    if (sp > max * 0.5) cut = cut.slice(0, sp)
    return cut.replace(/[\s,;:.\-]+$/, '') + '…'
  }

  function idNum(c) {
    var n = parseInt(c && c.id, 10)
    return n > 0 ? n : 0
  }

  function inCanon(n) {
    return n >= CANON_LO && n <= CANON_HI
  }

  function safeImg(u) {
    u = cleanText(u)
    if (!u || u.length > 2048) return ''
    if (/[\s"'<>\\]/.test(u)) return ''
    return /^(https?:\/\/|\/\/|\/|\.\/)/i.test(u) ? u : ''
  }

  function moodScore(c, words) {
    var tags = ' ' + (Array.isArray(c.tags) ? c.tags.join(' ') : '').toLowerCase() + ' '
    var line = ' ' + cleanText(c.tagline).toLowerCase() + ' '
    var s = 0
    for (var i = 0; i < words.length; i++) {
      var w = words[i]
      if (tags.indexOf(w) !== -1) s += 3
      if (line.indexOf(w) !== -1) s += 1
    }
    return s
  }

  /* 优先 canonical 88..135；不足 6 个时才用旧 id 补齐。
     每个情绪位取分数最高的未使用角色，0 分则按顺序取。 */
  function pickRoles(list) {
    var seen = {}
    var all = []
    for (var i = 0; i < list.length; i++) {
      var c = list[i]
      var n = idNum(c)
      if (!c || !n || seen[n]) continue
      seen[n] = 1
      all.push(c)
    }
    if (!all.length) return []

    var canon = []
    var rest = []
    for (var j = 0; j < all.length; j++) {
      if (inCanon(idNum(all[j]))) canon.push(all[j])
      else rest.push(all[j])
    }
    var candidates = canon.length >= 6 ? canon : canon.concat(rest)

    var used = {}
    var picks = []
    for (var m = 0; m < MOODS.length; m++) {
      var best = null
      var bestScore = 0
      for (var k = 0; k < candidates.length; k++) {
        var cand = candidates[k]
        var cid = idNum(cand)
        if (!cid || used[cid]) continue
        var sc = moodScore(cand, MOODS[m].words)
        if (sc > bestScore) {
          bestScore = sc
          best = cand
        }
      }
      if (!best) {
        for (var q = 0; q < candidates.length; q++) {
          var fb = candidates[q]
          if (idNum(fb) && !used[idNum(fb)]) {
            best = fb
            break
          }
        }
      }
      if (!best) break
      used[idNum(best)] = 1
      picks.push({ character: best, mood: MOODS[m].key })
    }
    return picks
  }

  function cardNodes() {
    var wall = document.querySelector('.wall')
    if (!wall) return []
    return Array.prototype.slice.call(wall.querySelectorAll('a.card'))
  }

  function applyCard(card, pick) {
    var c = pick.character
    var id = idNum(c)
    if (!id) return

    card.setAttribute('href', withQuery('./Chat.html?id=home-' + id))
    card.setAttribute('data-mood', pick.mood)
    card.setAttribute('data-role-id', String(id))

    var name = cleanText(c.name)
    var cover = safeImg(c.cover_url)
    var img = card.querySelector('img')
    if (img && cover) {
      img.setAttribute('src', cover)
      img.setAttribute('alt', name || 'AI companion')
    }

    /* 保留 <i class> 小绿点节点，只在后面替换文本 */
    var nm = card.querySelector('.nm')
    if (nm) {
      var dot = nm.querySelector('i')
      if (!dot) dot = document.createElement('i')
      var age = cleanText(c.age)
      nm.textContent = ''
      nm.appendChild(dot)
      nm.appendChild(document.createTextNode(name + (age ? ', ' + age : '')))
    }

    var tag = card.querySelector('.tag')
    if (tag) {
      var line = cleanText(c.tagline) || (Array.isArray(c.tags) ? c.tags.join(' · ') : '')
      line = clip(line, TAG_MAX)
      if (line) tag.textContent = line
    }
  }

  function applyRoles(list) {
    var picks = pickRoles(list)
    if (!picks.length) return
    var cards = cardNodes()
    var n = Math.min(cards.length, picks.length)
    for (var i = 0; i < n; i++) applyCard(cards[i], picks[i])
    if (picks[0]) firstRoleId = idNum(picks[0].character) || FALLBACK_ROLE_ID
  }

  function loadCharacters() {
    if (typeof window.fetch !== 'function') return
    var settled = false
    var ctrl = null
    try {
      if (typeof window.AbortController === 'function') ctrl = new AbortController()
    } catch (e) {}
    var opts = {
      cache: 'no-store',
      headers: { Accept: 'application/json' }
    }
    if (ctrl) opts.signal = ctrl.signal

    var timer = setTimeout(function () {
      if (settled) return
      settled = true
      try {
        if (ctrl) ctrl.abort()
      } catch (e2) {}
    }, FETCH_TIMEOUT)

    fetch(API, opts)
      .then(function (r) {
        return r && r.ok ? r.json() : null
      })
      .then(function (d) {
        if (settled) return
        settled = true
        clearTimeout(timer)
        var list = d && String(d.code) === '00000' && d.data && Array.isArray(d.data.list) ? d.data.list : null
        if (list && list.length) applyRoles(list)
      })
      .catch(function () {
        if (settled) return
        settled = true
        clearTimeout(timer)
        /* 静默降级：保留硬编码卡片与 ./Home.html */
      })
  }

  /* 投放参数（px/ch/l/utm_*）要跟着卡片与发送一起带进 Chat，否则广告归因断链 */
  function withQuery(url) {
    var q = (window.location.search || '').replace(/^\?/, '')
    if (!q) return url
    var kept = q.split('&').filter(function (kv) {
      var k = kv.split('=')[0]
      return k && k !== 'msg'
    }).join('&')
    return kept ? url + (url.indexOf('?') > -1 ? '&' : '?') + kept : url
  }

  function bindChat() {
    var form = document.getElementById('chatForm')
    var input = document.getElementById('chatMsg')
    if (!form || !input) return

    function go() {
      var text = trimInput(input.value)
      if (!text) {
        try { input.focus() } catch (e) {}
        return
      }
      window.location.href = withQuery('./Chat.html?id=home-' + firstRoleId) + '&msg=' + encodeURIComponent(text)
    }

    form.addEventListener('submit', function (ev) {
      if (ev && ev.preventDefault) ev.preventDefault()
      go()
    })

    /* Enter：阻止原生提交，统一走 go()，避免重复跳转 */
    input.addEventListener('keydown', function (ev) {
      if (ev.key === 'Enter' && !ev.isComposing) {
        if (ev.preventDefault) ev.preventDefault()
        go()
      }
    })
  }

  function init() {
    bindChat()
    loadCharacters()
  }

  if (document.readyState === 'loading') {
    document.addEventListener('DOMContentLoaded', init)
  } else {
    init()
  }
})()
