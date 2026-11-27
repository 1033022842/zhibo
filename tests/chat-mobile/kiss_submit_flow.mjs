import { createRequire } from 'node:module'
const require = createRequire('D:/ever/douyin/_clone_probe/drv/')
const { chromium } = require('playwright-core')

const TOKEN = process.argv[2]
const BASE = process.argv[3] || 'https://kisss.ai/ai'
const browser = await chromium.launch({
  executablePath: 'C:/Users/a1033/AppData/Local/ms-playwright/chromium-1228/chrome-win64/chrome.exe',
  headless: true,
})
const ctx = await browser.newContext({ viewport: { width: 1440, height: 900 }, serviceWorkers: 'block', ignoreHTTPSErrors: true })
await ctx.addInitScript(t => { try { localStorage.setItem('live_access_token', t) } catch (e) {} }, TOKEN)
const page = await ctx.newPage()
const reqs = [], dialogs = []
page.on('dialog', async d => { dialogs.push(d.message().slice(0, 80)); await d.accept() })
page.on('response', async r => {
  const u = r.url()
  if (u.includes('/customVideo/submit')) {
    let s = ''
    try { s = (await r.text()).slice(0, 220) } catch (e) {}
    reqs.push({ st: r.status(), s })
  }
})

await page.goto(BASE + '/Image.html?z=cv9', { waitUntil: 'domcontentloaded', timeout: 60000 })
await page.waitForTimeout(4500)
await page.locator('text=Maybe later').first().click({ timeout: 3000 }).catch(() => {})
await page.locator('.cg-close').first().click({ timeout: 2500 }).catch(() => {})
await page.waitForTimeout(800)

// 上传 1x1 png
await page.setInputFiles('input[type=file]', 'D:/ever/douyin/douyin/ai-girl-malaysia.com/sugus-wordmark.png').catch(e => console.log('UPLOAD_ERR', String(e).slice(0, 60)))
await page.waitForTimeout(2500)

const picked = await page.evaluate(() => {
  const cards = Array.from(document.querySelectorAll('[data-style],[data-preset],.cv-style,.cv-preset'))
  if (cards.length) { cards[0].click(); return 'card:' + cards.length }
  const b = Array.from(document.querySelectorAll('button')).find(x => /Video|Style/.test(x.textContent || '') && x.offsetParent)
  return 'none'
})
await page.waitForTimeout(600)
await page.evaluate(() => { const el = document.getElementById('cvPolicy'); if (el) { el.checked = true; el.dispatchEvent(new Event('change', { bubbles: true })) } })
await page.waitForTimeout(400)

const btn = page.locator('#cvSubmit').first()
const label = await btn.count() ? (await btn.textContent()) || '' : ''
console.log('PREP', JSON.stringify({ picked, btn: label.trim().slice(0, 24) }))
if (await btn.count()) await btn.click({ timeout: 8000, force: true }).catch(e => console.log('CLICK_ERR', String(e).slice(0, 70)))
await page.waitForTimeout(9000)

const after = await page.evaluate(() => {
  const t = document.body.innerText.replace(/\n+/g, ' | ')
  return { toastish: t.slice(0, 220), myWorks: document.body.innerText.includes('My Works') }
})
console.log('AFTER', JSON.stringify(after).slice(0, 400))
console.log('SUBMITS', JSON.stringify(reqs.slice(0, 4)).slice(0, 900))
console.log('DIALOGS', JSON.stringify(dialogs))
await page.screenshot({ path: 'D:/ever/douyin/douyin/tests/chat-mobile/shots/kiss_submit_flow.png' })
await browser.close()
