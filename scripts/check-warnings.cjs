// 飲酒警語法規檢查（菸酒管理法施行細則第 11 條）：
//   1. 警語區塊 ≥ 所屬版面 10%
//   2. 文字面積 ≥ 警語底色 1/2（每字以 1em × 1em 計算、不含空白，保守估計）
//   3. 文字完整顯示（沒有被裁切）、警語在畫面內
// 用法：node scripts/check-warnings.cjs http://localhost:3000/   任何一項不合格即以代碼 1 結束（部署會中止）
const { chromium } = require('playwright');
const BASE = (process.argv[2] || 'http://localhost:3000/').replace(/\/?$/, '/');
const PAGES = ['', 'areas/', 'ranking/', 'awards/', 'brand/1/', 'brewery/1/'];
const VIEWPORTS = [[1440, 900], [1024, 768], [390, 844], [360, 640]];
const MIN_SHARE = 0.10, MIN_FILL = 0.50;

(async () => {
  const browser = await chromium.launch();
  const fails = [], rows = [];
  for (const [w, h] of VIEWPORTS) {
    const page = await browser.newPage({ viewport: { width: w, height: h } });
    await page.route(u => !u.href.startsWith(BASE), r => r.abort());
    for (const path of PAGES) {
      await page.goto(BASE + path, { waitUntil: 'domcontentloaded' });
      await page.waitForTimeout(1200);
      const items = await page.evaluate(() => {
        const ink = el => [...el.textContent].filter(c => !/\s|　/.test(c)).length;
        const one = (el, share, label) => {
          const r = el.getBoundingClientRect(), f = parseFloat(getComputedStyle(el).fontSize);
          const clipped = [...el.querySelectorAll('span')].some(s => s.scrollWidth > el.clientWidth + 1 || s.getBoundingClientRect().right > r.right + 1);
          return { label, share, fill: ink(el) * f * f / (r.width * r.height), clipped, text: el.textContent };
        };
        const out = [], bar = document.querySelector('.warn-bar');
        if (bar) out.push(one(bar, bar.getBoundingClientRect().height / innerHeight, '頁面警語條'));
        for (const wn of document.querySelectorAll('.ad-warn:not(.car-warn)')) {
          const ad = wn.previousElementSibling.getBoundingClientRect(), wr = wn.getBoundingClientRect();
          out.push(one(wn, wr.height / (ad.height + wr.height), '廣告 ' + wn.parentElement.className.replace(/\s*ad-ph/, '')));
        }
        const car = document.querySelector('.car');
        const cw = car && car.querySelector('.car-warn');
        if (cw) { out.push(one(cw, cw.getBoundingClientRect().height / car.querySelector('.car-track').getBoundingClientRect().height, '首頁輪播')); }
        return out;
      });
      for (const it of items) {
        const ok = it.share >= MIN_SHARE && it.fill >= MIN_FILL && !it.clipped && /禁止酒駕/.test(it.text) && /飲酒過量，有害健康/.test(it.text);
        rows.push(`${ok ? '✓' : '✗'} ${w}×${h} /${path} ${it.label}：佔版面 ${(it.share * 100).toFixed(1)}%、文字 ${(it.fill * 100).toFixed(0)}%${it.clipped ? '、文字被裁切' : ''}`);
        if (!ok) fails.push(rows[rows.length - 1]);
      }
    }
    await page.close();
  }
  await browser.close();
  console.log(rows.join('\n'));
  console.log(fails.length ? `\n✗ ${fails.length} 處警語不符合法規比例` : `\n✓ 全部 ${rows.length} 處警語符合：佔版面 ≥ 10%、文字 ≥ 50%`);
  process.exit(fails.length ? 1 : 0);
})();
