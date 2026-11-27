/* Read-only online smoke for Chat profile/loop/gift.
 * Usage: node tests/chat-role-alias/online_smoke.cjs https://site-a/ai/Chat.html?id=home-159 ...
 * Optional: SMOKE_OUT=path (writes JSON), SMOKE_SHOTS=dir (screenshots),
 * SMOKE_PROXY=http://127.0.0.1:7890 (Chromium upstream proxy; use for region 403)
 * It only navigates, clicks Next/Prev and opens the gift panel. It never sends a
 * message or gift and never reaches a payment flow.
 */
'use strict'

const fs = require('fs')
const path = require('path')
const { chromium } = require('D:/ever/douyin/_clone_probe/drv/node_modules/playwright-core')

const CHROME = 'C:/Users/a1033/AppData/Local/ms-playwright/chromium-1228/chrome-win64/chrome.exe'
const urls = process.argv.slice(2)
if (!urls.length) {
  console.error('usage: node tests/chat-role-alias/online_smoke.cjs <Chat.html URL> [...]')
  process.exit(2)
}

async function snapshot(page) {
  return page.evaluate(() => {
    const txt = el => (el && el.textContent ? el.textContent.trim() : null)
    const btn = document.querySelector('#cg-gift-btn')
    const dots = Array.from(document.querySelectorAll('#pfp-carousel .carousel-dots .dot'))
    const item = document.querySelector('#pfp-carousel .carousel-item')
    const video = document.querySelector('#pfp-carousel video.fy-pfp-loop')
    const brand = Array.from(document.querySelectorAll('header img[alt], .navbar img[alt], img[src*="logo"], img[src*="brand"]'))
      .map(i => ({ alt: i.alt || '', src: (i.getAttribute('src') || '').split('/').pop() })).slice(0, 4)
    return {
      url: location.href,
      title: document.title,
      name: txt(document.getElementById('chat-name')),
      scenario: txt(document.getElementById('fy-scenario-t')),
      info: (txt(document.getElementById('infomation')) || '').slice(0, 180),
      appearanceLeak: /Appearance\s*:/i.test(txt(document.getElementById('infomation')) || ''),
      gift: {
        exists: !!btn,
        visible: !!(btn && getComputedStyle(btn).display !== 'none' && getComputedStyle(btn).visibility !== 'hidden'),
        text: txt(btn)
      },
      dots: dots.length,
      dotActive: dots.map(d => d.classList.contains('active')),
      motionMode: !!(item && item.classList.contains('fy-mode-video')),
      video: video ? {
        src: (video.getAttribute('src') || '').split('/').slice(-2).join('/'),
        paused: video.paused, loop: video.loop, readyState: video.readyState,
        currentTime: +Number(video.currentTime || 0).toFixed(2),
        isOn: video.classList.contains('is-on')
      } : null,
      brand
    }
  })
}

async function settle(page, ms) { await page.waitForTimeout(ms) }

async function smoke(browser, url) {
  const ctx = await browser.newContext({
    viewport: { width: 1440, height: 900 }, ignoreHTTPSErrors: true, serviceWorkers: 'block'
  })
  const page = await ctx.newPage()
  const consoleErrors = []
  page.on('pageerror', e => consoleErrors.push(String(e.message).slice(0, 160)))
  page.on('console', m => { if (m.type() === 'error') consoleErrors.push(m.text().slice(0, 160)) })
  const out = { url, ok: false }
  try {
    await page.goto(url, { waitUntil: 'domcontentloaded', timeout: 60000 })
    // Inspect-only: the sign-in gateway otherwise covers profile controls for guests.
    await page.evaluate(() => {
      const d = document.getElementById('live-login-dialog'); if (d && d.open) d.close()
    }).catch(() => {})
    // Inspection-only: guest sign-in gateways otherwise sit over the profile controls.
    await page.addStyleTag({ content: '#live-login-dialog,#sign-in-modal{display:none!important}' }).catch(() => {})
    await page.waitForFunction(() => {
      const h = document.getElementById('chat-name')
      return h && h.textContent.trim() && h.textContent.trim() !== 'Priya'
    }, null, { timeout: 20000 }).catch(() => {})
    await settle(page, 2000)
    out.initial = await snapshot(page)

    // Next -> motion; then Prev -> photo; repeat once to prove it is not one-shot.
    for (let i = 0; i < 2; i++) {
      await page.locator('#nextBtn').click({ force: true, timeout: 8000 })
      await page.waitForFunction(() => {
        const item = Array.from(document.querySelectorAll('.carousel-item')).find(x => x.classList.contains('active'))
        const v = item && item.querySelector('video')
        return !!(item && item.classList.contains('fy-mode-video') && v && (v.readyState >= 2 || v.currentTime > 0.05))
      }, null, { timeout: 12000 }).catch(() => {})
      await settle(page, 700)
      out['next' + (i + 1)] = await snapshot(page)
      await page.locator('#prevBtn').click({ force: true, timeout: 8000 })
      await page.waitForFunction(() => {
        const item = Array.from(document.querySelectorAll('.carousel-item')).find(x => x.classList.contains('active'))
        return !!(item && !item.classList.contains('fy-mode-video'))
      }, null, { timeout: 5000 }).catch(() => {})
      await settle(page, 400)
      out['prev' + (i + 1)] = await snapshot(page)
    }

    if (out.initial.gift.visible) {
      await page.locator('#cg-gift-btn').click({ force: true, timeout: 8000 })
      await page.waitForSelector('#cg-panel .cg-item', { timeout: 4000 }).catch(() => {})
      await settle(page, 500)
      out.giftPanel = await page.evaluate(() => ({
        open: !!document.getElementById('cg-panel'),
        count: document.querySelectorAll('#cg-panel .cg-item').length,
        prices: Array.from(document.querySelectorAll('#cg-panel .cg-item')).slice(0, 3)
          .map(x => (x.textContent || '').replace(/\s+/g, ' ').trim().slice(0, 80))
      }))
      await page.evaluate(() => { const x = document.querySelector('#cg-panel [data-close]'); if (x) x.click() })
    }

    const shotDir = process.env.SMOKE_SHOTS
    if (shotDir) {
      fs.mkdirSync(shotDir, { recursive: true })
      const host = new URL(url).hostname.replace(/[^\w.-]/g, '_')
      out.screenshot = path.join(shotDir, host + '.png')
      await page.screenshot({ path: out.screenshot, fullPage: false })
    }

    /* 进页会自动播动图（chat-pfp-loop 的 autoPlayLoop），所以点击不再是从「图」变「动图」的单向流程，
       而是「图 ↔ 动图」来回切。断言因此改成：相邻状态必须翻转 + 至少出现过一次动图。 */
    const toggles = [out.initial, out.next1, out.prev1, out.next2].map(x => !!(x && x.motionMode))
    out.toggles = toggles
    out.ok = !!out.initial.name
    out.problems = []
    if (!out.initial.name) out.problems.push('no #chat-name')
    if (!out.initial.scenario) out.problems.push('no #fy-scenario text')
    if (out.initial.appearanceLeak) out.problems.push('Appearance leaked into #infomation')
    if (!toggles.some(Boolean)) out.problems.push('motion mode never reached')
    for (let i = 1; i < toggles.length; i++) {
      if (toggles[i] === toggles[i - 1]) out.problems.push('click ' + i + ' did not toggle motion mode')
    }
    out.arrows = await page.evaluate(() => {
      const st = (sel) => {
        const el = document.querySelector(sel)
        if (!el) return null
        const s = getComputedStyle(el)
        const r = el.getBoundingClientRect()
        return { display: s.display, visibility: s.visibility, w: Math.round(r.width) }
      }
      return { prev: st('#pfp-carousel #prevBtn'), next: st('#pfp-carousel #nextBtn') }
    }).catch(() => null)
    const arrowOk = (a) => !!(a && a.display !== 'none' && a.visibility === 'visible' && a.w > 0)
    if (!out.arrows || !arrowOk(out.arrows.prev) || !arrowOk(out.arrows.next)) {
      out.problems.push('carousel arrows hidden after clicks')
    }
    if (!out.initial.gift.exists) out.problems.push('gift button missing')
    else if (!out.initial.gift.visible) out.problems.push('gift button present but hidden')
    if (!out.giftPanel || out.giftPanel.count < 1) out.problems.push('gift panel empty')
  } catch (e) {
    out.error = String(e).slice(0, 300)
    out.problems = ['exception']
  }
  out.consoleErrors = consoleErrors.slice(0, 5)
  if (out.problems && out.problems.length) out.ok = false
  await ctx.close()
  return out
}

;(async () => {
  const launchArgs = ['--autoplay-policy=no-user-gesture-required', '--ignore-certificate-errors']
  // Optional DNS pin for read-only staging checks: SMOKE_HOST_MAP="www.kisss.ai=111.90.150.230"
  if (process.env.SMOKE_HOST_MAP) launchArgs.push('--host-resolver-rules=MAP ' + process.env.SMOKE_HOST_MAP)
  const browser = await chromium.launch({
    executablePath: CHROME, headless: true,
    args: launchArgs,
    proxy: process.env.SMOKE_PROXY ? { server: process.env.SMOKE_PROXY } : undefined
  })
  const results = []
  for (const u of urls) results.push(await smoke(browser, u))
  await browser.close()
  const text = JSON.stringify(results, null, 2)
  console.log(text)
  if (process.env.SMOKE_OUT) {
    fs.mkdirSync(path.dirname(process.env.SMOKE_OUT), { recursive: true })
    fs.writeFileSync(process.env.SMOKE_OUT, text)
  }
  process.exit(results.every(r => r.ok) ? 0 : 1)
})().catch(e => { console.error(e.stack || e); process.exit(1) })
