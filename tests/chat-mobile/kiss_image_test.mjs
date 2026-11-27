import { createRequire } from 'node:module'
const require = createRequire('D:/ever/douyin/_clone_probe/drv/')
const { chromium } = require('playwright-core')

const TOKEN = process.argv[2]
const BASE = 'https://kisss.ai/ai'
const browser = await chromium.launch({
  executablePath: 'C:/Users/a1033/AppData/Local/ms-playwright/chromium-1228/chrome-win64/chrome.exe',
  headless: true,
})
const ctx = await browser.newContext({ viewport: { width: 1440, height: 900 }, serviceWorkers: 'block', ignoreHTTPSErrors: true })
await ctx.addInitScript(t => { try { localStorage.setItem('live_access_token', t) } catch (e) {} }, TOKEN)
const page = await ctx.newPage()
const reqs = [], errs = []
page.on('console', m => { if (m.type() === 'error') errs.push(m.text().slice(0, 160)) })
page.on('pageerror', e => errs.push('PAGEERR ' + String(e).slice(0, 160)))
page.on('response', async r => {
  const u = r.url()
  if (u.includes('/api/') && !/site\/visit|track\/collect|site\/config|channelType|registerConfig/.test(u)) {
    let s = ''
    try { s = (await r.text()).slice(0, 260) } catch (e) {}
    reqs.push({ st: r.status(), u: u.replace(BASE, '').slice(0, 60), s })
  }
})

await page.goto(BASE + '/Image.html', { waitUntil: 'domcontentloaded', timeout: 60000 })
await page.waitForTimeout(4000)
await page.locator('text=Maybe later').first().click({ timeout: 4000 }).catch(() => {})
await page.waitForTimeout(1200)
const ui = await page.evaluate(() => {
  const btns = Array.from(document.querySelectorAll('button')).filter(b => b.offsetParent).map(b => (b.textContent || '').trim()).filter(Boolean)
  const ta = document.querySelector('textarea')
  return { btns: btns.slice(0, 14), hasTextarea: !!ta, balance: (document.body.innerText.match(/(\d[\d,]*)\s*(tokens?)/i) || [])[0] || null }
})
console.log('UI', JSON.stringify(ui))

// 填 prompt 并点生成
const ta = page.locator('textarea').first()
if (await ta.count()) await ta.fill('a woman in red dress walking on beach, cinematic').catch(() => {})
const genBtn = page.locator('text=Generate Video').first()
if (await genBtn.count()) await genBtn.click({ timeout: 5000 }).catch(() => {})
await page.waitForTimeout(9000)
await page.screenshot({ path: 'D:/ever/douyin/douyin/tests/chat-mobile/shots/kiss_image_login.png' })
console.log('REQS', JSON.stringify(reqs.slice(0, 8)).slice(0, 1800))
console.log('ERRS', JSON.stringify(errs.slice(0, 6)))
await browser.close()
