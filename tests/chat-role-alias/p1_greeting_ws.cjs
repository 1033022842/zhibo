/* P1 验收：WS 真推送 / 角标常驻 / A/B variant / 后台两页
 * 用法: SMOKE_PROXY=http://127.0.0.1:7890 ADMIN_KEY_KISS=... node p1_greeting_ws.cjs [site]
 * 说明: 需要能解析站点域名的出口（本机 7890 代理），后台两页用 _key 直连。
 */
const { chromium } = require('D:/ever/douyin/_clone_probe/drv/node_modules/playwright-core');
const EXE = 'C:/Users/a1033/AppData/Local/ms-playwright/chromium-1228/chrome-win64/chrome.exe';
const proxy = process.env.SMOKE_PROXY ? { server: process.env.SMOKE_PROXY } : undefined;

// 后台密钥从环境变量读，仓库里不放明文：
//   ADMIN_KEY_SUGUS / ADMIN_KEY_HEYGIRL / ADMIN_KEY_KELYMI / ADMIN_KEY_KISS
const SITES = {
  sugus: { home: 'https://www.sugus.ai/ai/Home.html', key: process.env.ADMIN_KEY_SUGUS || '' },
  heygirl: { home: 'https://heygirl.live/ai/Home.html', key: process.env.ADMIN_KEY_HEYGIRL || '' },
  kelymi: { home: 'https://kelymi.autos/ai/Home.html', key: process.env.ADMIN_KEY_KELYMI || '' },
  kiss: { home: 'https://kisss.ai/ai/Home.html', key: process.env.ADMIN_KEY_KISS || '' },
};

async function one(browser, name, cfg) {
  const ctx = await browser.newContext({ viewport: { width: 1440, height: 900 }, proxy });
  await ctx.addInitScript(() => { window.__greetCollapseMs = 1500; });
  const page = await ctx.newPage();
  const httpGreeting = [];
  const wsFrames = [];
  const errors = [];
  page.on('request', (r) => { if (/\/api\/live\/greeting(\?|$)/.test(r.url())) httpGreeting.push(r.url()); });
  page.on('websocket', (ws) => { ws.on('framereceived', (f) => { try { wsFrames.push(String(f.payload).slice(0, 400)); } catch (e) {} }); });
  page.on('console', (m) => { if (m.type() === 'error') errors.push(m.text().slice(0, 160)); });

  const out = { site: name };
  await page.goto(cfg.home + '?cb=' + Date.now(), { waitUntil: 'domcontentloaded', timeout: 120000 });
  try {
    await page.waitForSelector('.sg-greet, .sg-badge', { timeout: 45000 });
    out.appeared = true;
  } catch (e) { out.appeared = false; }

  out.first = await page.evaluate(() => {
    const c = document.querySelector('.sg-greet');
    const b = document.querySelector('.sg-badge');
    return {
      card: !!c, badge: !!b,
      name: (document.querySelector('.sg-name') || document.querySelector('.sg-tip') || {}).textContent || '',
      badgeNum: (document.querySelector('.sg-num') || {}).textContent || '',
      zCard: c ? getComputedStyle(c).zIndex : '', zBadge: b ? getComputedStyle(b).zIndex : '',
      hasFab: !!document.getElementById('fyCsFab'),
    };
  });
  out.wsGreeting = wsFrames.some((f) => f.indexOf('"greeting"') >= 0);
  out.httpGreeting = httpGreeting.length;

  // 折叠状态（A 变体会自动折叠；B 直接角标）
  out.afterCollapse = await page.evaluate(() => ({
    card: !!document.querySelector('.sg-greet'),
    badge: !!document.querySelector('.sg-badge'),
    pending: localStorage.getItem('fy.greet.pending') ? 'yes' : 'no',
  }));

  // 刷新：pending 复原，不应再请求接口
  const before = httpGreeting.length;
  await page.reload({ waitUntil: 'domcontentloaded' });
  try { await page.waitForSelector('.sg-badge', { timeout: 20000 }); out.badgeAfterReload = true; }
  catch (e) { out.badgeAfterReload = false; }
  out.httpAfterReload = httpGreeting.length - before;
  out.consoleErrors = errors.slice(0, 3);

  // 后台两页
  const url = cfg.home.replace(/\/ai\/Home\.html.*$/, '');
  for (const p of ['live.GreetingText', 'live.GreetingReport']) {
    const r = await ctx.request.get(url + '/admin/' + p + '/index?_key=' + cfg.key, { timeout: 60000 });
    const body = await r.text();
    out[p] = r.status() + (body.indexOf('lp_home_greeting') >= 0 || body.indexOf('Greeting') >= 0 || body.indexOf('greeting') >= 0 ? '/hasMark' : '/noMark');
  }
  await ctx.close();
  return out;
}

(async () => {
  const only = process.argv[2];
  const browser = await chromium.launch({ executablePath: EXE, headless: true, args: ['--no-sandbox'] });
  const results = [];
  for (const [n, cfg] of Object.entries(SITES)) {
    if (only && only !== n) continue;
    try { results.push(await one(browser, n, cfg)); }
    catch (e) { results.push({ site: n, fatal: e.message.slice(0, 200) }); }
  }
  await browser.close();
  console.log(JSON.stringify(results, null, 1));
})().catch((e) => { console.error('ERR', e.message); process.exit(1); });
