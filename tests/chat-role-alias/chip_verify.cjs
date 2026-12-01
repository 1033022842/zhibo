/* 验证顶栏 Tokens 胶囊下拉：Chat 页（无 main.js）与 Home 页（有 main.js）各点一次
 * 用法: SMOKE_PROXY=http://127.0.0.1:7890 node _chip_verify.cjs <base> <token>
 */
const { chromium } = require('D:/ever/douyin/_clone_probe/drv/node_modules/playwright-core');
const EXE = 'C:/Users/a1033/AppData/Local/ms-playwright/chromium-1228/chrome-win64/chrome.exe';
const base = process.argv[2];
const token = process.argv[3];
const proxy = process.env.SMOKE_PROXY ? { server: process.env.SMOKE_PROXY } : undefined;

const CASES = [
  { name: 'chat', url: base + '/ai/Chat.html?id=home-135&cb=chip' + Date.now() },
  { name: 'home', url: base + '/ai/Home.html?cb=chip' + Date.now() },
];

(async () => {
  const browser = await chromium.launch({ executablePath: EXE, headless: true, proxy, args: ['--no-sandbox'] });
  for (const c of CASES) {
    const ctx = await browser.newContext({ viewport: { width: 1440, height: 900 } });
    await ctx.addInitScript((t) => {
      try {
        localStorage.setItem('live_access_token', t);
        localStorage.setItem('live_token_expires_at', String(Date.now() + 3600 * 1000));
      } catch (e) {}
    }, token);
    const page = await ctx.newPage();
    // 屏蔽 welcome bonus / 推广弹层，避免挡住顶栏按钮（只影响本探针）
    await page.route('**/js/welcome-bonus.js*', r => r.abort());
    await page.route('**/js/promo-popup.js*', r => r.abort());
    const errs = [];
    page.on('pageerror', e => errs.push(String(e.message).slice(0, 120)));
    await page.goto(c.url, { waitUntil: 'domcontentloaded', timeout: 120000 });
    // 关掉可能会挡住点击的 welcome bonus / promo 弹层
    for (let i = 0; i < 6; i++) {
      const closed = await page.evaluate(() => {
        const ov = document.querySelector('#wb-overlay, .wb-overlay, .c-promo.open');
        if (!ov) return true;
        const btn = ov.querySelector('#wb-later, .wb-later, [data-wb-later]');
        if (btn) { btn.click(); return false; }
        const cand = Array.from(ov.querySelectorAll('button, a')).find(el => /maybe later|later|no thanks|close|×/i.test((el.textContent || '').trim()));
        if (cand) { cand.click(); return false; }
        return true;
      });
      if (closed) break;
      await page.waitForTimeout(500);
    }
    await page.evaluate(() => { const ov = document.querySelector('#wb-overlay'); if (ov) ov.remove(); });
    await page.waitForSelector('#token-chip-button', { state: 'visible', timeout: 60000 }).catch(() => {});
    const exists = await page.$('#token-chip-button');
    if (!exists) { console.log(JSON.stringify({ case: c.name, chip: false, errs })); await ctx.close(); continue; }

    const before = await page.evaluate(() => {
      const p = document.getElementById('navbar-tokens-dropdown');
      return { hidden: p ? p.classList.contains('hidden') : null, aria: document.getElementById('token-chip-button').getAttribute('aria-expanded') };
    });
    await page.click('#token-chip-button');
    await page.waitForTimeout(400);
    const afterOpen = await page.evaluate(() => {
      const p = document.getElementById('navbar-tokens-dropdown');
      const r = p ? p.getBoundingClientRect() : null;
      return { hidden: p ? p.classList.contains('hidden') : null, aria: document.getElementById('token-chip-button').getAttribute('aria-expanded'), visible: !!(r && r.width > 0 && r.height > 0), text: p ? p.innerText.replace(/\s+/g, ' ').trim().slice(0, 60) : '' };
    });
    await page.mouse.click(20, 400);
    await page.waitForTimeout(300);
    const afterOutside = await page.evaluate(() => {
      const p = document.getElementById('navbar-tokens-dropdown');
      return { hidden: p ? p.classList.contains('hidden') : null, aria: document.getElementById('token-chip-button').getAttribute('aria-expanded') };
    });
    // 再点一次确认可重复开关
    await page.click('#token-chip-button');
    await page.waitForTimeout(300);
    const afterSecond = await page.evaluate(() => {
      const p = document.getElementById('navbar-tokens-dropdown');
      return { hidden: p ? p.classList.contains('hidden') : null };
    });
    console.log(JSON.stringify({ case: c.name, chip: true, before, afterOpen, afterOutside, afterSecond, errs }));
    await ctx.close();
  }
  await browser.close();
})().catch(e => { console.error('ERR', e.message); process.exit(1); });
