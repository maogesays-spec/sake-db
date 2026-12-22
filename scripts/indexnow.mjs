// 部署到遠振後，用 IndexNow 通知 Bing（ChatGPT、Copilot 的資料來源）、Yandex、Naver 等搜尋引擎「這些頁面有更新」。
// 只送出內容真的有變的頁面：比對這次建置的 indexnow-pages.json 與部署前線上的舊版。
// 用法：node scripts/indexnow.mjs <網站資料夾> <舊版 indexnow-pages.json>
// 任何錯誤都只顯示警告，不會讓部署失敗。
import { readFile } from 'node:fs/promises';
import { join } from 'node:path';

const [dir = '_site_cpanel', oldFile = 'old-indexnow-pages.json'] = process.argv.slice(2);
const warn = m => { console.log('::warning::IndexNow：' + m); process.exit(0); };
const cur = JSON.parse(await readFile(join(dir, 'indexnow-pages.json'), 'utf8'));
let old = {};
try { const o = JSON.parse(await readFile(oldFile, 'utf8')); if (o && typeof o.pages === 'object') old = o.pages; } catch { console.log('沒有舊版紀錄，送出全部頁面'); }

const { key, siteUrl, pages } = cur;
if (!/^[a-f0-9]{32}$/.test(key || '')) warn('金鑰格式錯誤');
const site = new URL(siteUrl);
if (site.protocol !== 'https:') warn('siteUrl 必須是 https');
const urls = Object.keys(pages).filter(r => old[r] !== pages[r]).map(r => new URL(r, site).href);
console.log(`共 ${Object.keys(pages).length} 頁，有更新 ${urls.length} 頁`);
if (!urls.length) process.exit(0);

// 確認金鑰檔已上傳到正式網站（搜尋引擎會來核對）
const keyLocation = new URL(key + '.txt', site).href;
try {
  const r = await fetch(keyLocation, { signal: AbortSignal.timeout(20000) });
  if (!r.ok || (await r.text()).trim() !== key) warn('正式網站上的金鑰檔不正確：' + keyLocation);
} catch (e) { warn('讀不到金鑰檔：' + e.message); }

for (let i = 0; i < urls.length; i += 10000) {
  const urlList = urls.slice(i, i + 10000);
  try {
    const r = await fetch('https://api.indexnow.org/indexnow', {
      method: 'POST', headers: { 'Content-Type': 'application/json; charset=utf-8' },
      body: JSON.stringify({ host: site.host, key, keyLocation, urlList }), signal: AbortSignal.timeout(60000),
    });
    console.log(`IndexNow 回應 ${r.status}（${urlList.length} 個網址）${r.status === 200 || r.status === 202 ? '：已送出' : ''}`);
    if (r.status >= 400) warn(`送出失敗，HTTP ${r.status}：${(await r.text()).slice(0, 200)}`);
  } catch (e) { warn('送出失敗：' + e.message); }
}
