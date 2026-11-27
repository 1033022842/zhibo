/* Deterministic Chat profile regression for home-N link_url aliases.
 * Serves the real ai-girl-malaysia.com static files and mocks only /api/**.
 * Run: node tests/chat-role-alias/role_alias_fixture.cjs
 */
'use strict'

const http = require('http')
const fs = require('fs')
const path = require('path')
const { chromium } = require('D:/ever/douyin/_clone_probe/drv/node_modules/playwright-core')

const ROOT = path.resolve(__dirname, '../../ai-girl-malaysia.com')
const CHROME = 'C:/Users/a1033/AppData/Local/ms-playwright/chromium-1228/chrome-win64/chrome.exe'
const MIME = {
  '.html': 'text/html; charset=utf-8', '.js': 'application/javascript; charset=utf-8',
  '.css': 'text/css; charset=utf-8', '.json': 'application/json; charset=utf-8',
  '.jpg': 'image/jpeg', '.jpeg': 'image/jpeg', '.png': 'image/png', '.webp': 'image/webp',
  '.svg': 'image/svg+xml', '.mp4': 'video/mp4', '.woff2': 'font/woff2'
}

const VICTORIA_SCENARIO = 'Victoria has kept you waiting forty minutes past the signing. She does not apologize. She slides the folder across the table, keeps one hand flat on it, and waits for you to sit.'
const CHELSEA_SCENARIO = 'Chelsea pulls you into the walk-in closet and closes the door behind you. The purple lace catches the warm light; she is not in a hurry.'

function catalog() {
  const row = (id, name, link, tagline, description) => ({
    id, name, age: '27', tagline, description,
    cover_url: '/assets/v1.jpg', preview_url: '', loop_url: '/assets/v1.mp4',
    tags: ['digital host'], section: '', link_url: link, is_adult: 1, category: 'girls'
  })
  return [
    row(88, 'Alexandra', './Chat.html?id=home-130', 'A formal digital host', 'Appearance:\nNavy suit.'),
    row(99, 'Chelsea', './Chat.html?id=home-137', 'A purple-lace digital host', 'Appearance:\nPurple lace.'),
    row(130, 'Sloane', './Chat.html?id=home-155', 'A cool digital host', 'Appearance:\nAthletic lines.'),
    row(135, 'Victoria', './Chat.html?id=home-159', 'A powerful digital host in a red suit',
      'Appearance:\nLong dark hair, red suit, signing documents.\n\nPersonality:\nControlled.'),
    row(54, 'Rita', './Chat.html?id=home-54', 'An old-guard digital host',
      'Appearance:\nSilver dress.\n\nPersonality:\nDirect.')
  ]
}

function profile(roleKey) {
  if (roleKey === 'home-159') {
    return {
      name: 'Victoria', age: '31', ethnicity: 'European', hobbies: 'contracts, red ink',
      relationship: 'your client', personality: 'controlled',
      description: 'A powerful digital host in a red suit, signing documents.',
      scenario: VICTORIA_SCENARIO, cover: '/assets/v1.jpg', loop_url: '/assets/v1.mp4'
    }
  }
  if (roleKey === 'home-99') {
    return {
      name: 'Chelsea', age: '26', ethnicity: 'American', hobbies: 'lingerie, closets',
      relationship: 'your girlfriend', personality: 'playful',
      description: 'A purple-lace digital host in the walk-in closet.',
      scenario: CHELSEA_SCENARIO, cover: '/assets/v11.jpg', loop_url: '/assets/v11.mp4'
    }
  }
  if (roleKey === 'home-54') {
    return {
      name: 'Rita', age: '29', ethnicity: 'Italian', hobbies: 'silver, direct answers',
      relationship: 'an old friend', personality: 'direct',
      description: 'An old-guard digital host in a silver dress.',
      scenario: 'Rita does not wait for the waiter. She orders for both of you and keeps her eyes on the door.',
      cover: '/assets/v54.jpg', loop_url: '/assets/v54.mp4'
    }
  }
  return { name: '', age: '', ethnicity: '', hobbies: '', relationship: '', description: '', scenario: '' }
}

function gifts(roleKey) {
  const one = (id, name, price) => ({ id, gift_key: 'g' + id, name, icon: '/assets/v1.jpg', price })
  if (roleKey === 'home-159') return { enabled: true, gifts: [one(1, 'Red Rose', 20), one(2, 'Champagne', 50)] }
  if (roleKey === 'home-99') return { enabled: true, gifts: [one(3, 'Silk Ribbon', 30)] }
  return { enabled: false, gifts: [] }
}

function startServer() {
  return new Promise(resolve => {
    const srv = http.createServer((req, res) => {
      let p = decodeURIComponent((req.url || '/').split('?')[0])
      if (p === '/') p = '/Chat.html'
      const file = path.join(ROOT, p)
      if (!file.startsWith(ROOT) || !fs.existsSync(file) || fs.statSync(file).isDirectory()) {
        res.writeHead(404); res.end('not found'); return
      }
      res.writeHead(200, { 'Content-Type': MIME[path.extname(file).toLowerCase()] || 'application/octet-stream' })
      fs.createReadStream(file).pipe(res)
    })
    srv.listen(0, '127.0.0.1', () => resolve(srv))
  })
}

async function installMocks(page) {
  await page.route('**/api/**', async route => {
    const u = new URL(route.request().url())
    let body
    if (u.pathname === '/api/v1/home/characters') {
      const cat = u.searchParams.get('category')
      body = { code: '00000', data: { list: cat === 'girls' ? catalog() : [] } }
    } else if (u.pathname === '/api/live/personaProfile') {
      body = { code: '00000', data: profile(u.searchParams.get('role_key') || '') }
    } else if (u.pathname === '/api/live/chatGifts') {
      body = { code: '00000', data: gifts(u.searchParams.get('role_key') || '') }
    } else {
      body = { code: '00000', data: { list: [] } }
    }
    await route.fulfill({ status: 200, contentType: 'application/json', body: JSON.stringify(body) })
  })
}

async function boot(page, base, id) {
  await page.goto(base + '/Chat.html?id=' + encodeURIComponent(id), { waitUntil: 'domcontentloaded' })
  await page.waitForFunction(() => {
    const h = document.getElementById('chat-name')
    return h && h.textContent.trim() && h.textContent.trim() !== 'Priya'
  }, null, { timeout: 15000 })
  await page.waitForTimeout(1200)
}

;(async () => {
  const srv = await startServer()
  const base = 'http://127.0.0.1:' + srv.address().port
  const browser = await chromium.launch({ executablePath: CHROME, headless: true })
  const errors = []
  try {
    const page = await browser.newPage()
    page.on('pageerror', e => errors.push(String(e.message)))
    await installMocks(page)
    await page.addInitScript(() => {
      // Read-only fixture: keep the sign-in gateway from covering the profile controls.
      try { HTMLDialogElement.prototype.showModal = function () {} } catch (e) {}
      document.addEventListener('DOMContentLoaded', () => {
        const st = document.createElement('style')
        st.textContent = '#live-login-dialog{display:none!important}'
        document.head.appendChild(st)
      })
      localStorage.setItem('pageList', JSON.stringify([{
        id: 'home-159', title: 'Victoria', image: '/assets/v1.jpg',
        description: 'A powerful digital host in a red suit', time: '12:00',
        age: '31', hobbies: '', occupation: '', relationship: '', body: '', ethnicity: '', messageList: []
      }]))
    })
    await boot(page, base, 'home-159')

    const alias = await page.evaluate(() => ({
      victoria: window.__homeRoleFor && window.__homeRoleFor('home-159') && window.__homeRoleFor('home-159').role.name,
      sloane: window.__homeRoleFor && window.__homeRoleFor('home-130') && window.__homeRoleFor('home-130').role.name,
      chelseaAlias: window.__homeRoleFor && window.__homeRoleFor('home-137') && window.__homeRoleFor('home-137').role.name
    }))
    if (alias.victoria !== 'Victoria') throw new Error('home-159 alias did not resolve Victoria: ' + JSON.stringify(alias))
    if (alias.sloane !== 'Sloane') throw new Error('home-130 must stay Sloane, got ' + alias.sloane)
    if (alias.chelseaAlias !== 'Chelsea') throw new Error('home-137 alias did not resolve Chelsea: ' + alias.chelseaAlias)

    const name = (await page.locator('#chat-name').textContent()).trim()
    if (name !== 'Victoria') throw new Error('header shows ' + name)
    const scen = (await page.locator('#fy-scenario-t').textContent()).trim()
    if (scen !== VICTORIA_SCENARIO) throw new Error('scenario mismatch: ' + scen.slice(0, 80))
    await page.waitForFunction(() => !/Appearance\s*:/i.test(document.getElementById('infomation').textContent || ''), null, { timeout: 8000 })
    const info = (await page.locator('#infomation').textContent()).trim()
    if (/Appearance\s*:/i.test(info)) throw new Error('raw Appearance leaked into #infomation')

    const giftVisible = await page.locator('#cg-gift-btn').evaluate(el => getComputedStyle(el).display !== 'none')
    if (!giftVisible) throw new Error('gift button hidden for Victoria')
    await page.locator('#cg-gift-btn').click()
    const giftCount = await page.locator('#cg-panel .cg-item').count()
    if (giftCount !== 2) throw new Error('gift panel items ' + giftCount)
    await page.evaluate(() => { const x = document.querySelector('#cg-panel [data-close]'); if (x) x.click() })
    await page.waitForFunction(() => !document.getElementById('cg-panel'), null, { timeout: 5000 })

    const dots = await page.locator('#pfp-carousel .carousel-dots .dot').count()
    if (dots !== 2) throw new Error('expected exactly 2 dots, got ' + dots)
    // A. 动图自动播放（loop8 起）：用户什么都不点，video 也应已挂上 loop src
    //    （playVideo 会设 preload=auto / src / load()；headless 解码不可靠，只断言 src 已挂）
    await page.waitForFunction(() => {
      const v = document.querySelector('#pfp-carousel .fy-pfp-loop')
      return v && /v1\.mp4/.test(v.getAttribute('src') || '')
    }, null, { timeout: 6000 })

    // 自动播放意味着进页就是 video 模式：箭头往返按「状态是否切换」判断，
    // 不能再假设起点一定是人设图。
    const videoModeOn = () => page.evaluate(() => !!document.querySelector('#pfp-carousel .carousel-item.fy-mode-video'))
    for (let round = 0; round < 3; round++) {
      const before = await videoModeOn()
      await page.locator('#nextBtn').click()
      await page.waitForFunction(b => (!!document.querySelector('#pfp-carousel .carousel-item.fy-mode-video')) !== b, before, { timeout: 5000 })
      const inVideo = await videoModeOn()
      if (inVideo) {
        const src = await page.locator('#pfp-carousel .fy-pfp-loop').getAttribute('data-src')
        if (!src || !/v1\.mp4/.test(src)) throw new Error('motion src missing: ' + src)
      }
      await page.locator('#prevBtn').click()
      await page.waitForFunction(b => (!!document.querySelector('#pfp-carousel .carousel-item.fy-mode-video')) !== b, inVideo, { timeout: 5000 })
    }

    // Same-page SPA switch to Chelsea: scenario/name/gifts must all move together.
    await page.evaluate(() => {
      const a = document.createElement('a')
      a.className = 'chat-obj'; a.setAttribute('data-id', 'home-99'); a.href = 'javascript:void 0'
      a.textContent = 'Chelsea'; a.id = 'fixture-chelsea'
      document.getElementById('message-list').appendChild(a)
      a.click()
    })
    await page.waitForFunction(() => {
      const h = document.getElementById('chat-name')
      const s = document.getElementById('fy-scenario-t')
      return h && h.textContent.trim() === 'Chelsea' && s && /walk-in closet/i.test(s.textContent)
    }, null, { timeout: 10000 })
    const chelseaGifts = await page.locator('#cg-gift-btn').evaluate(el => getComputedStyle(el).display !== 'none')
    if (!chelseaGifts) throw new Error('gift button hidden after switching to Chelsea')
    if (await page.locator('#fy-scenario-t').textContent().then(t => /Victoria has kept you waiting/.test(t))) {
      throw new Error('Victoria scenario survived the switch to Chelsea')
    }
    await page.waitForTimeout(300)
    const chelseaInfo = (await page.locator('#infomation').textContent()).trim()
    if (/Victoria|signing documents|Appearance\s*:/i.test(chelseaInfo)) {
      throw new Error('Victoria short bio survived the switch to Chelsea: ' + chelseaInfo)
    }
    // 换到 Chelsea：Victoria 的动图/封面不许残留。
    // Chelsea 自己也会自动播 v11.mp4，所以只校验旧角色的资源没跟着过来，不要求停在人设图。
    await page.waitForFunction(() => {
      const v = document.querySelector('#pfp-carousel .fy-pfp-loop')
      return !v || !/v1\.mp4/.test(v.getAttribute('data-src') || '')
    }, null, { timeout: 5000 })

    // Old role Rita, same page: no Victoria/Chelsea copy may survive.
    await page.evaluate(() => {
      const a = document.createElement('a')
      a.className = 'chat-obj'; a.setAttribute('data-id', 'home-54'); a.href = 'javascript:void 0'
      a.textContent = 'Rita'
      document.getElementById('message-list').appendChild(a)
      a.click()
    })
    await page.waitForFunction(() => {
      const h = document.getElementById('chat-name')
      const s = document.getElementById('fy-scenario-t')
      return h && h.textContent.trim() === 'Rita' && s && /Rita does not wait/.test(s.textContent)
    }, null, { timeout: 10000 })
    if (await page.locator('#fy-scenario-t').textContent().then(t => /Victoria|Chelsea/.test(t))) {
      throw new Error('old role copy survived the switch to Rita')
    }
    await page.waitForTimeout(300)
    const ritaInfo = (await page.locator('#infomation').textContent()).trim()
    if (/Victoria|Chelsea|signing documents|walk-in closet|Appearance\s*:/i.test(ritaInfo)) {
      throw new Error('old short bio survived the switch to Rita: ' + ritaInfo)
    }

    console.log(JSON.stringify({ ok: true, alias, name, scenario: scen.slice(0, 40), giftCount, dots, errors }, null, 2))
  } finally {
    await browser.close()
    srv.close()
  }
})().catch(e => { console.error(e.stack || e); process.exit(1) })
