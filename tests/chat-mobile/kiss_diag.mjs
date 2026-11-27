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
const errs = []
page.on('console', m => { if (m.type() === 'error') errs.push(m.text().slice(0, 140)) })
page.on('pageerror', e => errs.push('PAGEERR ' + String(e).slice(0, 140)))
const bad = []
page.on('response', r => { if (r.status() >= 400) bad.push(r.status() + ' ' + r.url().slice(-70)) })

async function go(path, wait = 6000) {
  errs.length = 0; bad.length = 0
  await page.goto(BASE + path, { waitUntil: 'domcontentloaded', timeout: 60000 })
  await page.waitForTimeout(wait)
}

// 1) shorts
await go('/shorts.html', 8000)
const shorts = await page.evaluate(() => {
  const cards = document.querySelectorAll('.short-card, .s-card, [data-short-id], .swiper-slide a, .short-item')
  const txt = document.body.innerText.slice(0, 200).replace(/\n+/g, ' | ')
  return { cards: cards.length, bodyLen: document.body.innerText.length, txt }
})
await page.screenshot({ path: 'D:/ever/douyin/douyin/tests/chat-mobile/shots/kiss_shorts.png' })
console.log('SHORTS', JSON.stringify(shorts))
console.log('SHORTS_ERR', JSON.stringify(errs.slice(0, 5)), JSON.stringify(bad.slice(0, 5)))

// 2) chat home-92
await go('/Chat.html?id=home-92', 7000)
const chat92 = await page.evaluate(() => {
  const head = (document.querySelector('#chat-name') || {}).textContent || ''
  const right = (document.querySelector('#name') || {}).textContent || ''
  const act = (document.querySelector('#message-list a.chat-obj.active') || {}).dataset?.id || ''
  return { head: head.trim(), right: right.trim(), act, url: location.search }
})
await page.screenshot({ path: 'D:/ever/douyin/douyin/tests/chat-mobile/shots/kiss_chat92.png' })
console.log('CHAT92', JSON.stringify(chat92))
console.log('CHAT92_ERR', JSON.stringify(errs.slice(0, 5)))

// 3) chat 直接进入（无 id）
await go('/Chat.html', 7000)
const chatPlain = await page.evaluate(() => {
  const head = (document.querySelector('#chat-name') || {}).textContent || ''
  const act = (document.querySelector('#message-list a.chat-obj.active') || {}).dataset?.id || ''
  return { head: head.trim(), act, url: location.search }
})
console.log('CHAT_PLAIN', JSON.stringify(chatPlain))
console.log('CHAT_PLAIN_ERR', JSON.stringify(errs.slice(0, 5)))

// 4) login modal logo
await go('/Home.html', 5000)
await page.evaluate(() => { const b = document.querySelector('[data-action*="openLogin"], .fy-login-btn, #nav-login'); if (b) b.click() })
await page.waitForTimeout(2500)
const login = await page.evaluate(() => {
  const modal = document.querySelector('#fy-login-modal, .fy-login-modal, [id*=login][class*=modal]')
  if (!modal) return { found: false }
  const imgs = Array.from(modal.querySelectorAll('img, svg')).slice(0, 6).map(e => ({ tag: e.tagName, src: (e.getAttribute('src') || '').slice(-60) }))
  return { found: true, imgs }
})
console.log('LOGIN', JSON.stringify(login).slice(0, 700))

await browser.close()
