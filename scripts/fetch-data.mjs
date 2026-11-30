// 下載 Sakenowa 公開資料到 data/ 。用法：node scripts/fetch-data.mjs  (Node 18+)
import { writeFile, mkdir } from 'node:fs/promises';
const BASE = 'https://muro.sakenowa.com/sakenowa-data/api/';
const ENDPOINTS = ['areas', 'breweries', 'brands', 'rankings', 'flavor-charts', 'flavor-tags', 'brand-flavor-tags'];
const dir = new URL('../data/', import.meta.url);
await mkdir(dir, { recursive: true });
for (const e of ENDPOINTS) {
  const res = await fetch(BASE + e);
  if (!res.ok) throw new Error(`${e}: HTTP ${res.status}`);
  const text = await res.text();
  JSON.parse(text);
  await writeFile(new URL(`${e}.json`, dir), text);
  console.log(`✓ ${e}.json  ${(text.length / 1024).toFixed(0)} KB`);
}
console.log('完成。執行 npx serve . 或 python3 -m http.server 後開啟 http://localhost:3000 / :8000');
