// 產生網站：用 jsdom 執行網站本身的 app.js，為每一頁預先輸出完整 HTML（搜尋引擎與 AI 都讀得到），
// 並產生 sitemap.xml、robots.txt、llms.txt。
//
// 用法：node scripts/build-site.mjs --base / --out _site_cpanel
//       node scripts/build-site.mjs --base /sake-db/ --out _site --noindex   （GitHub Pages 副本，不讓搜尋引擎收錄）
import { readFile, writeFile, mkdir, cp, rm, readdir } from 'node:fs/promises';
import { dirname, join } from 'node:path';
import { fileURLToPath } from 'node:url';
import vm from 'node:vm';
import { createHash } from 'node:crypto';
import { JSDOM, VirtualConsole } from 'jsdom';
import buildGuides from './build-guides.mjs';

const ROOT = join(dirname(fileURLToPath(import.meta.url)), '..');
const arg = (k, d) => { const i = process.argv.indexOf('--' + k); return i > 0 ? process.argv[i + 1] : d; };
const BASE = arg('base', '/').replace(/\/?$/, '/');
const OUT = join(ROOT, arg('out', '_site'));
const NOINDEX = process.argv.includes('--noindex');
const VERSION = (process.env.GITHUB_SHA || 'dev').slice(0, 7);
// IndexNow 金鑰：依協定必須公開放在網站根目錄（不是密碼），用來證明網站擁有權
const INDEXNOW_KEY = 'f11a78d7e823e5165ef1948f20a494c1'; // pragma: allowlist secret（IndexNow 公開金鑰，依協定必須公開）
if (!/^\/[\w\-/]*$/.test(BASE)) throw new Error('base 格式錯誤：' + BASE);

const esc = s => String(s ?? '').replace(/[&<>"']/g, c => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]));
// JSON-LD 放在 <script> 裡：把 < 轉義，避免資料中的 </script> 跳出
const ld = o => `<script type="application/ld+json">${JSON.stringify(o).replace(/</g, '\\u003c')}</script>`;
const t0 = Date.now();
// AdSense 發布商 ID（後台「網站設定」）：只用來產生 ads.txt 與驗證標籤，不載入廣告程式
const PUB = await readFile(join(ROOT, 'data', 'site.json'), 'utf8').then(x => /^pub-\d{16}$/.exec(JSON.parse(x).adsenseId ?? '')?.[0] ?? '');

// 1. 複製靜態檔案
await rm(OUT, { recursive: true, force: true });
await mkdir(OUT, { recursive: true });
for (const f of ['app.js', 'styles.css', 'assets', 'data', 'admin']) await cp(join(ROOT, f), join(OUT, f), { recursive: true });
// 掃條碼查酒：手機沒有內建條碼辨識時才載入（版本固定在 package.json，從本站提供，不連外部網站）
await cp(join(ROOT, 'node_modules/@zxing/library/umd/index.min.js'), join(OUT, 'assets/vendor/zxing.min.js'));

// 1b. 專欄／指南：後台的 Markdown → 已過濾的 HTML、WebP、分享圖、舊網址轉址（見 build-guides.mjs）
const G = await buildGuides({ ROOT, OUT, BASE, live: !NOINDEX });
for (const w of G.warn) console.warn('⚠ 專欄：' + w);

// 1c. 資料檔版本碼：app.js 讀資料時在網址加 ?v=（內容沒變就不變，瀏覽器可沿用快取；變了就一定抓新的）
{
  const files = {};
  const walk = async dir => { for (const e of await readdir(join(OUT, 'data', dir), { withFileTypes: true })) {
    const rel = dir ? dir + '/' + e.name : e.name;
    if (e.isDirectory()) await walk(rel);
    else if (e.name.endsWith('.json') && rel !== 'v.json') files[rel] = createHash('sha256').update(await readFile(join(OUT, 'data', rel))).digest('hex').slice(0, 10);
  } };
  await walk('');
  await writeFile(join(OUT, 'data', 'v.json'), JSON.stringify({ files }));
}

// 2. 範本
// 版本號依檔案內容計算：內容沒變，網址就不變，頁面 HTML 也不變（遠振只需上傳真正有改的檔案）
const fileHash = async f => createHash('sha256').update(await readFile(join(ROOT, f))).digest('hex').slice(0, 10);
const HASH = { css: await fileHash('styles.css'), js: await fileHash('app.js'), ga: await fileHash('assets/ga.js') };
let template = (await readFile(join(ROOT, 'index.html'), 'utf8')).replaceAll('{{BASE}}', BASE).replaceAll('__CSSV__', HASH.css).replaceAll('__JSV__', HASH.js).replaceAll('{{YEAR}}', String(new Date().getFullYear()));
const APP = await readFile(join(ROOT, 'app.js'), 'utf8');

// 3. 在 jsdom 中執行 app.js（資料從輸出資料夾讀取，不連外網）
const ORIGIN = 'https://build.invalid';
const vc = new VirtualConsole();
vc.on('jsdomError', e => { if (!/Not implemented/.test(e.message)) console.error('jsdom:', e.message); });
const dom = new JSDOM(template.replace('{{BODYCLASS}}', ''), { url: ORIGIN + BASE, runScripts: 'outside-only', virtualConsole: vc });
const { window } = dom;
window.fetch = async url => {
  const u = new URL(url, window.location.href);
  if (u.origin !== ORIGIN || !u.pathname.startsWith(BASE)) return { ok: false, status: 404 };
  try {
    const text = await readFile(join(OUT, decodeURIComponent(u.pathname.slice(BASE.length))), 'utf8');
    return { ok: true, status: 200, json: async () => JSON.parse(text) };
  } catch { return { ok: false, status: 404 }; }
};
// 執行的是本 repo 自己的 app.js（不是外部輸入），放進 jsdom 的 VM context
const api = await new Promise(resolve => { window.__SSR__ = resolve; new vm.Script(APP, { filename: 'app.js' }).runInContext(dom.getInternalVMContext()); });
if (!(await api.load())) throw new Error('讀不到 data/ 的 Sakenowa 資料，請先執行 node scripts/fetch-data.mjs');
// 專欄預覽（草稿、排程中也有）：建置時全部預先產生
for (const g of G.items) { const c = api.cleanGuide(JSON.parse(await readFile(join(OUT, 'data', 'guide-preview', g.id + '.json'), 'utf8'))); if (c) api.D.previews.set(c.id, c); }
api.index();
const SITE = api.site(), { D, IDX, U } = api;
// 後台關閉「掃條碼查酒」時，頁首拿掉「掃碼／拍酒標」按鈕
if (!SITE.scanEnabled) template = template.replace(/\s*<a [^>]*data-nav="scan"[^>]*>[\s\S]*?<\/a>/, '');
if (!SITE.siteUrl) console.warn('⚠ data/site.json 沒有設定 siteUrl（正式網址）：不產生 canonical、og:url、sitemap');

// 4. 要預先產生的頁面（只產生有實質內容、要讓搜尋引擎收錄的頁面；其他頁面由 404.html 的程式即時顯示並標記 noindex）
const pages = [['', NaN], ['areas', NaN], ['ranking', NaN], ['awards', NaN], ['advertise', NaN], ['contact', NaN], ['privacy', NaN], ['terms', NaN], ['shops', NaN], ['lookup', NaN], ['join', NaN], ['scan', NaN]];
for (const a of D.areas) if ((IDX.brewByArea.get(a.id) || []).length) pages.push(['area', a.id]);
// 規則與 app.js 的 hasPage() 相同（沒有頁面的銘柄／酒造，頁面上也不會放連結）
for (const b of D.breweries) if (api.hasPage('brewery', b.id)) pages.push(['brewery', b.id]);
for (const b of D.brands) if (api.hasPage('brand', b.id)) pages.push(['brand', b.id]);
for (const id of IDX.sake.keys()) pages.push(['sake', id]);
pages.push(['guide', '']);
for (const c of Object.keys(api.GCATS)) pages.push(['guide', 'category/' + c]);
for (const g of D.guides) pages.push(['guide', g.slug]);
for (const id of D.previews.keys()) pages.push(['guide', 'preview/' + id]);

const sns = api.socialHtml();
function render(k, v, pathOverride) {
  const path = pathOverride || api.pathOf(k || null, v);
  window.history.replaceState(null, '', path);
  api.route();
  // 正式網址：要收錄的頁面指向自己；GitHub Pages 副本指向遠振的正式網址（跨網域 canonical）；不收錄的頁面不宣告
  const m = api.pageMeta(k, v), abs = m.robots.startsWith('index') ? api.abs(path) : '';
  const robots = NOINDEX ? 'noindex,follow' : m.robots;
  const img = m.image ? (/^https:/.test(m.image) ? m.image : api.abs(U()) + m.image) : (SITE.siteUrl ? api.abs(U()) + 'assets/og.jpg' : '');
  const head = [
    `<title>${esc(m.title)}</title>`,
    `<meta name="description" content="${esc(m.desc)}">`,
    `<meta name="robots" content="${robots}">`,
    NOINDEX ? '<meta name="site-noindex" content="1">' : '',
    abs ? `<link rel="canonical" href="${esc(abs)}">` : '',
    `<meta property="og:site_name" content="杉玉錄">`, `<meta property="og:locale" content="zh_TW">`,
    `<meta property="og:type" content="${m.ogType}">`,
    ...m.extra.filter(([, c]) => c).map(([p, c]) => `<meta property="${esc(p)}" content="${esc(c)}">`),
    `<meta property="og:title" content="${esc(m.title)}">`, `<meta property="og:description" content="${esc(m.desc)}">`,
    abs ? `<meta property="og:url" content="${esc(abs)}">` : '',
    img ? `<meta property="og:image" content="${esc(img)}">` : '',
    `<meta name="twitter:card" content="summary_large_image">`, `<meta name="twitter:title" content="${esc(m.title)}">`, `<meta name="twitter:description" content="${esc(m.desc)}">`,
    img ? `<meta name="twitter:image" content="${esc(img)}">` : '',
    // Google Analytics：只放在正式網站（遠振），GitHub 備份網站不追蹤
    SITE.gaId && !NOINDEX ? `<script src="${BASE}assets/ga.js?v=${HASH.ga}" data-ga="${esc(SITE.gaId)}"${SITE.siteUrl ? ` data-host="${esc(new URL(SITE.siteUrl).hostname.replace(/^www\./, ''))}"` : ''}></script>` : '',
    PUB && !NOINDEX ? `<meta name="google-adsense-account" content="ca-${PUB}">` : '',
    ...m.ld.map(o => ld(JSON.parse(JSON.stringify(o)))),
  ].filter(Boolean).join('\n');
  return template
    .replace(/<!--SEO-->[\s\S]*?<!--\/SEO-->/, head)
    .replace(/<!--MAIN-->[\s\S]*?<!--\/MAIN-->/, window.document.getElementById('app').innerHTML)
    .replace('<!--SNS-->', sns)
    .replace('{{BODYCLASS}}', k === '' ? 'luxe' : '');
}

const indexed = [], hashes = {}, lastmod = {};
for (const [k, v] of pages) {
  const html = render(k, v), rel = api.pathOf(k || null, v).slice(BASE.length);
  await mkdir(join(OUT, rel), { recursive: true });
  await writeFile(join(OUT, rel, 'index.html'), html);
  if (api.pageMeta(k, v).robots.startsWith('index')) {
    indexed.push(rel);
    if (api.pageMeta(k, v).lastmod) lastmod[rel] = api.pageMeta(k, v).lastmod;
    // 內容指紋（去掉每次部署都會變的版本號），用來判斷哪些頁面真的有更新、要通知 IndexNow
    hashes[rel] = createHash('sha256').update(html).digest('hex').slice(0, 16);
  }
}
// 網站版本（確認部署用）：https://網域/version.txt
await writeFile(join(OUT, 'version.txt'), `${VERSION}\n${new Date().toISOString()}\n`);
// 404.html：找不到的網址，以及沒有預先產生的銘柄頁，都由這頁載入後用程式即時顯示
await writeFile(join(OUT, '404.html'), render('404', NaN, U('404')));

// 5. sitemap.xml、robots.txt、llms.txt（只有正式網站產生）
if (SITE.siteUrl && !NOINDEX) {
  const today = new Date().toISOString().slice(0, 10);
  await writeFile(join(OUT, 'sitemap.xml'), `<?xml version="1.0" encoding="UTF-8"?>\n<urlset xmlns="http://www.sitemaps.org/schemas/sitemap/0.9">\n${indexed.map(r => `<url><loc>${esc(SITE.siteUrl + r)}</loc><lastmod>${lastmod[r] || today}</lastmod></url>`).join('\n')}\n</urlset>\n`);
  await writeFile(join(OUT, 'robots.txt'), [
    '# 杉玉錄', 'User-agent: *', 'Allow: /', `Disallow: ${BASE}admin/`, `Disallow: ${BASE}search/`, `Disallow: ${BASE}api/`, `Disallow: ${BASE}guide/preview/`, '',
    '# AI 搜尋與助理（GEO）：允許讀取公開內容',
    ...['OAI-SearchBot', 'ChatGPT-User', 'PerplexityBot', 'Perplexity-User', 'ClaudeBot', 'Claude-SearchBot', 'Claude-User', 'Google-Extended', 'Applebot-Extended', 'Bingbot', 'Meta-ExternalFetcher', 'Meta-WebIndexer', 'GPTBot', 'CCBot', 'Googlebot'].flatMap(b => [`User-agent: ${b}`, 'Allow: /', `Disallow: ${BASE}admin/`, `Disallow: ${BASE}search/`, `Disallow: ${BASE}api/`, `Disallow: ${BASE}guide/preview/`, '']),
    `Sitemap: ${SITE.siteUrl}sitemap.xml`, '',
  ].join('\n'));
  if (PUB) await writeFile(join(OUT, 'ads.txt'), `google.com, ${PUB}, DIRECT, f08c47fec0942fa0\n`);
  // IndexNow：金鑰檔＋各頁內容指紋（部署後由 scripts/indexnow.mjs 比對上一版，只通知有更新的頁面）
  await writeFile(join(OUT, INDEXNOW_KEY + '.txt'), INDEXNOW_KEY);
  await writeFile(join(OUT, 'indexnow-pages.json'), JSON.stringify({ siteUrl: SITE.siteUrl, key: INDEXNOW_KEY, pages: hashes }));
  const top = (D.rankings?.overall || []).slice(0, 10).map(r => IDX.brand.get(r.brandId)).filter(Boolean);
  await writeFile(join(OUT, 'llms.txt'), [
    '# 杉玉錄｜日本酒銘柄總覽', '',
    `> 毛哥說的日本酒資料庫。依日本 47 都道府縣整理 ${D.breweries.length} 間酒造、${D.brands.length} 個銘柄，附人氣排名（Sakenowa 使用者打卡數據）、六軸風味圖與 IWC、Kura Master、全國新酒鑑評會得獎紀錄。內容為繁體中文。`, '',
    '## 主要頁面', `- [產地地圖](${SITE.siteUrl}areas/)：各都道府縣的酒造與銘柄數`, `- [人氣排名](${SITE.siteUrl}ranking/)：全國前 100 名與各縣排名`, `- [得獎紀錄](${SITE.siteUrl}awards/)：附原始來源連結`, `- [毛哥說專欄](${SITE.siteUrl}guide/)：選酒、送禮、配餐與台灣購買指南`, '',
    ...(D.guides.length ? ['## 專欄文章（最新在前）', ...D.guides.map(g => `- [${g.title}](${SITE.siteUrl}guide/${g.slug}/)：${g.summary}（最後更新 ${g.updated}）`), ''] : []),
    '## 網址結構', `- 專欄文章：${SITE.siteUrl}guide/{文章網址}/`, `- 縣：${SITE.siteUrl}area/{編號}/`, `- 酒造：${SITE.siteUrl}brewery/{編號}/`, `- 銘柄：${SITE.siteUrl}brand/{編號}/`, '',
    '## 本月人氣前十', ...top.map(b => `- [${b.zh || b.name}](${SITE.siteUrl}brand/${b.id}/)`), '',
    '## 資料來源', '- 酒造、銘柄、排名、風味：Sakenowa 資料計畫（https://sakenowa.com）', '- 得獎紀錄：各賽事官方公告與酒造公告，見各筆紀錄的來源連結', '',
  ].join('\n'));
}
// 6. 杉玉錄 API（PHP，只有遠振正式網站：--api）
if (process.argv.includes('--api')) {
  const r = await (await import('./build-api.mjs')).default({ ROOT, OUT, D, IDX, SITE, VERSION, REGIONS: api.REGIONS });
  console.log(`✓ API：${r.brands} 個銘柄、${r.months} 個月份排名、${r.keys} 把金鑰`);
}
console.log(`✓ ${BASE} → ${OUT}：${pages.length} 頁（收錄 ${indexed.length} 頁）${NOINDEX ? '，全站 noindex' : ''}，${((Date.now() - t0) / 1000).toFixed(1)} 秒`);
window.close();
