// 线上细粒度时间线：mask(fy-await-name) 何时摘掉、#chat-name 何时变成目标角色
import { createRequire } from 'node:module'
const require = createRequire('D:/ever/douyin/_clone_probe/drv/')
const { chromium } = require('playwright-core')

const url = process.argv[2] || 'https://www.sugus.ai/ai/Chat.html?id=home-99'
const browser = await chromium.launch({
  executablePath: process.env.CHROME_BIN || 'C:/Users/a1033/AppData/Local/ms-playwright/chromium-1228/chrome-win64/chrome.exe',
  headless: true,
})
const page = await browser.newPage({ viewport: { width: 1440, height: 900 } })
const t0 = Date.now()
const rows = []
await page.exposeFunction('__tick', (s) => rows.push({ t: Date.now() - t0, ...s }))
await page.addInitScript(() => {
  const start = Date.now()
  let last = ''
  setInterval(() => {
    const el = document.getElementById('chat-name')
    const name = el ? el.textContent.trim() : ''
    const masked = document.documentElement.classList.contains('fy-await-name')
    const key = `${name}|${masked}`
    if (key !== last) {
      last = key
      window.__tick({ name, masked, vis: el ? getComputedStyle(el).visibility : '' })
    }
  }, 120)
})
await page.goto(url, { waitUntil: 'domcontentloaded', timeout: 60000 })
await page.waitForTimeout(14000)
await browser.close()
console.log(JSON.stringify(rows, null, 0).replace(/},/g, '},\n'))
