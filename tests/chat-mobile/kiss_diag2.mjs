import { createRequire } from 'node:module'
const require = createRequire('D:/ever/douyin/_clone_probe/drv/')
const { chromium } = require('playwright-core')

const BASE = 'https://kisss.ai/ai'
const browser = await chromium.launch({
  executablePath: 'C:/Users/a1033/AppData/Local/ms-playwright/chromium-1228/chrome-win64/chrome.exe',
  headless: true,
})
const ctx = await browser.newContext({ viewport: { width: 390, height: 844 }, serviceWorkers: 'block', ignoreHTTPSErrors: true })
const page = await ctx.newPage()
const errs = [], reqs = []
page.on('console', m => { if (m.type() === 'error') errs.push(m.text().slice(0, 160)) })
page.on('pageerror', e => errs.push('PAGEERR ' + String(e).slice(0, 160)))
page.on('response', async r => {
  const u = r.url()
  if (u.includes('/api/') && !/site\/visit|track\/collect|site\/config/.test(u)) {
    let s = ''
    try { s = (await r.text()).slice(0, 180) } catch (e) {}
    reqs.push({ st: r.status(), u: u.replace(BASE, '').slice(0, 70), s })
  }
})

// Image 页
await page.goto(BASE + '/Image.html', { waitUntil: 'domcontentloaded', timeout: 60000 })
await page.waitForTimeout(6000)
const imgInfo = await page.evaluate(() => {
  const btn = Array.from(document.querySelectorAll('button, a, div')).find(e => /generate|create/i.test(e.textContent || '') && e.offsetParent && (e.textContent || '').trim().length < 30)
  return { btnText: btn ? btn.textContent.trim() : null, hasPrompt: !!document.querySelector('textarea, input[type=text]') }
})
if (imgInfo.btnText) {
  await page.locator(`text=${imgInfo.btnText}`).first().click({ timeout: 5000 }).catch(() => {})
  await page.waitForTimeout(5000)
}
await page.screenshot({ path: 'D:/ever/douyin/douyin/tests/chat-mobile/shots/kiss_image.png', fullPage: false })
console.log('IMAGE', JSON.stringify(imgInfo))
console.log('IMAGE_REQS', JSON.stringify(reqs.slice(0, 6)))
console.log('IMAGE_ERR', JSON.stringify(errs.slice(0, 6)))

// Login modal
reqs.length = 0; errs.length = 0
await page.goto(BASE + '/Home.html', { waitUntil: 'domcontentloaded', timeout: 60000 })
await page.waitForTimeout(4000)
await page.locator('text=Login').first().click({ timeout: 5000 }).catch(() => {})
await page.waitForTimeout(3000)
const modal = await page.evaluate(() => {
  const fixed = Array.from(document.querySelectorAll('div')).filter(d => {
    const cs = getComputedStyle(d)
    return cs.position === 'fixed' && cs.zIndex && +cs.zIndex > 50 && d.offsetHeight > 200
  })
  const top = fixed[fixed.length - 1]
  if (!top) return { found: false }
  const imgs = Array.from(top.querySelectorAll('img')).map(i => ({ src: i.getAttribute('src'), w: i.naturalWidth, h: i.naturalHeight }))
  return { found: true, imgs, text: (top.innerText || '').slice(0, 60) }
})
await page.screenshot({ path: 'D:/ever/douyin/douyin/tests/chat-mobile/shots/kiss_login.png' })
console.log('LOGIN', JSON.stringify(modal).slice(0, 800))
console.log('LOGIN_ERR', JSON.stringify(errs.slice(0, 5)))

await browser.close()
