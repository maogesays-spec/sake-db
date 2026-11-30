// 下載 Sakenowa 公開資料到 data/，並加上繁體中文名稱（zh 欄位）。
// 用法：npm ci && node scripts/fetch-data.mjs   (Node 18+)
import { writeFile, mkdir } from 'node:fs/promises';
import { createRequire } from 'node:module';
const require = createRequire(import.meta.url);
const OpenCC = require('opencc-js');

const BASE = 'https://muro.sakenowa.com/sakenowa-data/api/';
const ENDPOINTS = ['areas', 'breweries', 'brands', 'rankings', 'flavor-charts', 'flavor-tags', 'brand-flavor-tags'];
const dir = new URL('../data/', import.meta.url);

// 日本新字體 → 台灣繁體；OpenCC 沒處理的字另外補
const jp2tw = OpenCC.Converter({ from: 'jp', to: 'tw' });
const EXTRA = { 姫: '姬', 騨: '驒', 弾: '彈', 渓: '溪', 鉄: '鐵', 竜: '龍' };
// 這些字在酒名中應保留原字（OpenCC 會把 御→禦、峯→峰、桝→枡、岳→嶽）
const KEEP = new Set(['御', '峯', '桝', '岳']);
const zh = s => {
  const src = String(s ?? ''), out = jp2tw(src);
  const a = [...src], b = [...out];
  const kept = a.length === b.length ? b.map((c, i) => KEEP.has(a[i]) ? a[i] : c).join('') : out.replace(/禦/g, '御');
  return kept.replace(/[姫騨弾渓鉄竜]/g, c => EXTRA[c]);
};

// 風味標籤（多為假名）的中文對照；沒有對照的標籤只做漢字轉換
const TAG_ZH = {
  'フルーティー': '果香', 'フルーティ': '果香', 'フレッシュ': '清新', 'ジューシー': '多汁', 'ジューシ': '多汁',
  'すっきり': '清爽', 'スッキリ': '清爽', 'さっぱり': '爽口', 'まろやか': '圓潤', 'なめらか': '滑順', 'しっかり': '紮實',
  'キレ': '俐落', 'キレがある': '收尾俐落', 'ドライ': '辛口', '辛口': '辛口', '甘口': '甘口', '甘い': '甘', '甘み': '甘味',
  '旨味': '鮮味', '旨み': '鮮味', 'うまみ': '鮮味', '米の旨味': '米的鮮味', '酸味': '酸味', '苦味': '苦味', '渋み': '澀味',
  'コク': '醇厚', 'ガス感': '微氣泡', '微発泡': '微氣泡', '発泡': '氣泡', 'シュワシュワ': '氣泡感', 'ピリピリ': '刺口',
  '華やか': '華麗', '芳醇': '芳醇', '濃醇': '濃醇', '淡麗': '淡麗', '重厚': '厚重', '軽快': '輕快', '穏やか': '沉穩',
  '香り': '香氣', '吟醸香': '吟釀香', '上立ち香': '上立香', '含み香': '含香', '余韻': '餘韻', '後味': '尾韻',
  'バナナ': '香蕉', 'メロン': '哈密瓜', 'リンゴ': '蘋果', 'りんご': '蘋果', '林檎': '蘋果', 'マスカット': '麝香葡萄', 'ぶどう': '葡萄',
  'パイン': '鳳梨', 'パイナップル': '鳳梨', 'もも': '桃子', '桃': '桃子', '洋梨': '西洋梨', 'ラ・フランス': '西洋梨', '柑橘': '柑橘',
  'グレープフルーツ': '葡萄柚', 'レモン': '檸檬', 'ライチ': '荔枝', 'いちご': '草莓', 'ヨーグルト': '優格', '乳酸': '乳酸',
  'セメダイン': '乙酸乙酯香', 'ナッツ': '堅果', 'カラメル': '焦糖', 'ハチミツ': '蜂蜜', '蜂蜜': '蜂蜜', '熟成': '熟成', '熟成感': '熟成感',
  '米': '米', 'お米': '米', '米感': '米感', '水のよう': '如水', '透明感': '透明感', '綺麗': '乾淨', 'きれい': '乾淨', '上品': '高雅',
  '食中酒': '佐餐酒', '燗': '溫飲', 'お燗': '溫飲', '冷酒': '冷飲', '常温': '常溫', 'ロック': '加冰', '飲みやすい': '好入口',
};
const tagZh = t => TAG_ZH[t] ?? zh(t);

await mkdir(dir, { recursive: true });
const raw = {};
for (const e of ENDPOINTS) {
  const res = await fetch(BASE + e);
  if (!res.ok) throw new Error(`${e}: HTTP ${res.status}`);
  raw[e] = await res.json();
}

// 加上 zh 欄位，原本的 name/tag 保留（比對與日文原名顯示用）
for (const a of raw.areas.areas ?? []) a.zh = zh(a.name);
for (const b of raw.breweries.breweries ?? []) b.zh = zh(b.name);
for (const b of raw.brands.brands ?? []) b.zh = zh(b.name);
for (const t of raw['flavor-tags'].tags ?? []) t.zh = tagZh(t.tag);

for (const e of ENDPOINTS) {
  const text = JSON.stringify(raw[e]);
  await writeFile(new URL(`${e}.json`, dir), text);
  console.log(`✓ ${e}.json  ${(text.length / 1024).toFixed(0)} KB`);
}

// 診斷：印出各檔案的格式與第一筆資料，以及所有風味標籤，方便核對
console.log('\n--- 資料格式 ---');
for (const e of ENDPOINTS) {
  const j = raw[e];
  const keys = Object.keys(j);
  const first = keys.map(k => Array.isArray(j[k]) ? `${k}[${j[k].length}] ${JSON.stringify(j[k][0])?.slice(0, 160)}` : `${k}=${JSON.stringify(j[k])?.slice(0, 60)}`);
  console.log(`${e}: ${first.join(' | ')}`);
}
console.log('\n--- 風味標籤（原文 → 中文）---');
console.log((raw['flavor-tags'].tags ?? []).map(t => `${t.id}:${t.tag}→${t.zh}`).join('  '));
