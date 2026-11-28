/* 线上验收：四站首页是否出现角色主动消息浮层 → 收成角标 → 展开 → Reply 跳转
 * 用法: SMOKE_PROXY=http://127.0.0.1:7890 node _greet_live.cjs
 */
const { chromium } = require('D:/ever/douyin/_clone_probe/drv/node_modules/playwright-core');
const EXE = 'C:/Users/a1033/AppData/Local/ms-playwright/chromium-1228/chrome-win64/chrome.exe';
const proxy = process.env.SMOKE_PROXY ? { server: process.env.SMOKE_PROXY } : undefined;
const SITES = [
  ['sugus', 'https://www.sugus.ai/ai/Home.html'],
  ['heygirl', 'https://heygirl.live/ai/Home.html'],
  ['kelymi', 'https://kelymi.autos/ai/Home.html'],
  ['kiss', 'https://kisss.ai/ai/Home.html'],
];
const ts = Date.now();

(async () => {
  const browser = await chromium.launch({ executablePath: EXE, headless: true, proxy, args: ['--no-sandbox'] });
  const results = [];
  for (const [name, url] of SITES) {
    const ctx = await browser.newContext({ viewport: { width: 1440, height: 900 } });
    await ctx.addInitScript(() => { window.__greetCollapseMs = 2500; });
    const page = await ctx.newPage();
    const out = { site: name, card: false, name: '', text: '', badge: false, tip: '', expanded: false, nav: '', navName: '', script: '', err: '' };
    try {
      await page.goto(`${url}?cb=${ts}`, { waitUntil: 'domcontentloaded', timeout: 120000 });
      out.script = await page.evaluate(() => {
        const s = [...document.querySelectorAll('script[src]')].map((x) => x.getAttribute('src')).find((x) => x.includes('greeting.js'));
        return s || '';
      });
      const card = await page.waitForSelector('.sg-greet.sg-in', { timeout: 30000 }).catch(() => null);
      if (card) {
        out.card = true;
        out.name = (await page.textContent('.sg-greet .sg-name').catch(() => '')) || '';
        out.text = (await page.textContent('.sg-greet .sg-text').catch(() => '')) || '';
        const badge = await page.waitForSelector('.sg-badge.sg-in', { timeout: 12000 }).catch(() => null);
        if (badge) {
          out.badge = true;
          out.tip = (await page.getAttribute('.sg-badge', 'aria-label').catch(() => '')) || '';
          await badge.click({ timeout: 5000 }).catch(() => {});
          out.expanded = !!(await page.waitForSelector('.sg-greet.sg-in', { timeout: 5000 }).catch(() => null));
          await Promise.all([
            page.waitForURL(/Chat\.html/i, { timeout: 45000 }).catch(() => {}),
            page.click('.sg-greet [data-greet-reply]').catch(() => {}),
          ]);
          out.nav = page.url();
          if (/Chat\.html/i.test(out.nav)) {
            await page.waitForFunction(() => {
              const el = document.querySelector('#chat-name');
              return el && el.textContent.trim() && el.textContent.trim() !== 'Priya';
            }, null, { timeout: 40000 }).catch(() => {});
            out.navName = ((await page.textContent('#chat-name').catch(() => '')) || '').trim();
          }
        }
      } else {
        out.err = 'no card';
      }
    } catch (e) {
      out.err = String(e.message || e).slice(0, 120);
    }
    results.push(out);
    console.log(JSON.stringify(out));
    await ctx.close();
  }
  await browser.close();
  console.log('ALL=' + JSON.stringify(results.map((r) => [r.site, !!(r.card && r.badge && r.expanded && /Chat\.html/i.test(r.nav))])));
})().catch((e) => { console.error('ERR', e.message); process.exit(1); });
