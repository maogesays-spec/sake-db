// 資料庫 → data/ 檔案，之後照原本方式建置。資料不完整就停止，不會蓋掉現在的網站。
// 用法：node scripts/db-pull.mjs                （讀 SAKEGO_DB_URL、SAKEGO_SYNC_KEY）
//       node scripts/db-pull.mjs <匯出檔.json>  （用後台下載的檔案）
import { readFileSync, writeFileSync, mkdirSync, rmSync } from 'node:fs';
import { join, dirname } from 'node:path';
import { fileURLToPath } from 'node:url';
import YAML from 'yaml';
import { call } from './db-api.mjs';
const ROOT = join(dirname(fileURLToPath(import.meta.url)), '..'), FILE = process.argv[2];
let text, rev = '';
if (FILE) text = readFileSync(FILE, 'utf8');
else { const r = await call('export.php'); text = await r.text(); rev = r.headers.get('x-data-rev') || ''; if (!/^[0-9a-f]{64}$/.test(rev)) throw new Error('匯出沒有版本碼'); }
const x = JSON.parse(text);
if (x.format !== 'sakego-export-1') throw new Error('不是杉玉錄匯出檔');
const F = x.files, need = { areas: ['areas', 40], breweries: ['breweries', 1000], brands: ['brands', 2000], 'flavor-tags': ['tags', 50], 'flavor-charts': ['flavorCharts', 500], 'brand-flavor-tags': ['flavorTags', 1000], rankings: ['overall', 50], 'rankings-history': null, awards: ['awards', 1], 'brands-extra': ['items', 0], sakes: ['items', 0], shops: ['shops', 1] };
// 先全部檢查完才寫檔
for (const [f, n] of Object.entries(need)) { if (!F[f]) throw new Error('缺少 ' + f); if (n && !(Array.isArray(F[f][n[0]]) && F[f][n[0]].length >= n[1])) throw new Error(f + ' 筆數異常'); }
for (const f of Object.keys(F)) if (!(f in need || f === 'rankings-prev' || f === 'site' || f === 'ads' || f === 'shop-plans')) throw new Error('未知的檔案 ' + f);
// 網站設定：後台存過才會有；沒有時沿用 GitHub 上的 data/site.json、ads.json、shop-plans.json
if (F.site && !(/^https:\/\/[a-z0-9.-]+\/$/.test(F.site.siteUrl) && F.site.social && F.site.line)) throw new Error('網站設定不完整');
if (F.ads && !(F.ads.contact && ['carousel', 'railTop', 'railBottom', 'banner', 'sponsors'].every(k => Array.isArray(F.ads[k])))) throw new Error('廣告資料不完整');
if (F['shop-plans'] && !Array.isArray(F['shop-plans'].plans)) throw new Error('店家方案不完整');
for (const g of x.guides) if (!/^[\w-]{1,64}$/.test(g.id)) throw new Error('文章編號不合規則');
const pretty = new Set(['awards', 'brands-extra', 'sakes', 'shops', 'site', 'ads', 'shop-plans']);
for (const [f, v] of Object.entries(F)) writeFileSync(join(ROOT, 'data', f + '.json'), pretty.has(f) ? JSON.stringify(v, null, 2) + '\n' : JSON.stringify(v));
if (!F['rankings-prev']) rmSync(join(ROOT, 'data', 'rankings-prev.json'), { force: true });
const dir = join(ROOT, 'data', 'guides'); rmSync(dir, { recursive: true, force: true }); mkdirSync(dir, { recursive: true }); writeFileSync(join(dir, '.gitkeep'), '');
for (const { id, body, ...m } of x.guides) {
  const fm = Object.fromEntries(Object.entries(m).filter(([, v]) => v !== '' && v !== null));
  writeFileSync(join(dir, id + '.md'), `---\n${YAML.stringify(fm, { lineWidth: 0 })}---\n${body}`);
}
// 專欄舊網址：線上累積的轉址表＋資料庫的紀錄
const RF = join(ROOT, 'live-guide-redirects.json'); let old = {};
try { const j = JSON.parse(readFileSync(RF, 'utf8')); old = j.redirects || j; } catch { /* 第一次沒有 */ }
writeFileSync(RF, JSON.stringify({ redirects: { ...old, ...(x.redirects || {}) } }));
if (rev) writeFileSync(join(ROOT, 'data', 'db-rev.txt'), rev); // 發布後用來判斷資料庫有沒有新變動
console.log(`已套用 ${x.created} 的資料：公開店家 ${F.shops.shops.length}、銘柄 ${F.brands.brands.length}、排名 ${F.rankings.yearMonth}、專欄 ${x.guides.length}`);
