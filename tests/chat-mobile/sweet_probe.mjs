import { createRequire } from 'node:module'
const rq = createRequire('D:/ever/douyin/_clone_probe/drv/')
const { chromium } = rq('playwright-core')

const sites = [
  ['sugus', 'http://172.81.98.55/ai/Home.html'],
  ['kiss', 'https://kisss.ai/ai/Home.html'],
]
const b = await chromium.launch({ executablePath: 'C:/Users/a1033/AppData/Local/ms-playwright/chromium-1228/chrome-win64/chrome.exe', headless: true })
for (const [name, url] of sites) {
  const ctx = await b.newContext({ viewport: { width: 390, height: 844 }, serviceWorkers: 'block' })
  await ctx.addInitScript(() => { try { localStorage.setItem('live_access_token', 'test-token') } catch (e) {} })
  const p = await ctx.newPage()
  const bad = []
  p.on('response', r => { if (r.status() >= 400) bad.push(r.status() + ' ' + r.url()) })
  await p.route('**/api/vip/status**', r => r.fulfill({ status: 200, contentType: 'application/json', body: '{"code":"00000","data":{"is_vip":0}}' }))
  await p.goto(url, { waitUntil: 'domcontentloaded', timeout: 60000 })
  await p.waitForTimeout(5000)
  const later = p.locator('text=Maybe later').first()
  if (await later.count()) await later.click({ timeout: 3000 }).catch(() => {})
  const tab = p.getByText('Sweet', { exact: true }).first()
  if (await tab.count()) await tab.click({ timeout: 5000 }).catch(() => {})
  await p.waitForTimeout(3000)
  const data = await p.evaluate(() => {
    const vis = Array.from(document.querySelectorAll('a')).filter(a => a.offsetParent && /Chat\.html/.test(a.getAttribute('href') || ''))
    return vis.map(a => {
      const img = a.querySelector('img')
      const txt = (a.textContent || '').replace(/\s+/g, ' ').trim().slice(0, 30)
      return { txt, img: img ? img.getAttribute('src') : null, ok: img ? img.naturalWidth > 0 : false }
    })
  })
  console.log(name, 'cards=' + data.length)
  data.forEach(d => console.log('   ', d.ok ? 'OK ' : 'BAD', d.txt, (d.img || '').slice(-46)))
  console.log('   http_err', bad.slice(0, 6))
  const sec = await p.$('#privateShelf')
  if (sec) await sec.scrollIntoViewIfNeeded()
  await p.waitForTimeout(2000)
  await p.screenshot({ path: 'tests/chat-mobile/shots/sweet_private_' + name + '.png' })
  await ctx.close()
}
await b.close()
