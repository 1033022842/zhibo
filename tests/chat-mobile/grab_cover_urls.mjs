import { createRequire } from 'node:module'
const rq = createRequire('D:/ever/douyin/_clone_probe/drv/')
const { chromium } = rq('playwright-core')
const b = await chromium.launch({ executablePath: 'C:/Users/a1033/AppData/Local/ms-playwright/chromium-1228/chrome-win64/chrome.exe', headless: true })
const ctx = await b.newContext({ viewport: { width: 390, height: 844 }, serviceWorkers: 'block' })
const p = await ctx.newPage()
await p.goto('https://kisss.ai/ai/Home.html', { waitUntil: 'domcontentloaded', timeout: 60000 })
await p.waitForTimeout(6000)
const out = await p.evaluate(() => {
  const pick = (kw) => {
    const a = Array.from(document.querySelectorAll('a[href*="Chat.html"]')).find(x => (x.textContent || '').includes(kw))
    const im = a && a.querySelector('img')
    return im ? im.currentSrc || im.src : null
  }
  return { tessa: pick('Tessa'), brooke: pick('Brooke'), paige: pick('Paige'), alexandra: pick('Alexandra') }
})
console.log(JSON.stringify(out, null, 1))
await b.close()
