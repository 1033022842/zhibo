/* Slow-catalog regression: verified short profile text must survive a late
 * home-catalog repaint that carries the raw structured (Appearance:) description.
 * Run: node tests/chat-role-alias/persona_description_race.cjs
 */
'use strict'

const http = require('http')
const fs = require('fs')
const path = require('path')
const { chromium } = require('D:/ever/douyin/_clone_probe/drv/node_modules/playwright-core')

const ROOT = path.resolve(__dirname, '../../ai-girl-malaysia.com')
const CHROME = 'C:/Users/a1033/AppData/Local/ms-playwright/chromium-1228/chrome-win64/chrome.exe'
const SHORT = 'A powerful digital host in a red suit, signing documents.'
const RAW_CATALOG = 'Appearance:\nLong dark hair, red suit, signing documents.\n\nPersonality:\nControlled.'
const SCENARIO = 'Victoria has kept you waiting forty minutes past the signing. She does not apologize.'
const MIME = {
  '.html': 'text/html; charset=utf-8', '.js': 'application/javascript; charset=utf-8',
  '.css': 'text/css; charset=utf-8', '.json': 'application/json; charset=utf-8',
  '.jpg': 'image/jpeg', '.jpeg': 'image/jpeg', '.png': 'image/png', '.webp': 'image/webp',
  '.svg': 'image/svg+xml', '.mp4': 'video/mp4', '.woff2': 'font/woff2'
}

function catalog() {
  return [{
    id: 135, name: 'Victoria', age: '31',
    tagline: 'A powerful digital host in a red suit',
    description: RAW_CATALOG,
    cover_url: '/assets/v1.jpg', preview_url: '', loop_url: '/assets/v1.mp4',
    tags: ['digital host'], section: '', link_url: './Chat.html?id=home-159',
    is_adult: 1, category: 'girls'
  }]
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

;(async () => {
  const srv = await startServer()
  const base = 'http://127.0.0.1:' + srv.address().port
  const browser = await chromium.launch({ executablePath: CHROME, headless: true })
  try {
    const page = await browser.newPage()
    const errors = []
    page.on('pageerror', e => errors.push(String(e.message)))

    await page.route('**/api/**', async route => {
      const u = new URL(route.request().url())
      let body
      if (u.pathname === '/api/v1/home/characters') {
        // Deliberately arrive after profile-scenario has painted the verified short text.
        await new Promise(r => setTimeout(r, 1800))
        body = { code: '00000', data: { list: u.searchParams.get('category') === 'girls' ? catalog() : [] } }
      } else if (u.pathname === '/api/live/personaProfile') {
        body = {
          code: '00000',
          data: u.searchParams.get('role_key') === 'home-159' ? {
            name: 'Victoria', age: '31', ethnicity: 'European', hobbies: 'contracts, red ink',
            relationship: 'your client', personality: 'controlled', description: SHORT,
            scenario: SCENARIO, cover: '/assets/v1.jpg', loop_url: '/assets/v1.mp4'
          } : { name: '', description: '', scenario: '' }
        }
      } else if (u.pathname === '/api/live/chatGifts') {
        body = { code: '00000', data: { enabled: false, gifts: [] } }
      } else {
        body = { code: '00000', data: { list: [] } }
      }
      await route.fulfill({ status: 200, contentType: 'application/json', body: JSON.stringify(body) })
    })

    await page.addInitScript(() => {
      try { HTMLDialogElement.prototype.showModal = function () {} } catch (e) {}
      document.addEventListener('DOMContentLoaded', () => {
        const st = document.createElement('style')
        st.textContent = '#live-login-dialog{display:none!important}'
        document.head.appendChild(st)
      })
      // No image here: the late catalog must force a full paintPersona(info) repaint.
      localStorage.setItem('pageList', JSON.stringify([{
        id: 'home-159', title: 'Victoria', image: '', description: 'A powerful digital host',
        time: '12:00', age: '31', hobbies: '', occupation: '', relationship: '', body: '',
        ethnicity: '', messageList: []
      }]))
    })

    await page.goto(base + '/Chat.html?id=home-159', { waitUntil: 'domcontentloaded' })
    await page.waitForFunction(() => {
      const s = document.getElementById('fy-scenario-t')
      return s && /forty minutes past the signing/.test(s.textContent || '')
    }, null, { timeout: 15000 })
    const shortBefore = (await page.locator('#infomation').textContent()).trim()
    if (shortBefore !== SHORT) throw new Error('verified short description missing before catalog: ' + shortBefore)

    // The cover URL only exists in the delayed catalog, so this proves its paint ran.
    await page.waitForFunction(() => {
      const img = document.getElementById('chat-img')
      return img && /v1\.jpg/.test(img.getAttribute('src') || '')
    }, null, { timeout: 8000 }).catch(async e => {
      const st = await page.evaluate(() => ({
        img: document.getElementById('chat-img') && document.getElementById('chat-img').getAttribute('src'),
        info: document.getElementById('infomation') && document.getElementById('infomation').textContent,
        name: document.getElementById('chat-name') && document.getElementById('chat-name').textContent,
        trace: (window.__chatTrace || []).slice(-8),
        hasRole: !!(window.__homeRoleFor && window.__homeRoleFor('home-159'))
      }))
      throw new Error('catalog repaint missing: ' + JSON.stringify(st) + ' / ' + e.message)
    })
    await page.waitForTimeout(400)

    const after = (await page.locator('#infomation').textContent()).trim()
    if (/Appearance\s*:/i.test(after)) throw new Error('late catalog leaked raw Appearance: ' + after)
    if (after !== SHORT) throw new Error('late catalog replaced verified short text: ' + after)
    console.log(JSON.stringify({ ok: true, shortBefore, after, errors }, null, 2))
  } finally {
    await browser.close()
    srv.close()
  }
})().catch(e => { console.error(e.stack || e); process.exit(1) })
