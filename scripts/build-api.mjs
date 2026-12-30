// 杉玉錄 API（給 LINE 官方帳號、Meta Muse 等外部程式查詢）：建置時把資料整理成 PHP 陣列檔，
// 由 api/index.php 在遠振主機上回應查詢。只放公開資料（銘柄、酒造、排名、風味、得獎、評分、店家營業資訊），不含任何個人資料。
// 由 build-site.mjs 在加上 --api 時呼叫（只有遠振正式網站需要，GitHub Pages 不能執行 PHP）。
import { readFile, writeFile, mkdir, cp } from 'node:fs/promises';
import { join } from 'node:path';
import { createRequire } from 'node:module';
import { createHash } from 'node:crypto';

const require = createRequire(import.meta.url);
const OpenCC = require('opencc-js');
const jp2tw = OpenCC.Converter({ from: 'jp', to: 'tw' });
const tw2cn = OpenCC.Converter({ from: 'tw', to: 'cn' });

// ---- 配餐規則表（f1 華麗、f2 芳醇、f3 厚重、f4 沉穩、f5 辛口、f6 輕快，0～1）----
// target：理想的風味圖，用來從人氣銘柄中挑出範例；沒寫的軸視為 0.4
export const FOODS = [
  { name: '薑母鴨', aliases: ['薑母鴨', '麻油雞', '燒酒雞', '羊肉爐', '藥燉排骨', '當歸鴨', '進補'], body: '兩派：想解膩選酸度高、冰飲的純米；想暖身選濃醇型（生酛、山廢純米或熟成酒）溫到 40～50°C', acidity: '中高', temp: '解膩派冰飲（5～10°C）；暖身派溫飲（40～50°C）', target: { f2: .75, f3: .7, f4: .6, f5: .45, f1: .2, f6: .2 },
    principle: '薑母鴨兩派：想解膩選酸度高、冰飲的純米；想暖身選濃醇型溫到 40–50°C。' },
  { name: '麻辣鍋', aliases: ['麻辣鍋', '麻辣', '川菜', '辣', '酸菜魚', '水煮魚', '重慶'], body: '清爽辛口型（本釀造、辛口純米）', acidity: '中', temp: '冰飲（5～10°C）', target: { f5: .8, f6: .7, f1: .2, f2: .3, f3: .25 },
    principle: '辣會放大酒精感，選香氣低調、冰涼爽口的辛口酒解膩，避開香氣濃郁的大吟釀。' },
  { name: '燒肉', aliases: ['燒肉', '烤肉', '牛排', '和牛', '牛肉', '豬排', 'bbq', '燒烤'], body: '芳醇旨口型（純米、生酛）', acidity: '高', temp: '常溫或微溫（15～40°C）', target: { f2: .8, f3: .7, f5: .5, f1: .25, f6: .3 },
    principle: '油脂豐厚的肉，配旨味強、酸度明顯的純米酒，酸能洗去油膩，旨味和肉汁相互加乘。' },
  { name: '壽司', aliases: ['壽司', '握壽司', '生魚片', '刺身', '海鮮丼', '丼飯', '日本料理', '割烹'], body: '淡麗清爽型（純米吟釀、吟釀）', acidity: '中低', temp: '冷飲（8～12°C）', target: { f6: .8, f5: .55, f1: .45, f2: .3, f3: .15 },
    principle: '生食的鮮味很細緻，選清爽、香氣適中的淡麗酒，不搶味，讓魚的鮮甜出頭。' },
  { name: '鹽酥雞', aliases: ['鹽酥雞', '鹹酥雞', '炸雞', '炸物', '天婦羅', '唐揚', '炸豬排', '韓式炸雞', '雞排', '臭豆腐', '炸'], body: '辛口爽快型（辛口純米、本釀造、生酒或氣泡酒）', acidity: '中高', temp: '冰飲（5～10°C）', target: { f5: .8, f6: .65, f2: .4, f1: .25 },
    principle: '炸物油脂重，選辛口、帶酸的酒冰涼來喝，一口切油，越吃越順。' },
  { name: '燒鳥', aliases: ['燒鳥', '串燒', '烤雞', '居酒屋', '烤魚', '鹽烤'], body: '辛口純米型', acidity: '中', temp: '常溫或溫飲', target: { f5: .65, f2: .55, f6: .5, f3: .4 },
    principle: '鹽烤選辛口清爽，醬燒選芳醇旨口；炭火香和米香很合，溫一下更好喝。' },
  { name: '生蠔', aliases: ['生蠔', '牡蠣', '海鮮', '貝類', '蛤蜊', '海膽', '螃蟹'], body: '淡麗辛口型（高酸純米、生酛）', acidity: '高', temp: '冰飲（5～10°C）', target: { f5: .8, f6: .7, f1: .3, f2: .35 },
    principle: '貝類的礦物感與鹹鮮，配高酸、辛口的酒最乾淨，能壓住腥味。' },
  { name: '滷味', aliases: ['滷味', '滷肉', '控肉', '東坡肉', '紅燒', '滷肉飯', '醬油'], body: '芳醇熟成型（純米、山廢、熟成酒）', acidity: '中高', temp: '常溫或溫飲', target: { f2: .75, f3: .7, f4: .6, f1: .2 },
    principle: '醬油與滷汁的甘鹹，配有熟成感、旨味厚的酒，風味層次會互相呼應。' },
  { name: '熱炒', aliases: ['熱炒', '快炒', '台菜', '三杯雞', '蚵仔煎', '炒', '宮保', '夜市'], body: '辛口純米型', acidity: '中', temp: '冷飲或常溫', target: { f5: .7, f2: .5, f6: .5, f3: .4 },
    principle: '熱炒重鍋氣與鹹香，選辛口、有米味的純米酒，好搭不挑菜。' },
  { name: '小籠包', aliases: ['小籠包', '港點', '點心', '餃子', '煎餃', '水餃', '燒賣'], body: '旨口純米型', acidity: '中', temp: '常溫或微溫', target: { f2: .6, f4: .5, f6: .5, f5: .45 },
    principle: '肉汁與麵皮的甘甜，配旨味飽滿、口感圓潤的純米酒。' },
  { name: '壽喜燒', aliases: ['壽喜燒', '涮涮鍋', '火鍋', '關東煮', '日式鍋', '鍋物'], body: '芳醇甘口型（純米、純米吟釀）', acidity: '中', temp: '常溫或溫飲', target: { f2: .7, f1: .4, f4: .5, f5: .3 },
    principle: '甜鹹醬汁與牛肉，配帶米甜與旨味的芳醇酒；清湯鍋則選清爽一點的酒。' },
  { name: '拉麵', aliases: ['拉麵', '牛肉麵', '豚骨', '沾麵', '麵'], body: '芳醇辛口型', acidity: '中高', temp: '常溫', target: { f2: .65, f5: .6, f3: .55 },
    principle: '濃湯頭需要有骨架的酒，選芳醇又帶辛口的純米酒，才不會被湯蓋過。' },
  { name: '起司', aliases: ['起司', '乳酪', '起士', 'cheese', '火腿', '生火腿', '西餐'], body: '濃醇熟成型（熟成酒、山廢、貴釀酒）', acidity: '中高', temp: '常溫', target: { f2: .8, f3: .8, f4: .6, f1: .3 },
    principle: '乳製品的濃郁鹹香，配熟成、厚重的日本酒，發酵風味彼此呼應。' },
  { name: '甜點', aliases: ['甜點', '蛋糕', '水果', '冰淇淋', '巧克力', '和菓子'], body: '華麗果香型（大吟釀、貴釀酒、氣泡酒）', acidity: '中', temp: '冰飲', target: { f1: .9, f6: .55, f2: .4, f5: .2 },
    principle: '甜點選果香華麗、帶甜感的酒，或氣泡酒；甜度要能跟上甜點，才不會顯得酸苦。' },
  { name: '沙拉', aliases: ['沙拉', '前菜', '豆腐', '冷盤', '蔬菜', '涼拌'], body: '輕快清爽型（純米吟釀、生酒）', acidity: '中', temp: '冷飲', target: { f6: .8, f1: .55, f5: .45, f3: .15 },
    principle: '清淡的料理配輕快、帶一點果香的酒，清爽不搶味。' },
  { name: '烤鴨', aliases: ['烤鴨', '燒鵝', '燒臘', '叉燒', '烤乳豬'], body: '芳醇華麗型（純米吟釀、純米）', acidity: '中高', temp: '常溫', target: { f2: .7, f1: .5, f3: .5, f5: .4 },
    principle: '鴨皮的油香與甜醬，配兼具香氣和旨味的酒，用酸度收尾。' },
];
export const GENERIC = { body: '純米酒（風味均衡、最好搭）', acidity: '中', temp: '冷飲或常溫',
  principle: '不確定時先選純米酒：清淡的料理配清爽的酒，濃郁的料理配濃醇的酒；油膩的菜選辛口帶酸，辣的菜選冰涼、香氣低調的酒。' };

const AX = ['f1', 'f2', 'f3', 'f4', 'f5', 'f6'];
const vec = t => AX.map(k => t[k] ?? .4);
const dist = (a, b) => Math.sqrt(a.reduce((s, x, i) => s + (x - b[i]) ** 2, 0));

// ---- 搜尋用的字形統一（PHP 端 api/index.php 的 fold() 必須做一樣的事）----
// 全形英數轉半形、片假名轉平假名、轉小寫、簡體與日文新字體轉繁體、去掉空白與標點
const PUNCT = /[\s・·.\-_'’"“”「」『』()（）［］\[\]【】、，,。!！?？~～]+/gu;
export function makeFold(names) {
  const map = {};
  const chars = new Set();
  for (const n of names) for (const c of n) chars.add(c);
  for (const c of chars) {
    const t = jp2tw(c);
    if (t !== c && [...t].length === 1 && !map[c]) map[c] = t;
  }
  for (const c of new Set([...chars, ...Object.values(map)])) {
    const t = map[c] || c, s = tw2cn(t);
    if (s !== t && [...s].length === 1 && !map[s] && s !== c) map[s] = t;
  }
  // 對應目標若本身也會被轉（鏈結），直接展開到最終字
  for (const k of Object.keys(map)) { let v = map[k], n = 0; while (map[v] && map[v] !== v && n++ < 3) v = map[v]; map[k] = v; }
  const fold = s => [...String(s || '')
    .replace(/[\uFF01-\uFF5E]/g, c => String.fromCharCode(c.charCodeAt(0) - 0xFEE0))
    .replace(/[\u30A1-\u30F6]/g, c => String.fromCharCode(c.charCodeAt(0) - 0x60))
    .toLowerCase()].map(c => map[c] || c).join('').replace(PUNCT, '');
  return { map, fold };
}

// JS 值 → PHP 陣列字面值（讓 PHP 的 opcache 直接快取，不必每次解析 JSON）
const php = v => v == null ? 'null'
  : typeof v === 'number' ? (Number.isFinite(v) ? String(v) : 'null')
  : typeof v === 'boolean' ? String(v)
  : typeof v === 'string' ? `'${v.replace(/\\/g, '\\\\').replace(/'/g, "\\'")}'`
  : Array.isArray(v) ? `[${v.map(php).join(',')}]`
  : `[${Object.entries(v).map(([k, x]) => `${/^(0|[1-9]\d{0,9})$/.test(k) ? k : php(k)}=>${php(x)}`).join(',')}]`;

const r3 = x => Number.isFinite(x) ? Math.round(x * 1000) / 1000 : null;
const ymDash = ym => `${ym.slice(0, 4)}-${ym.slice(4, 6)}`;

export default async function buildApi({ ROOT, OUT, D, IDX, SITE, VERSION, REGIONS = [] }) {
  const site = SITE.siteUrl || 'https://www.sakego.com.tw/';
  const { map, fold } = makeFold([...D.brands, ...D.breweries, ...D.areas].flatMap(o => [o.name, o.zh || ''])
    .concat(FOODS.flatMap(f => [f.name, ...f.aliases]), REGIONS.map(r => r[0])));

  const areas = {}, breweries = {}, brands = {};
  for (const a of D.areas) areas[a.id] = { ja: a.name, zh: a.zh || a.name };
  for (const b of D.breweries) breweries[b.id] = { ja: b.name, zh: b.zh || b.name, area: b.areaId };

  // 範例銘柄的候選：有風味圖、且有全國或縣內排名（越前面越優先）
  const rankOf = id => IDX.overall.get(id)?.rank ?? (IDX.areaRank.get(id) ? 100 + IDX.areaRank.get(id).rank * 5 : 999);
  const cands = D.brands.filter(b => D.charts.has(b.id) && (IDX.overall.has(b.id) || IDX.areaRank.has(b.id)))
    .map(b => ({ id: b.id, brewery: b.breweryId, v: AX.map(k => D.charts.get(b.id)[k]), rank: rankOf(b.id) }));
  const examples = target => {
    const t = vec(target), seen = new Set();
    return cands.map(c => ({ ...c, s: dist(c.v, t) + Math.min(c.rank, 400) * 0.0006 })).sort((x, y) => x.s - y.s)
      .filter(c => !seen.has(c.brewery) && seen.add(c.brewery)).slice(0, 5).map(c => c.id);
  };
  const pairing = FOODS.map(f => ({ name: f.name, keys: [...new Set([f.name, ...f.aliases].map(fold))], body: f.body, acidity: f.acidity, temp: f.temp, principle: f.principle, examples: examples(f.target) }));
  // 每個銘柄「適合配餐」：風味圖最接近的三種料理
  const foodsFor = chart => { const v = AX.map(k => chart[k]); return FOODS.map(f => [f.name, dist(v, vec(f.target))]).sort((a, b) => a[1] - b[1]).slice(0, 3).map(x => x[0]); };

  const shopsBy = IDX.shopsByBrand || new Map();
  // 付費版位（下架與過期的店家在載入時已排除）；清單已依版位排序
  const tierOf = s => s.tier || '免費';
  for (const b of D.brands) {
    const o = IDX.overall.get(b.id), ar = IDX.areaRank.get(b.id), ch = D.charts.get(b.id), ex = D.extra.get(b.id);
    brands[b.id] = {
      ja: b.name, zh: b.zh || b.name, brewery: b.breweryId,
      rank: o?.rank ?? null, score: r3(o?.score ?? ar?.score), area_rank: ar?.rank ?? null,
      tags: (D.brandTags.get(b.id) || []).map(t => D.tags.get(t)).filter(Boolean).slice(0, 10),
      chart: ch ? Object.fromEntries(AX.map(k => [k, r3(ch[k])])) : null,
      desc: ex?.description || '',
      twPrice: ex?.twPrice || '', twAvail: ex?.twAvail || '',
      guides: (IDX.guidesByBrand?.get(b.id) || []).slice(0, 3).map(g => ({ title: g.title, url: SITE.siteUrl + 'guide/' + g.slug + '/', summary: g.summary })),
      foods: ch ? foodsFor(ch) : [],
      awards: (IDX.awardsByBrand.get(b.id) || []).map(a => ({ year: a.year || null, competition: a.competition, award: a.award, product: a.product || '', category: a.category || '' })),
      sakes: (IDX.sakesByBrand?.get(b.id) || []).map(s => ({ id: s.id, name: s.name, jan: s.jan || null, grade: s.grade, score: s.score, polish: s.polish, abv: s.abv || null, ml: s.ml, rice: s.rice || null, summary: s.summary || null, comment: s.comment || null, date: s.date, smv: s.smv || null, acidity: s.acidity || null, ...(s.source === 'musubi' ? { credit: '酒款規格：酒結び（Sake-Musubi）石川縣開放資料 https://www.find-sake.me/open-data/ CC BY 4.0' } : {}) })),
      shops: (shopsBy.get(b.id) || []).map(s => { const t = tierOf(s); return { name: s.name, type: s.type, city: s.city, address: s.address || '', phone: s.phone || '', url: s.url, tier: t, sponsored: t !== '免費' || !!s.slots?.[b.id]?.[1] }; }),
    };
  }
  // 附近店家（有座標的店家；LINE 位置訊息、Muse 用）
  const shopsGeo = (D.shops || []).filter(x => x.lat != null).map(x => ({ name: x.name, type: x.type, city: x.city, address: x.address, url: x.url, phone: x.phone,
    lat: x.lat, lng: x.lng, tier: tierOf(x), brands: x.brandIds.filter(id => brands[id]), slots: x.slots || {} }));
  const boostKm = D.shopPlans?.boostKm ?? 5;
  // 第二版：酒造搜尋、得獎、地區
  const brewSearch = D.breweries.map(w => [w.id, fold(w.name) + '|' + fold(w.zh)]);
  const brewBrands = {};
  for (const b of D.brands) (brewBrands[b.breweryId] ||= []).push(b.id);
  const awards = D.awards.map(a => ({ year: a.year || null, competition: a.competition, award: a.award, product: a.product || '', category: a.category || '',
    brand: a.brand_zh || a.brand || '', brewery: a.brewery_zh || a.brewery || '', prefecture: a.prefecture || '', brand_id: a._brandId || null, source: /^https:\/\//.test(a.source || '') ? a.source : '' }));
  const areaByJa = new Map(D.areas.map(a => [a.name, a.id]));
  const regions = REGIONS.map(([name, list]) => ({ name, key: fold(name), areas: list.map(n => areaByJa.get(n)).filter(Boolean) }));
  // 搜尋索引：[銘柄 id, 銘柄名（統一字形）, 酒造名（統一字形）]
  const search = D.brands.map(b => { const w = IDX.brewery.get(b.breweryId); return [b.id, fold(b.name) + '|' + fold(b.zh), w ? fold(w.name) + '|' + fold(w.zh) : '']; });

  // 排名：本月、上月、以及 data/rankings-history.json 累積的歷史月份（只保留全國前 100）
  const months = {};
  const slim = list => list.slice(0, 100).map(r => [r.rank, r.brandId, r3(r.score)]);
  try {
    const h = JSON.parse(await readFile(join(ROOT, 'data/rankings-history.json'), 'utf8'));
    for (const [ym, list] of Object.entries(h.months || {})) if (/^\d{6}$/.test(ym) && Array.isArray(list)) months[ymDash(ym)] = list.filter(r => Array.isArray(r) && r.length === 3 && r.every(Number.isFinite));
  } catch { }
  if (D.prev?.yearMonth) months[ymDash(D.prev.yearMonth)] = slim(D.prev.overall);
  if (D.rankings?.yearMonth) months[ymDash(D.rankings.yearMonth)] = slim(D.rankings.overall);
  const latest = Object.keys(months).sort().pop() || '';

  // API 金鑰：repo 只存 SHA-256 雜湊（看不出原本的金鑰），停用就把 enabled 改成 false
  const keys = {};
  try {
    const j = JSON.parse(await readFile(join(ROOT, 'data/api-keys.json'), 'utf8'));
    for (const k of j.keys || []) if (k && k.enabled !== false && /^[0-9a-f]{64}$/.test(k.sha256)) keys[k.sha256] = String(k.name || '');
  } catch { }

  const data = { v: VERSION + '-' + createHash('sha256').update(JSON.stringify([brands, months, pairing])).digest('hex').slice(0, 8),
    site, scan: SITE.scanEnabled !== false, fold: map, areas, breweries, brands, search, months, latest, pairing, generic: GENERIC, brewSearch, brewBrands, awards, regions, shopsGeo, boostKm,
    guides: Object.fromEntries((D.guides || []).map(g => [g.slug, g.title])) };
  const dir = join(OUT, 'api');
  await mkdir(join(dir, '_data'), { recursive: true });
  await mkdir(join(dir, '_cache'), { recursive: true });
  await writeFile(join(dir, '_data', 'data.php'), `<?php\n// 建置時產生，請勿手動修改\nreturn ${php(data)};\n`);
  await writeFile(join(dir, '_data', 'keys.php'), `<?php\n// API 金鑰的 SHA-256 雜湊（來源：data/api-keys.json）\nreturn ${php(keys)};\n`);
  await writeFile(join(dir, '_cache', '.keep'), '');
  for (const f of ['index.php', 'lib.php', 'line.php', '.htaccess', 'openapi.json']) await cp(join(ROOT, 'api-src', f), join(dir, f));
  await writeFile(join(dir, '_data', '.htaccess'), 'Require all denied\n<IfModule !mod_authz_core.c>\n  Deny from all\n</IfModule>\n');
  await writeFile(join(dir, '_cache', '.htaccess'), 'Require all denied\n<IfModule !mod_authz_core.c>\n  Deny from all\n</IfModule>\n');
  return { brands: D.brands.length, months: Object.keys(months).length, keys: Object.keys(keys).length };
}
