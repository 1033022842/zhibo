/* 验证两个 UI 修复（四站线上）：
   1) 进页不点任何东西，动图自动加载并播放；点箭头来回切时左右按钮不消失
   2) Scenario 是整宽独立卡片，位于「简介/Call Me/Generate Image」块与 Age 胶囊行之间
   用法：SMOKE_PROXY=http://127.0.0.1:7890 node verify_loop_and_scenario.cjs */
const path = require('path');
const pw = require(process.env.PW_MODULE || 'D:/ever/douyin/_clone_probe/drv/node_modules/playwright-core');
const CHROME = process.env.CHROME_EXE || 'C:/Users/a1033/AppData/Local/ms-playwright/chromium-1228/chrome-win64/chrome.exe';

const SITES = [
  { site: 'sugus', base: 'https://www.sugus.ai', id: 'home-155' },
  { site: 'heygirl', base: 'https://heygirl.live', id: 'home-135' },
  { site: 'kelymi', base: 'https://kelymi.autos', id: 'home-135' },
  { site: 'kiss', base: 'https://kisss.ai', id: 'home-135' },
];

const proxy = process.env.SMOKE_PROXY ? { server: process.env.SMOKE_PROXY } : undefined;

async function probe(browser, cfg) {
  const ctx = await browser.newContext({ viewport: { width: 1600, height: 1000 }, proxy });
  const page = await ctx.newPage();
  const out = { site: cfg.site, url: `${cfg.base}/ai/Chat.html?id=${cfg.id}` };
  try {
    await page.goto(out.url, { waitUntil: 'domcontentloaded', timeout: 60000 });
    await page.waitForSelector('#pfp-carousel', { timeout: 30000 });
    // 1) 完全不点击，等自动播放窗口
    await page.waitForTimeout(9000);
    out.auto = await page.evaluate(() => {
      const v = document.querySelector('#pfp-carousel video');
      const c = document.querySelector('#pfp-carousel .carousel');
      const items = c ? c.querySelectorAll('.carousel-item').length : 0;
      return {
        items,
        hasVideo: !!v,
        src: v ? !!v.getAttribute('src') : false,
        paused: v ? v.paused : null,
        readyState: v ? v.readyState : null,
        currentTime: v ? Number(v.currentTime.toFixed(2)) : null,
        opacity: v ? getComputedStyle(v).opacity : null,
        videoMode: !!(c && c.querySelector('.carousel-item.fy-mode-video')),
      };
    });
    // 2) 箭头可见性 + 点三次来回切
    const arrowState = () => page.evaluate(() => {
      const f = (sel) => {
        const el = document.querySelector(sel);
        if (!el) return null;
        const s = getComputedStyle(el);
        const r = el.getBoundingClientRect();
        return { display: s.display, visibility: s.visibility, opacity: s.opacity, pe: s.pointerEvents, w: Math.round(r.width), h: Math.round(r.height) };
      };
      const c = document.querySelector('#pfp-carousel .carousel');
      const v = document.querySelector('#pfp-carousel video');
      return { prev: f('#pfp-carousel #prevBtn'), next: f('#pfp-carousel #nextBtn'), videoMode: !!(c && c.querySelector('.carousel-item.fy-mode-video')), paused: v ? v.paused : null, dots: document.querySelectorAll('#pfp-carousel .carousel-dots > *').length };
    });
    out.before = await arrowState();
    const rounds = [];
    for (let i = 0; i < 3; i++) {
      await page.click('#pfp-carousel #nextBtn', { timeout: 8000 }).catch(() => {});
      await page.waitForTimeout(1400);
      rounds.push(await arrowState());
    }
    out.rounds = rounds;
    // 3) Scenario 卡片位置与宽度
    out.scenario = await page.evaluate(() => {
      const card = document.querySelector('.fy-scenario');
      if (!card) return { present: false };
      const parent = card.parentElement;
      const kids = Array.from(parent.children).map((el, i) => ({
        i,
        cls: el.className.toString().slice(0, 60),
        w: Math.round(el.getBoundingClientRect().width),
      }));
      const pr = parent.getBoundingClientRect();
      const cr = card.getBoundingClientRect();
      const chips = document.querySelector('.fy-profile-meta');
      const genBtn = document.querySelector('#profile-partial-turbo a[href*="Image.html"]');
      return {
        present: true,
        cardWidth: Math.round(cr.width),
        panelWidth: Math.round(pr.width),
        fullWidth: cr.width / pr.width > 0.85,
        text: (document.querySelector('#fy-scenario-t') || {}).textContent?.trim().slice(0, 40),
        siblingIndex: kids.findIndex((k) => k.cls.indexOf('fy-scenario') === 0),
        kids,
        chipsAfterCard: !!(chips && chips.getBoundingClientRect().top > cr.top),
        genAboveCard: !!(genBtn && genBtn.getBoundingClientRect().bottom <= cr.top + 2),
        order: ['gen', 'card', 'chips'].map((k) => k),
      };
    });
    out.title = await page.title();
  } catch (e) {
    out.error = String(e && e.message || e).slice(0, 300);
  }
  await ctx.close();
  return out;
}

(async () => {
  const browser = await pw.chromium.launch({ executablePath: CHROME, args: ['--no-sandbox', '--mute-audio'] });
  const only = process.argv[2];
  const results = [];
  for (const cfg of SITES) {
    if (only && cfg.site !== only) continue;
    results.push(await probe(browser, cfg));
  }
  await browser.close();
  const ok = results.every((r) => !r.error
    && r.auto && r.auto.hasVideo && r.auto.src && r.auto.paused === false && r.auto.videoMode
    && r.before && r.before.next && r.before.next.visibility === 'visible' && r.before.next.display !== 'none'
    && r.rounds.every((x) => x.next && x.next.visibility === 'visible' && x.next.display !== 'none' && x.prev.visibility === 'visible')
    && r.rounds.some((x) => x.videoMode !== r.before.videoMode)
    && r.scenario && r.scenario.present && r.scenario.fullWidth && r.scenario.chipsAfterCard && r.scenario.genAboveCard);
  console.log(JSON.stringify({ ok, results }, null, 1));
  process.exit(ok ? 0 : 1);
})();
