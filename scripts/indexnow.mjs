// 用 IndexNow 通知 Bing（ChatGPT、Copilot 的資料來源）、Yandex、Naver 等搜尋引擎「這些頁面有更新」。
// 只送出內容真的有變的頁面：比對這次的 indexnow-pages.json 與上一版。
// 用法：node scripts/indexnow.mjs <這次的 indexnow-pages.json> [上一版 indexnow-pages.json，省略＝全部送出]
// 任何錯誤都只顯示警告，不會讓部署失敗。
import { readFile } from 'node:fs/promises';

const [curFile, oldFile] = process.argv.slice(2);
const done = m => { console.log(m); console.log('::warning::IndexNow：' + m); process.exit(0); };
const sleep = ms => new Promise(r => setTimeout(r, ms));
// 第一個參數可以是檔案，或正式網站上的網址（手動重送用）
const load = async f => {
  if (!/^https:\/\//.test(f)) return readFile(f, 'utf8');
  const r = await fetch(f, { signal: AbortSignal.timeout(30000) });
  return r.text();
};
const curText = await load(curFile);
let cur;
try { cur = JSON.parse(curText); } catch { done('頁面清單不是 JSON（可能被主機防火牆擋下），前 200 字：' + curText.slice(0, 200).replace(/\s+/g, ' ')); }
let old = {};
if (oldFile) try { const o = JSON.parse(await readFile(oldFile, 'utf8')); if (o && typeof o.pages === 'object') old = o.pages; } catch { console.log('沒有上一版紀錄，送出全部頁面'); }

const { key, siteUrl, pages } = cur;
if (!/^[a-f0-9]{32}$/.test(key || '')) done('金鑰格式錯誤');
const site = new URL(siteUrl);
if (site.protocol !== 'https:') done('siteUrl 必須是 https');
const urls = Object.keys(pages).filter(r => old[r] !== pages[r]).map(r => new URL(r, site).href);
console.log(`共 ${Object.keys(pages).length} 頁，有更新 ${urls.length} 頁`);
if (!urls.length) process.exit(0);

// 確認金鑰檔已在正式網站上（搜尋引擎會來核對）
const keyLocation = new URL(key + '.txt', site).href;
try {
  const r = await fetch(keyLocation, { signal: AbortSignal.timeout(20000) });
  if (!r.ok || (await r.text()).trim() !== key) done('正式網站上的金鑰檔不正確：' + keyLocation);
} catch (e) { done('讀不到金鑰檔：' + e.message); }

// 403＝金鑰尚未通過核對（剛上傳時常見）、429＝太頻繁：等一下再試；換另一個入口再試
const ENDPOINTS = ['https://api.indexnow.org/indexnow', 'https://www.bing.com/indexnow'];
for (let i = 0; i < urls.length; i += 10000) {
  const urlList = urls.slice(i, i + 10000);
  let ok = false, last = '';
  for (let attempt = 0; attempt < 4 && !ok; attempt++) {
    if (attempt) { console.log('60 秒後重試…'); await sleep(60000); }
    const ep = ENDPOINTS[attempt % ENDPOINTS.length];
    try {
      const r = await fetch(ep, {
        method: 'POST', headers: { 'Content-Type': 'application/json; charset=utf-8' },
        body: JSON.stringify({ host: site.host, key, keyLocation, urlList }), signal: AbortSignal.timeout(60000),
      });
      const body = (await r.text()).slice(0, 300).replace(/\s+/g, ' ');
      last = `HTTP ${r.status}${body ? '：' + body : ''}`;
      console.log(`${ep} → ${last}（${urlList.length} 個網址）`);
      ok = r.status === 200 || r.status === 202;
      if (r.status === 400 || r.status === 422) break; // 格式或網址錯誤，重試沒用
    } catch (e) { last = e.message; console.log(`${ep} → 失敗：${last}`); }
  }
  if (!ok) done(`送出失敗（${last}）。可在 GitHub Actions 手動執行「IndexNow 重送」`);
  console.log('✓ 已送出');
}
