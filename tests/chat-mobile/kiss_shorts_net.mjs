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
const reqs = []
page.on('response', async r => {
  const u = r.url()
  if (u.includes('/api/') && !u.includes('site/visit')) {
    let snip = ''
    try { snip = (await r.text()).slice(0, 220) } catch (e) {}
    reqs.push({ status: r.status(), url: u.replace(BASE, '').slice(0, 90), snip })
  }
})
await page.goto(BASE + '/shorts.html', { waitUntil: 'domcontentloaded', timeout: 60000 })
await page.waitForTimeout(9000)
console.log('REQS', JSON.stringify(reqs, null, 1).slice(0, 2400))

// 找 shorts 渲染容器与模板
const dom = await page.evaluate(() => {
  const cands = ['#shorts-list', '#short-list', '.shorts-wrap', '#feed', '.swiper-wrapper', '.feed-list']
  const out = {}
  cands.forEach(s => { const e = document.querySelector(s); if (e) out[s] = { children: e.children.length, html: e.innerHTML.slice(0, 120) } })
  const scripts = Array.from(document.scripts).map(s => s.src).filter(Boolean).map(s => s.replace(location.origin, '').slice(-50))
  return { out, scripts }
})
console.log('DOM', JSON.stringify(dom).slice(0, 1500))
await browser.close()
