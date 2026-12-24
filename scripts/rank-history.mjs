// 保存上個月的排名，讓網站顯示名次升降（▲▼、NEW、本月升降）。
// Sakenowa 只提供當月排名，所以每次建置前先取回正式網站上的排名：
//   - 線上的 rankings.json 月份 ≠ 新下載的月份 → 線上那份就是上個月，存成 data/rankings-prev.json
//   - 月份相同（同月內再次部署）→ 沿用線上的 rankings-prev.json
// 用法：node scripts/rank-history.mjs <線上 rankings.json> <線上 rankings-prev.json>
import { readFile, writeFile } from 'node:fs/promises';

const [liveCur, livePrev] = process.argv.slice(2);
const read = async f => { try { const j = JSON.parse(await readFile(f, 'utf8')); return j && /^\d{6}$/.test(String(j.yearMonth)) && Array.isArray(j.overall) && j.overall.length ? j : null; } catch { return null; } };
const now = await read(new URL('../data/rankings.json', import.meta.url));
if (!now) { console.log('沒有本月排名，略過'); process.exit(0); }
const cur = liveCur && await read(liveCur), prev = livePrev && await read(livePrev);
const pick = cur && cur.yearMonth < now.yearMonth ? cur : prev && prev.yearMonth < now.yearMonth ? prev : null;
if (!pick) { console.log(`本月 ${now.yearMonth}：沒有更早月份的排名，暫不顯示名次升降`); process.exit(0); }
// 只保留需要的欄位
const slim = r => ({ rank: Number(r.rank), score: Number(r.score), brandId: Number(r.brandId) });
await writeFile(new URL('../data/rankings-prev.json', import.meta.url), JSON.stringify({ yearMonth: String(pick.yearMonth), overall: pick.overall.map(slim), areas: (pick.areas || []).map(a => ({ areaId: Number(a.areaId), ranking: (a.ranking || []).map(slim) })) }));
console.log(`上月排名 ${pick.yearMonth} → data/rankings-prev.json（本月 ${now.yearMonth}）`);
