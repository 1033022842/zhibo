// 线上验证：点 chat 直接进 home-99 时，遮罩期间不得露出非 Chelsea 的角色，最终必须停在 Chelsea
// 用法: node tests/chat-mobile/persona_flicker_live.mjs [站点...]
import { createRequire } from 'node:module'
const require = createRequire('D:/ever/douyin/_clone_probe/drv/')
const { chromium } = require('playwright-core')

const SITES = process.argv.slice(2).length
  ? process.argv.slice(2)
  : ['https://www.sugus.ai', 'https://heygirl.live', 'https://kelymi.autos', 'https://kisss.ai']

const CHROME = process.env.CHROME_BIN || 'C:/Users/a1033/AppData/Local/ms-playwright/chromium-1228/chrome-win64/chrome.exe'
const WATCH = 16000

const out = []
for (const site of SITES) {
  const browser = await chromium.launch({ executablePath: CHROME, headless: true })
  const page = await browser.newPage({ viewport: { width: 1440, height: 900 } })
  const t0 = Date.now()
  const seen = []
  await page.exposeFunction('__tick', (s) => seen.push({ t: Date.now() - t0, ...s }))
  await page.addInitScript(() => {
    let last = ''
    setInterval(() => {
      const el = document.querySelector('#chat-name')
      const name = el ? el.textContent.trim() : ''
      const masked = document.documentElement.classList.contains('fy-await-name')
      const vis = el ? getComputedStyle(el).visibility : ''
      const img = (document.querySelector('#chat-img') || {}).src || ''
      const key = `${name}|${masked}|${vis}|${img}`
      if (key !== last) {
        last = key
        window.__tick({ name, masked, vis, img: img.split('?')[0].split('/').slice(-2).join('/') })
      }
    }, 100)
  })
  await page.goto(`${site}/ai/Chat.html?id=home-99`, { waitUntil: 'domcontentloaded', timeout: 60000 }).catch(() => {})
  await page.waitForTimeout(WATCH)
  const finalName = await page.evaluate(() => (document.querySelector('#chat-name') || {}).textContent?.trim() || '')
  await browser.close()

  // 可见（未遮罩且 visibility 不是 hidden）的窗口里出现过的名字
  const visibleNames = [...new Set(seen.filter((s) => !s.masked && s.vis !== 'hidden' && s.name).map((s) => s.name))]
  const leaked = visibleNames.filter((n) => n.toLowerCase() !== 'chelsea')
  const ok = finalName.toLowerCase() === 'chelsea' && leaked.length === 0
  out.push({ site, ok, finalName, leaked, seen })
  console.log(`${ok ? 'PASS' : 'FAIL'} ${site} final=${finalName || '(空)'} leaked=${JSON.stringify(leaked)}`)
  console.log('   ' + seen.map((s) => `${s.t}ms:${s.name || '-'}${s.masked ? '(mask)' : ''}${s.vis === 'hidden' ? '(hidden)' : ''}`).join('  '))
}

console.log(out.every((o) => o.ok) ? 'ALL PASS' : 'HAS FAIL')
