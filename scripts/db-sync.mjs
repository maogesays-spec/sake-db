// 把 fetch-data.mjs 剛下載的 Sakenowa 資料寫進資料庫。資料庫端會先完整檢查，不合格就全部不寫，並讓這次發布停止。
import { readFileSync } from 'node:fs';
import { call } from './db-api.mjs';
const x = {};
for (const f of ['areas', 'breweries', 'brands', 'flavor-tags', 'flavor-charts', 'brand-flavor-tags', 'rankings']) x[f] = JSON.parse(readFileSync(new URL(`../data/${f}.json`, import.meta.url), 'utf8'));
const r = await (await call('import.php', JSON.stringify(x))).json();
if (!['updated', 'unchanged'].includes(r.result)) throw new Error('資料庫回應不正確');
console.log(r.result === 'updated' ? `Sakenowa 資料已更新（排名 ${x.rankings.yearMonth}）` : 'Sakenowa 資料沒有變動');
