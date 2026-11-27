// 本地 file:// 兜底验证：接口全部失败时，头部/右栏不得残留模板默认角色 Priya
import { createRequire } from 'node:module'
const require = createRequire('D:/ever/douyin/_clone_probe/drv/')
const { chromium } = require('playwright-core')

const CHROME = process.env.CHROME_BIN || 'C:/Users/a1033/AppData/Local/ms-playwright/chromium-1228/chrome-win64/chrome.exe'
const url = 'file:///D:/ever/douyin/douyin/ai-girl-malaysia.com/Chat.html?id=home-99'

const browser = await chromium.launch({ executablePath: CHROME, headless: true })
const page = await browser.newPage({ viewport: { width: 1440, height: 900 } })
const t0 = Date.now()
const seen = []
await page.exposeFunction('__tick', (s) => seen.push({ t: Date.now() - t0, ...s }))
await page.addInitScript(() => {
  let last = ''
  setInterval(() => {
    const el = document.querySelector('#chat-name')
    const nm = document.querySelector('#name')
    const s = {
      name: el ? el.textContent.trim() : '',
      namePanel: nm ? nm.textContent.trim() : '',
      masked: document.documentElement.classList.contains('fy-await-name'),
      vis: el ? getComputedStyle(el).visibility : '',
      img: ((document.querySelector('#chat-img') || {}).src || '').slice(0, 32),
    }
    const key = JSON.stringify([s.name, s.namePanel, s.masked, s.vis, s.img])
    if (key !== last) { last = key; window.__tick(s) }
  }, 100)
})
await page.goto(url, { waitUntil: 'domcontentloaded', timeout: 30000 }).catch(() => {})
await page.waitForTimeout(15000)
await browser.close()
console.log(seen.map((s) => `${s.t}ms name=${s.name || '-'} panel=${s.namePanel || '-'} mask=${s.masked ? 1 : 0} vis=${s.vis} img=${s.img.slice(0, 18)}`).join('\n'))
const leaked = seen.filter((s) => !s.masked && s.vis !== 'hidden' && /priya/i.test(s.name + s.namePanel))
console.log(leaked.length ? 'FAIL 仍露出 Priya' : 'PASS 无 Priya 泄漏')
