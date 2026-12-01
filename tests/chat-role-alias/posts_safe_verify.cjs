/* 线上验证 /ai/posts.html 的随机短剧流用的是 safe=1 列表（不含 R18），并检查首屏视频可播。
 * 用法：SMOKE_PROXY=http://127.0.0.1:7890 node posts_safe_verify.cjs https://heygirl.live/ai/posts.html
 * 依赖本机 playwright-core（D:/ever/douyin/_clone_probe/drv/node_modules/playwright-core）与 Chromium 1228。
 */
const { chromium } = require('D:/ever/douyin/_clone_probe/drv/node_modules/playwright-core');
const EXE = 'C:/Users/a1033/AppData/Local/ms-playwright/chromium-1228/chrome-win64/chrome.exe';
const URL = process.argv[2] || 'https://heygirl.live/ai/posts.html?cb=' + Date.now();

(async () => {
  const browser = await chromium.launch({
    executablePath: EXE, headless: true,
    proxy: { server: process.env.SMOKE_PROXY || 'http://127.0.0.1:7890' },
  });
  const page = await browser.newPage({ viewport: { width: 1440, height: 1000 } });
  const shortsReqs = [];
  const failed = [];
  page.on('request', (r) => { if (r.url().includes('/api/live/shorts')) shortsReqs.push(r.url()); });
  page.on('requestfailed', (r) => failed.push(r.url() + ' :: ' + (r.failure() || {}).errorText));

  await page.route('**/js/promo-popup.js*', (r) => r.fulfill({ body: '', contentType: 'application/javascript' }));
  await page.route('**/js/welcome-bonus.js*', (r) => r.fulfill({ body: '', contentType: 'application/javascript' }));
  await page.route('**/js/creator-guide.js*', (r) => r.fulfill({ body: '', contentType: 'application/javascript' }));

  await page.goto(URL, { waitUntil: 'domcontentloaded', timeout: 90000 });
  await page.waitForTimeout(6000);

  const info = await page.evaluate(() => {
    const vids = Array.from(document.querySelectorAll('video'));
    return {
      posts: document.querySelectorAll('[data-post-id], .post, article').length,
      videos: vids.length,
      playing: vids.filter((v) => !v.paused && v.readyState >= 2).length,
      first: vids.slice(0, 3).map((v) => (v.currentSrc || v.src || '').slice(-60)),
      bodyText: (document.body.innerText || '').slice(0, 120).replace(/\s+/g, ' '),
    };
  });

  console.log(JSON.stringify({
    shortsReqs: shortsReqs.map((u) => u.replace(/^https?:\/\/[^/]+/, '')),
    safeFlag: shortsReqs.every((u) => u.includes('safe=1')),
    info,
    failed: failed.filter((u) => !/wordmark|favicon/.test(u)).slice(0, 5),
  }, null, 2));
  await browser.close();
})().catch((e) => { console.error('ERR', e.message); process.exit(1); });
