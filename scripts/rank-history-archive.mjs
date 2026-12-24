// 累積每月全國排名（前 100 名），給 API 的 /api/ranking?month= 查詢歷史月份。
// Sakenowa 只提供當月排名，所以每次建置前取回正式網站上的 data/rankings-history.json，加入本月與上月後寫回 data/。
// 用法：node scripts/rank-history-archive.mjs <線上 rankings-history.json>
import { readFile, writeFile } from 'node:fs/promises';
const read = async f => { try { return JSON.parse(await readFile(f, 'utf8')); } catch { return null; } };
const months = {};
const live = process.argv[2] && await read(process.argv[2]);
for (const [ym, list] of Object.entries(live?.months || {})) {
  if (/^\d{6}$/.test(ym) && Array.isArray(list)) months[ym] = list.filter(r => Array.isArray(r) && r.length === 3 && r.every(Number.isFinite)).slice(0, 100);
}
for (const f of ['../data/rankings-prev.json', '../data/rankings.json']) {
  const j = await read(new URL(f, import.meta.url));
  if (j && /^\d{6}$/.test(String(j.yearMonth)) && Array.isArray(j.overall) && j.overall.length)
    months[j.yearMonth] = j.overall.slice(0, 100).map(r => [Number(r.rank), Number(r.brandId), Math.round(Number(r.score) * 1000) / 1000]);
}
// 最多保留 120 個月
const keep = Object.keys(months).sort().slice(-120);
await writeFile(new URL('../data/rankings-history.json', import.meta.url), JSON.stringify({ months: Object.fromEntries(keep.map(k => [k, months[k]])) }));
console.log(`排名歷史：${keep.length} 個月（${keep[0] || '—'}～${keep.at(-1) || '—'}）`);
