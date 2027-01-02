{
'use strict';
const API = 'https://muro.sakenowa.com/sakenowa-data/api/';
const FILES = ['areas', 'breweries', 'brands', 'rankings', 'flavor-charts', 'flavor-tags', 'brand-flavor-tags'];
const app = document.getElementById('app');
// 網站根路徑：遠振是 /，GitHub Pages 是 /sake-db/（建置時寫進 <meta name="base-path">）
const BASE = (() => { const v = document.querySelector('meta[name="base-path"]')?.content || '/'; return /^\/[\w\-/]*$/.test(v) ? v.replace(/\/?$/, '/') : '/'; })();
const SAKE_ID = /^\d{6}-\d{3}$/;
// JAN 條碼（EAN-8、UPC-A、EAN-13）：檢查碼正確才顯示
const janOk = v => { if (!/^(\d{8}|\d{12}|\d{13})$/.test(v)) return false; const d = [...v].map(Number), c = d.pop(); const t = d.reverse().reduce((a, x, i) => a + x * (i % 2 ? 1 : 3), 0); return (10 - t % 10) % 10 === c; };
const U = (k, id) => BASE + (k ? `${k}/` + (id != null ? `${id}/` : '') : '');
// 每頁的網址（專欄的參數是文字：文章網址、category/分類、preview/編號）
const pathOf = (k, v) => k === 'guide' ? U('guide') + (v ? v + '/' : '') : U(k || null, Number.isFinite(v) || (k === 'sake' && typeof v === 'string') ? v : null);
const asset = p => /^data\//.test(p || '') ? BASE + p : p;
const esc = s => String(s ?? '').replace(/[&<>"']/g, c => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]));
const fmt = n => Number(n).toLocaleString('zh-Hant');

// ---------- 地方區分 & 磚塊地圖座標 [col,row,w,h] ----------
const REGIONS = [
  ['北海道', ['北海道']],
  ['東北', ['青森県', '岩手県', '宮城県', '秋田県', '山形県', '福島県']],
  ['關東', ['茨城県', '栃木県', '群馬県', '埼玉県', '千葉県', '東京都', '神奈川県']],
  ['北陸・甲信越', ['新潟県', '富山県', '石川県', '福井県', '山梨県', '長野県']],
  ['東海', ['岐阜県', '静岡県', '愛知県', '三重県']],
  ['近畿', ['滋賀県', '京都府', '大阪府', '兵庫県', '奈良県', '和歌山県']],
  ['中國', ['鳥取県', '島根県', '岡山県', '広島県', '山口県']],
  ['四國', ['徳島県', '香川県', '愛媛県', '高知県']],
  ['九州・沖繩', ['福岡県', '佐賀県', '長崎県', '熊本県', '大分県', '宮崎県', '鹿児島県', '沖縄県']]
];
const TILES = {
  北海道: [12, 0, 2, 2], 青森: [12, 2], 秋田: [11, 3], 岩手: [12, 3], 山形: [11, 4], 宮城: [12, 4],
  石川: [8, 5], 富山: [9, 5], 新潟: [10, 5], 福島: [11, 5],
  島根: [3, 6], 鳥取: [4, 6], 福井: [7, 6], 岐阜: [8, 6], 長野: [9, 6], 群馬: [10, 6], 栃木: [11, 6], 茨城: [12, 6],
  山口: [2, 7], 広島: [3, 7], 岡山: [4, 7], 兵庫: [5, 7], 京都: [6, 7], 滋賀: [7, 7], 愛知: [8, 7], 山梨: [9, 7], 埼玉: [10, 7], 東京: [11, 7], 千葉: [12, 7],
  佐賀: [0, 8], 福岡: [1, 8], 大分: [2, 8], 愛媛: [3, 8], 香川: [4, 8], 徳島: [5, 8], 大阪: [6, 8], 奈良: [7, 8], 三重: [8, 8], 静岡: [9, 8], 神奈川: [10, 8],
  長崎: [0, 9], 熊本: [1, 9], 宮崎: [2, 9], 高知: [4, 9], 和歌山: [6, 9],
  鹿児島: [1, 10], 沖縄: [0, 11]
};
const short = n => n === '北海道' ? n : String(n).replace(/[都府県縣]$/, '');
// 顯示用繁體名稱（fetch-data.mjs 產生的 zh 欄位）；沒有時用原文
const Z = o => o?.zh || o?.name || '';
// 日文原名與繁體不同時，顯示原名
const ja = o => o?.zh && o.zh !== o.name ? `<p class="lede" lang="ja" style="font-size:14px">日文原名：${esc(o.name)}</p>` : '';
const FLAVORS = ['華麗', '芳醇', '厚重', '沉穩', '辛口', '輕快'];

// ---------- 資料 ----------
const D = { areas: [], breweries: [], brands: [], rankings: null, charts: new Map(), tags: new Map(), brandTags: new Map(), awards: [], extra: new Map(), shops: [], sakes: [], guides: [], guideRedirects: {}, previews: new Map() };
const IDX = {};

// 外部資料一律視為不可信：數字欄位強制轉成數字、文字欄位轉成字串，避免被塞入 HTML
const num = v => { const n = Number(v); return Number.isFinite(n) ? n : NaN; };
const str = v => v == null ? '' : String(v);
// 上架開關＋起訖日期（台灣日期，含當天）：關閉、還沒開始或已經結束就不顯示
const twToday = () => new Date(Date.now() + 8 * 3600e3).toISOString().slice(0, 10);
const ymd = v => /^\d{4}-\d{2}-\d{2}$/.test(String(v ?? '').trim()) ? String(v).trim() : '';
const live = x => x && x.enabled !== false && (!ymd(x.from) || ymd(x.from) <= twToday()) && (!ymd(x.until) || ymd(x.until) >= twToday());
const imgPath = v => str(v).trim().replace(/^\/+(?=data\/)/, '');
const arr = v => Array.isArray(v) ? v : [];
const okId = o => Number.isInteger(o.id) && o.id >= 0;
function cleanAward(a) {
  if (!a || typeof a !== 'object') return null;
  const o = {};
  for (const k of ['competition', 'award', 'brand', 'brand_zh', 'brewery', 'brewery_zh', 'prefecture', 'product', 'category', 'source', 'note']) if (a[k] != null) o[k] = str(a[k]);
  o.year = Number.isInteger(num(a.year)) ? num(a.year) : '';
  if (a.brandId != null && Number.isInteger(num(a.brandId))) o.brandId = num(a.brandId);
  return o;
}
function ingest(json) {
  if (!json || typeof json !== 'object') return;
  if (Array.isArray(json) || Array.isArray(json.awards)) { D.awards = arr(json.awards ?? json).map(cleanAward).filter(Boolean); return; }
  if (json.areas && !json.overall) D.areas = arr(json.areas).map(a => ({ id: num(a.id), name: str(a.name), zh: str(a.zh) })).filter(okId);
  if (json.breweries) D.breweries = arr(json.breweries).map(b => ({ id: num(b.id), name: str(b.name), zh: str(b.zh), areaId: num(b.areaId) })).filter(okId);
  if (json.brands) D.brands = arr(json.brands).map(b => ({ id: num(b.id), name: str(b.name), zh: str(b.zh), breweryId: num(b.breweryId), own: b.own === true })).filter(okId);
  if (json.overall) D.rankings = cleanRankings(json);
  if (json.flavorCharts) D.charts = new Map(arr(json.flavorCharts).map(c => [num(c.brandId), { f1: num(c.f1), f2: num(c.f2), f3: num(c.f3), f4: num(c.f4), f5: num(c.f5), f6: num(c.f6) }]));
  if (json.tags) D.tags = new Map(arr(json.tags).map(t => [num(t.id), str(t.zh || t.tag)]));
  if (json.flavorTags) D.brandTags = new Map(arr(json.flavorTags).map(t => [num(t.brandId), arr(t.tagIds).map(num)]));
}

function cleanRankings(json) {
  const rk = r => ({ rank: num(r.rank), score: num(r.score), brandId: num(r.brandId) });
  return { yearMonth: /^\d{6}$/.test(str(json?.yearMonth)) ? str(json.yearMonth) : '', overall: arr(json?.overall).map(rk), areas: arr(json?.areas).map(a => ({ areaId: num(a.areaId), ranking: arr(a.ranking).map(rk) })) };
}
// 資料檔版本碼（data/v.json，建置時依內容計算）：網址帶 ?v=，資料一變網址就變，
// 避免瀏覽器或 Google 的轉譯程式拿快取裡的舊資料（例如新文章被舊的 guides.json 判成找不到 → noindex）
let DV = null;
const dataUrl = url => {
  if (!url.startsWith(BASE + 'data/') || url.includes('?')) return url;
  const f = url.slice(BASE.length + 5), v = DV && DV[f];
  return url + '?v=' + (typeof v === 'string' && /^[0-9a-f]{6,16}$/.test(v) ? v : 'd' + twToday());
};
async function getJSON(url) { const r = await fetch(dataUrl(url)); if (!r.ok) throw new Error(url + ' ' + r.status); return r.json(); }

async function load() {
  let ok = false;
  try { const j = await getJSON(BASE + 'data/v.json?t=' + Date.now()); if (j && typeof j.files === 'object') DV = j.files; } catch (e) { }
  for (const base of [BASE + 'data/', API]) {
    try {
      const all = await Promise.all(FILES.map(f => getJSON(base + f + (base === API ? '' : '.json'))));
      all.forEach(ingest); ok = true; break;
    } catch (e) { /* 試下一個來源 */ }
  }
  // 其餘資料同時載入（互不相依）：比一個接一個快，Google 轉譯時也較能在時限內抓完
  const P = [];
  P.push((async () => { try { ingest(await getJSON(BASE + 'data/awards.json')); } catch (e) { } })());
  // 上個月的排名（每月更新時保存，用來顯示名次升降；第一次更新前沒有）
  P.push((async () => { try { const p = cleanRankings(await getJSON(BASE + 'data/rankings-prev.json')); if (p.yearMonth && p.overall.length) D.prev = p; } catch (e) { } })());
  P.push((async () => { try { SITE = cleanSite(await getJSON(BASE + 'data/site.json')); } catch (e) { } })());
  P.push((async () => { try {
    const m = await getJSON(BASE + 'data/japan-map.json');
    const prefs = arr(m.prefectures).filter(p => /^[MmLlHhVvCcSsQqTtAaZz0-9.,\s\-eE]+$/.test(str(p.d))).map(p => ({ id: str(p.id).replace(/[^a-z]/g, ''), name: str(p.name), d: str(p.d) }));
    if (prefs.length > 40) D.map = { vb: /^[\d.\s-]+$/.test(str(m.viewBox)) ? str(m.viewBox) : '0 0 438 516', prefs };
  } catch (e) { } })());
  P.push((async () => { try {
    const j = await getJSON(BASE + 'data/ads.json');
    // 指定投放：縣／酒造／銘柄編號，逗號分隔；空白代表全站
    const ids = v => (Array.isArray(v) ? v : str(v).split(/[,，、\s]+/)).filter(s => String(s).trim() !== '').map(num).filter(n => Number.isInteger(n) && n >= 0);
    const ad = a => a && typeof a === 'object' ? { ...Object.fromEntries(['image', 'href', 'advertiser', 'title', 'text', 'cta'].map(k => [k, k === 'image' ? imgPath(a[k]) : str(a[k])])),
      areaIds: ids(a.areaIds), breweryIds: ids(a.breweryIds), brandIds: ids(a.brandIds), warn: a.warn !== false } : null;
    const list = (...xs) => xs.flatMap(arr).filter(live).map(ad).filter(Boolean);
    ADS = { contact: { email: str(j.contact?.email), phone: str(j.contact?.phone), url: str(j.contact?.url) }, carousel: list(j.carousel),
      railTop: list(j.railTop, arr(j.rail).slice(0, 1)), railBottom: list(j.railBottom, arr(j.rail).slice(1, 2)), banner: list(j.banner), sponsors: list(j.sponsors) };
  } catch (e) { } })());
  // 選填：人工整理的銘柄圖片與介紹 [{ brandId, image, imageCredit, description, source }]
  P.push((async () => { try {
    const j = await getJSON(BASE + 'data/brands-extra.json');
    for (const x of arr(j.items ?? j)) if (x && Number.isInteger(num(x.brandId))) D.extra.set(num(x.brandId), { image: imgPath(x.image), imageCredit: str(x.imageCredit), description: str(x.description), source: str(x.source),
      twPrice: str(x.twPrice).trim().slice(0, 40), twAvail: TW_AVAIL.includes(str(x.twAvail)) ? str(x.twAvail) : '' });
  } catch (e) { } })());
  // 專欄／指南（scripts/build-guides.mjs 產生；HTML 已在建置時過濾）
  P.push((async () => { try { const j = await getJSON(BASE + 'data/guides.json'); D.guides = arr(j.guides).map(cleanGuide).filter(Boolean);
    D.guideRedirects = Object.fromEntries(Object.entries(j.redirects && typeof j.redirects === 'object' ? j.redirects : {}).filter(([o, n]) => GSLUG.test(o) && GSLUG.test(str(n)))); } catch (e) { }
  { const m = location.pathname.slice(BASE.length).match(/^guide\/preview\/([\w-]{1,64})\/?$/);
    if (m && !window.__SSR__) try { const g = cleanGuide(await getJSON(BASE + 'data/guide-preview/' + m[1] + '.json')); if (g) D.previews.set(g.id, g); } catch (e) { } } })());
  // 選填：毛哥說評過的酒款（後台「酒款評分」）
  P.push((async () => { try {
    const j = await getJSON(BASE + 'data/sakes.json'), seen = new Set();
    for (const s of arr(j.items)) {
      if (!s || typeof s !== 'object') continue;
      // 酒款編號：銘柄 6 位＋流水號 3 位（例 003338-001），前 6 位必須是所屬銘柄
      const id = str(s.id), score = num(s.score), polish = num(s.polish);
      if (!SAKE_ID.test(id) || seen.has(id) || !Number.isInteger(num(s.brandId)) || +id.slice(0, 6) !== num(s.brandId) || !str(s.name)) continue;
      seen.add(id);
      const video = str(s.video);
      D.sakes.push({ id, brandId: num(s.brandId), name: str(s.name), jan: janOk(str(s.jan)) ? str(s.jan) : '', grade: SAKE_GRADES.includes(str(s.grade)) ? str(s.grade) : '',
        polish: Number.isFinite(polish) && polish > 0 && polish <= 100 ? polish : null, price: str(s.price),
        score: Number.isFinite(score) && score >= 0 && score <= 100 ? Math.round(score) : null, notes: str(s.notes), image: imgPath(s.image),
        video: /^https:\/\/(www\.|m\.)?(youtube\.com|youtu\.be|tiktok\.com|instagram\.com|facebook\.com|threads\.net)\//.test(video) ? video : '',
        date: /^\d{4}(-\d{2}){0,2}$/.test(str(s.date)) ? str(s.date) : '', featured: s.featured === true,
        abv: /^\d{1,2}(\.\d)?(-\d{1,2}(\.\d)?)?$/.test(str(s.abv)) ? str(s.abv) : '', ml: Number.isInteger(num(s.ml)) && num(s.ml) >= 50 && num(s.ml) <= 20000 ? num(s.ml) : null,
        rice: str(s.rice), summary: str(s.summary), comment: str(s.comment),
        smv: /^[+-]?\d{1,2}(\.\d)?$/.test(str(s.smv)) ? str(s.smv) : '', acidity: /^\d(\.\d{1,2})?$/.test(str(s.acidity)) ? str(s.acidity) : '', yeast: str(s.yeast).slice(0, 100),
        source: s.source === 'musubi' ? 'musubi' : '', nameJa: str(s.nameJa).slice(0, 200), imageBy: s.imageBy === 'fan' ? 'fan' : '' });
    }
  } catch (e) { } })());
  // 選填：台灣販售店家（後台「台灣店家」）
  P.push((async () => { try {
    const j = await getJSON(BASE + 'data/shops.json');
    const ids = v => (Array.isArray(v) ? v : str(v).split(/[,，、\s]+/)).filter(s => String(s).trim() !== '').map(num).filter(n => Number.isInteger(n) && n >= 0);
    D.shops = arr(j.shops).filter(live).map(s => s && typeof s === 'object' ? {
      name: str(s.name), type: SHOP_TYPES.includes(str(s.type)) ? str(s.type) : '酒舖', city: TW_CITIES.includes(str(s.city)) ? str(s.city) : (str(s.type) === '網路商店' ? '' : '其他'),
      address: str(s.address), url: okHref(str(s.url)) ? str(s.url) : '', phone: str(s.phone).replace(/[^\d+\-() #轉]/g, ''), note: str(s.note), brandIds: ids(s.brandIds),
      // 單支銘柄的版位：銘柄編號 → [順序（沒填是 null）, 是否贊助]
      slots: Object.fromEntries(arr(s.slots).filter(x => x && Number.isInteger(x.brandId)).map(x => [x.brandId, [Number.isInteger(x.order) ? x.order : null, x.sponsored === true]])),
      // 版位：等級、排序（數字小排前面）、到期日（過期自動回到免費）、照片、一句介紹
      tier: SHOP_TIERS.includes(str(s.tier)) ? str(s.tier) : '免費', order: Number.isFinite(num(s.order)) ? num(s.order) : 999,
      until: /^\d{4}-\d{2}-\d{2}$/.test(str(s.until)) ? str(s.until) : '', image: imgPath(s.image), intro: str(s.intro), ...geo(s.geo),
    } : null).filter(s => s && s.name);
  } catch (e) { } })());
  // 選填：店家版位方案與價格（後台「台灣店家」→「店家版位方案」）
  P.push((async () => { try {
    const j = await getJSON(BASE + 'data/shop-plans.json');
    D.shopPlans = { show: j.show === true, note: str(j.note), boostKm: num(j.boostKm) >= 0 && num(j.boostKm) <= 50 ? num(j.boostKm) : 5, plans: arr(j.plans).filter(p => p && typeof p === 'object' && str(p.name)).map(p => ({
      tier: SHOP_TIERS.includes(str(p.tier)) ? str(p.tier) : '推薦', name: str(p.name), price: str(p.price), period: str(p.period), features: str(p.features) })) };
  } catch (e) { } })());
  await Promise.all(P);
  return ok;
}

function index() {
  IDX.area = new Map(D.areas.map(a => [a.id, a]));
  IDX.brewery = new Map(D.breweries.map(b => [b.id, b]));
  IDX.brand = new Map(D.brands.map(b => [b.id, b]));
  IDX.brewByArea = new Map(); IDX.brandByBrew = new Map();
  for (const b of D.breweries) push(IDX.brewByArea, b.areaId, b);
  for (const b of D.brands) push(IDX.brandByBrew, b.breweryId, b);
  IDX.areaOfBrand = id => IDX.brewery.get(IDX.brand.get(id)?.breweryId)?.areaId;
  IDX.brandCountByArea = new Map();
  for (const [aid, bs] of IDX.brewByArea) IDX.brandCountByArea.set(aid, bs.reduce((s, b) => s + (IDX.brandByBrew.get(b.id)?.length || 0), 0));
  const R = D.rankings || { overall: [], areas: [] };
  IDX.overall = new Map(R.overall.map(r => [r.brandId, r]));
  IDX.areaRank = new Map();
  for (const a of R.areas || []) for (const r of a.ranking || []) IDX.areaRank.set(r.brandId, { ...r, areaId: a.areaId });
  IDX.areaRankList = new Map((R.areas || []).map(a => [a.areaId, a.ranking || []]));
  // 酒款（後台「網站設定」關閉毛哥評分時，全站與 API 都不顯示分數）
  if (!SITE.showMaogeScore) for (const s of D.sakes) s.score = null;
  if (!SITE.showMaogeComment) for (const s of D.sakes) s.comment = ''; // 毛哥評論總開關（後台「網站設定」）
  IDX.sake = new Map(D.sakes.filter(s => IDX.brand.has(s.brandId)).map(s => [s.id, s]));
  IDX.sakeByJan = new Map(); for (const s of IDX.sake.values()) if (s.jan) { IDX.sakeByJan.set(s.jan, s); if (s.jan.length === 12) IDX.sakeByJan.set('0' + s.jan, s); }
  IDX.sakesByBrand = new Map();
  for (const s of IDX.sake.values()) { if (!IDX.sakesByBrand.has(s.brandId)) IDX.sakesByBrand.set(s.brandId, []); IDX.sakesByBrand.get(s.brandId).push(s); }
  for (const l of IDX.sakesByBrand.values()) l.sort((x, y) => (y.score ?? -1) - (x.score ?? -1));
  // 專欄：網址 → 文章、銘柄 → 相關專欄（新的在前）
  IDX.guide = new Map(D.guides.map(g => [g.slug, g])); IDX.guideById = new Map(D.guides.map(g => [g.id, g]));
  IDX.guidesByBrand = new Map();
  for (const g of D.guides) for (const id of g.brands) push(IDX.guidesByBrand, id, g);
  // 店家：銘柄 → 有賣的店家
  IDX.shopsByBrand = new Map();
  for (const s of D.shops || []) for (const id of s.brandIds) { if (!IDX.shopsByBrand.has(id)) IDX.shopsByBrand.set(id, []); IDX.shopsByBrand.get(id).push(s); }
  for (const [id, l] of IDX.shopsByBrand) l.sort(brandShopSort(id));
  // 上個月：全國名次、縣內名次（月份不同才比較）
  const P = D.prev && D.prev.yearMonth !== R.yearMonth ? D.prev : null;
  IDX.prevOverall = P ? new Map(P.overall.map(r => [r.brandId, r.rank])) : null;
  IDX.prevArea = P ? new Map(P.areas.flatMap(a => a.ranking.map(r => [a.areaId + ':' + r.brandId, r.rank]))) : null;
  IDX.prevYm = P ? P.yearMonth : '';
  // 得獎：依 brandId，或銘柄名 + 酒造名比對
  IDX.awardsByBrand = new Map();
  const norm = s => String(s || '').replace(/株式会社|合名会社|合資会社|有限会社|\(株\)|（株）|㈱|\(名\)|（名）|\(資\)|（資）|\(有\)|（有）|[\s　・]/g, '');
  const sameArea = (bw, pref) => !pref || short(IDX.area.get(bw.areaId)?.name || '') === short(pref);
  D.awards.forEach(aw => {
    let id = aw.brandId;
    if (!id) {
      // 1) 酒造（去除公司型態）+ 都道府縣
      const bws = aw.brewery ? D.breweries.filter(b => norm(b.name) === norm(aw.brewery) && sameArea(b, aw.prefecture)) : [];
      const own = bws.flatMap(b => IDX.brandByBrew.get(b.id) || []);
      const nb = norm(aw.brand);
      // 2) 該酒造中名稱相同或互相包含的銘柄；只有一個銘柄時直接採用
      let m = own.find(b => norm(b.name) === nb) || own.find(b => nb && (nb.includes(norm(b.name)) || norm(b.name).includes(nb))) || (own.length === 1 ? own[0] : null);
      // 3) 全國唯一同名銘柄（同縣）
      if (!m && nb) { const c = D.brands.filter(b => norm(b.name) === nb && sameArea(IDX.brewery.get(b.breweryId) || {}, aw.prefecture)); if (c.length === 1) m = c[0]; }
      id = m?.id;
    }
    aw._id = id;
    if (id) { push(IDX.awardsByBrand, id, aw); aw._brandId = id; }
  });
}
const push = (m, k, v) => { if (!m.has(k)) m.set(k, []); m.get(k).push(v); };

// 銘柄的綜合分數：總排名分數 > 地區排名分數
const scoreOf = id => IDX.overall.get(id)?.score ?? IDX.areaRank.get(id)?.score ?? null;
function brandSort(a, b) {
  const ra = IDX.overall.get(a.id)?.rank ?? 1e4 + (IDX.areaRank.get(a.id)?.rank ?? 1e3);
  const rb = IDX.overall.get(b.id)?.rank ?? 1e4 + (IDX.areaRank.get(b.id)?.rank ?? 1e3);
  return ra - rb || (IDX.awardsByBrand.get(b.id)?.length || 0) - (IDX.awardsByBrand.get(a.id)?.length || 0) || a.name.localeCompare(b.name, 'ja');
}
// 酒造排名：旗下銘柄最佳分數，其次上榜銘柄數
// 酒造排名：全國排名與縣內排名是分開計算的，分數不能混用。
// areaId 省略＝依全國前 100 名（最佳名次、上榜支數）；給 areaId＝依該縣的縣內排名
function breweryRanking(brews, areaId) {
  const rankOf = id => areaId == null ? IDX.overall.get(id)?.rank : (IDX.areaRank.get(id)?.areaId === areaId ? IDX.areaRank.get(id).rank : undefined);
  return brews.map(b => {
    const bs = IDX.brandByBrew.get(b.id) || [];
    const ranks = bs.map(x => rankOf(x.id)).filter(r => r != null);
    return { b, best: ranks.length ? Math.min(...ranks) : null, n: ranks.length, awards: bs.reduce((s, x) => s + (IDX.awardsByBrand.get(x.id)?.length || 0), 0) };
  }).filter(r => r.best != null).sort((x, y) => x.best - y.best || y.n - x.n || y.awards - x.awards);
}
// 縣別實力：各縣在全國前 100 名的支數與最佳名次，以及縣內第 1 名
function areaStrength() {
  return D.areas.map(a => {
    const top = (D.rankings?.overall || []).filter(r => IDX.brewery.get(IDX.brand.get(r.brandId)?.breweryId)?.areaId === a.id);
    const champ = (IDX.areaRankList.get(a.id) || [])[0];
    return { a, n: top.length, best: top.length ? Math.min(...top.map(r => r.rank)) : null, champ };
  }).filter(x => x.champ).sort((x, y) => y.n - x.n || (x.best ?? 999) - (y.best ?? 999));
}

// ---------- 元件 ----------
// 有獨立頁面的銘柄／酒造（與 scripts/build-site.mjs 產生頁面的規則相同）：沒有頁面的不放連結，避免 Google 抓到 404
const hasPage = (k, id) => k === 'brand' ? IDX.brand.has(id) && brandIndexable(id) : k === 'brewery' ? (IDX.brandByBrew.get(id) || []).length > 0 : true;
function unlinkMissing(root) {
  for (const a of root.querySelectorAll('a[href]')) {
    const m = (a.getAttribute('href') || '').slice(BASE.length).match(/^(brand|brewery)\/(\d+)\/$/);
    if (!m || hasPage(m[1], Number(m[2]))) continue;
    const sp = document.createElement('span');
    if (a.className) sp.className = a.className;
    sp.innerHTML = a.innerHTML; a.replaceWith(sp);
  }
}
const brandLink = b => `<a href="${U('brand', b.id)}">${esc(Z(b))}</a>`;
const brewName = id => esc(Z(IDX.brewery.get(id)) || '—');
const areaName = id => esc(Z(IDX.area.get(id)) || '—');
// 麵包屑全站統一：首頁 ＞ 地區 ＞ 縣 ＞ 銘柄 ＞ 酒款（酒造不另開一層）；最後一段是目前這一頁
const geoTrail = areaId => [['首頁', U()], ['地區', U('areas')], IDX.area.has(areaId) && [Z(IDX.area.get(areaId)), U('area', areaId)]];
const crumbBar = list => `<nav class="crumbs" aria-label="麵包屑">${list.filter(Boolean).map(([n, p], i, l) => i === l.length - 1 ? `<span aria-current="page">${esc(n)}</span>` : `<a href="${p}">${esc(n)}</a>`).join(' / ')}</nav>`;

// 名次升降：scope 'all'＝全國、數字＝該縣；沒有上個月資料時不顯示
function rankMove(brandId, rank, scope) {
  const prev = scope === 'all' ? IDX.prevOverall?.get(brandId) : IDX.prevArea?.get(scope + ':' + brandId);
  if (!(scope === 'all' ? IDX.prevOverall : IDX.prevArea)) return '';
  if (prev == null) return '<span class="mv mv-new" title="上月未上榜">NEW</span>';
  const d = prev - rank;
  return d > 0 ? `<span class="mv mv-up" title="上月 ${prev} 位">▲${d}</span>` : d < 0 ? `<span class="mv mv-dn" title="上月 ${prev} 位">▼${-d}</span>` : '<span class="mv mv-eq" title="與上月相同">－</span>';
}
function rankList(rows, { showArea = true, max, scope } = {}) {
  if (!rows.length) return '<p class="muted">此區目前沒有排名資料。</p>';
  const top = Math.max(...rows.map(r => r.score || 0)) || 1, low = Math.min(...rows.map(r => r.score || 0));
  const pct = s => 20 + 80 * ((s - low) / ((top - low) || 1));
  return `<ol class="rank">${rows.slice(0, max).map(r => {
    const b = IDX.brand.get(r.brandId); if (!b) return '';
    const bw = IDX.brewery.get(b.breweryId);
    return `<li><span class="n">${r.rank}</span><span><span class="nm">${brandLink(b)}${scope != null ? rankMove(r.brandId, r.rank, scope) : ''}${r.note ? `<span class="rk-note">${r.note}</span>` : ''}</span>
      <span class="sub">${bw ? `<a href="${U('brewery', bw.id)}">${esc(Z(bw))}</a>` : ''}${showArea && bw ? ` · <a href="${U('area', bw.areaId)}">${areaName(bw.areaId)}</a>` : ''}</span>
      ${r.note ? '' : `<span class="bar"><i style="width:${pct(r.score).toFixed(1)}%"></i></span>`}</span>
      <span class="sc">${r.note ? '' : Number(r.score).toFixed(2)}</span></li>`;
  }).join('')}</ol>`;
}

function radar(c, size = 300) {
  if (!c) return '<p class="muted">尚無風味資料。</p>';
  const v = [c.f1, c.f2, c.f3, c.f4, c.f5, c.f6], cx = size / 2, cy = size / 2, R = size * .34;
  const pt = (i, r) => { const a = -Math.PI / 2 + i * Math.PI / 3; return [cx + r * Math.cos(a), cy + r * Math.sin(a)]; };
  const ring = k => v.map((_, i) => pt(i, R * k).join(',')).join(' ');
  const shape = v.map((x, i) => pt(i, R * Math.max(.04, x)).join(',')).join(' ');
  return `<svg class="radar" viewBox="0 0 ${size} ${size}" role="img" aria-label="風味圖：${FLAVORS.map((f, i) => f + ' ' + Math.round(v[i] * 100)).join('、')}">
    ${[.25, .5, .75, 1].map(k => `<polygon points="${ring(k)}" fill="none" stroke="var(--rule)"/>`).join('')}
    ${v.map((_, i) => `<line x1="${cx}" y1="${cy}" x2="${pt(i, R)[0]}" y2="${pt(i, R)[1]}" stroke="var(--rule)"/>`).join('')}
    <polygon points="${shape}" fill="color-mix(in srgb,var(--seal) 22%,transparent)" stroke="var(--seal)" stroke-width="2" stroke-linejoin="round"/>
    ${v.map((x, i) => { const [x1, y1] = pt(i, R + 26); return `<text x="${x1}" y="${y1}" text-anchor="middle" dominant-baseline="middle">${FLAVORS[i]} ${Math.round(x * 100)}</text>`; }).join('')}
  </svg>`;
}
function miniRadar(c) {
  if (!c) return '';
  const v = [c.f1, c.f2, c.f3, c.f4, c.f5, c.f6], R = 40;
  const pt = (i, r) => { const a = -Math.PI / 2 + i * Math.PI / 3; return [50 + r * Math.cos(a), 50 + r * Math.sin(a)].map(n => n.toFixed(1)).join(','); };
  return `<svg viewBox="0 0 100 100" aria-hidden="true"><polygon points="${v.map((_, i) => pt(i, R)).join(' ')}" fill="none" stroke="var(--rule)"/>
    <polygon points="${v.map((x, i) => pt(i, R * Math.max(.05, x))).join(' ')}" fill="color-mix(in srgb,var(--seal) 25%,transparent)" stroke="var(--seal)" stroke-width="1.5"/></svg>`;
}
function brandCard(b) {
  const o = IDX.overall.get(b.id), ar = IDX.areaRank.get(b.id), aw = IDX.awardsByBrand.get(b.id)?.length;
  return `<a class="card" href="${U('brand', b.id)}"><span class="vname">${esc(Z(b))}</span>
    <span class="meta"><span>${o ? `<b>全國 ${o.rank} 位</b>` : ar ? `<b>縣內 ${ar.rank} 位</b>` : b.own ? '' : '未上榜'}${aw ? `<br>得獎 ${aw} 次` : ''}</span>${miniRadar(D.charts.get(b.id))}</span></a>`;
}

// ---------- 頁面 ----------
// ---------- 網站設定：正式網址、社群、LINE（data/site.json，可在後台編輯） ----------
let SITE = { siteUrl: '', social: [], line: {} };
const SOCIAL = [['facebook', 'Facebook'], ['instagram', 'Instagram'], ['youtube', 'YouTube'], ['tiktok', 'TikTok'], ['threads', 'Threads']];
function cleanSite(j) {
  const https = v => /^https:\/\/[^\s"'<>]+$/.test(str(v)) ? str(v) : '';
  const siteUrl = /^https:\/\/[a-z0-9.-]+(\/[\w\-/]*)?$/i.test(str(j.siteUrl).trim()) ? str(j.siteUrl).trim().replace(/\/?$/, '/') : '';
  return {
    showMaogeScore: j.showMaogeScore === true,
    showMaogeComment: j.showMaogeComment === true,
    scanEnabled: j.scanEnabled !== false,
    siteUrl, gaId: /^G-[A-Z0-9]{4,15}$/.test(str(j.gaId).trim()) ? str(j.gaId).trim() : '',
    social: SOCIAL.map(([k, label]) => ({ k, label, url: https(j.social?.[k]) })).filter(x => x.url),
    line: { addFriendUrl: /^https:\/\/(lin\.ee|line\.me|page\.line\.me)\/[^\s"'<>]+$/.test(str(j.line?.addFriendUrl)) ? str(j.line.addFriendUrl) : '',
            id: /^@[\w.\-]{1,30}$/.test(str(j.line?.id)) ? str(j.line.id) : '', qrImage: okImg(imgPath(j.line?.qrImage)) ? imgPath(j.line.qrImage) : '' },
  };
}
// 正式網址（canonical）：有設定網域時才產生，避免寫錯網址
const absUrl = path => SITE.siteUrl ? SITE.siteUrl + path.replace(BASE, '') : '';
// 頁尾：品牌＋社群（左）、LINE 卡片（右）。圖示為簡化的單色線條，不載入任何第三方程式
const SNS_ICON = {
  facebook: '<svg viewBox="0 0 24 24" aria-hidden="true"><path d="M14 8h3V4h-3c-2.8 0-4 1.8-4 4.3V10H7v4h3v7h4v-7h3l1-4h-4V8.6c0-.4.3-.6.7-.6z"/></svg>',
  instagram: '<svg viewBox="0 0 24 24" aria-hidden="true"><rect x="3.5" y="3.5" width="17" height="17" rx="5" fill="none" stroke="currentColor" stroke-width="2"/><circle cx="12" cy="12" r="4" fill="none" stroke="currentColor" stroke-width="2"/><circle cx="17.3" cy="6.7" r="1.2"/></svg>',
  youtube: '<svg viewBox="0 0 24 24" aria-hidden="true"><path d="M21.6 7.2a2.6 2.6 0 0 0-1.8-1.8C18.2 5 12 5 12 5s-6.2 0-7.8.4A2.6 2.6 0 0 0 2.4 7.2 27 27 0 0 0 2 12a27 27 0 0 0 .4 4.8 2.6 2.6 0 0 0 1.8 1.8C5.8 19 12 19 12 19s6.2 0 7.8-.4a2.6 2.6 0 0 0 1.8-1.8A27 27 0 0 0 22 12a27 27 0 0 0-.4-4.8zM10 15V9l5.2 3z"/></svg>',
  tiktok: '<svg viewBox="0 0 24 24" aria-hidden="true"><path d="M16.6 3c.3 2.3 1.7 3.8 4 4v3.2a7 7 0 0 1-4-1.3v6.2a5.9 5.9 0 1 1-5.9-5.9h.6v3.3a2.7 2.7 0 1 0 2.1 2.6V3z"/></svg>',
  threads: '<svg viewBox="0 0 24 24" aria-hidden="true"><path d="M12.2 21c-5 0-8.2-3.3-8.2-9s3.2-9 8.2-9c3.7 0 6.3 1.9 7.4 5.2l-2.6.7c-.8-2.3-2.4-3.4-4.8-3.4-3.4 0-5.3 2.4-5.3 6.5s1.9 6.5 5.3 6.5c2.6 0 4.3-1.3 4.3-3.2 0-1.2-.6-2-1.6-2.4-.3 2.6-1.8 4.1-4.2 4.1-2.1 0-3.6-1.3-3.6-3.1 0-2 1.7-3.3 4.4-3.3.6 0 1.1 0 1.6.1-.2-1.1-.9-1.7-2.1-1.7-.9 0-1.6.3-2.1.9l-1.7-1.6c.9-1 2.2-1.6 3.8-1.6 2.5 0 4 1.6 4.3 4.2 2 .7 3.3 2.3 3.3 4.4 0 3.3-2.8 5.6-6.4 5.6z"/></svg>',
};
const LINE_ICON = '<svg viewBox="0 0 24 24" aria-hidden="true"><path d="M12 3C6.5 3 2 6.6 2 11.1c0 4 3.6 7.4 8.4 8 .3.1.8.2.9.5.1.3.1.7 0 1l-.1.9c0 .3-.2 1 .9.5s5.9-3.5 8-6C21.6 14.4 22 12.8 22 11.1 22 6.6 17.5 3 12 3zM8.2 13.5H6.3c-.3 0-.5-.2-.5-.5V9.1c0-.3.2-.5.5-.5s.5.2.5.5v3.4h1.4c.3 0 .5.2.5.5s-.2.5-.5.5zm2-.5c0 .3-.2.5-.5.5s-.5-.2-.5-.5V9.1c0-.3.2-.5.5-.5s.5.2.5.5zm4.6 0c0 .2-.1.4-.3.5h-.2c-.2 0-.3-.1-.4-.2l-2-2.7V13c0 .3-.2.5-.5.5s-.5-.2-.5-.5V9.1c0-.2.1-.4.3-.5h.2c.2 0 .3.1.4.2l2 2.7V9.1c0-.3.2-.5.5-.5s.5.2.5.5zm3.1-2.4c.3 0 .5.2.5.5s-.2.5-.5.5h-1.4v.9h1.4c.3 0 .5.2.5.5s-.2.5-.5.5H16c-.3 0-.5-.2-.5-.5V9.1c0-.3.2-.5.5-.5h1.9c.3 0 .5.2.5.5s-.2.5-.5.5h-1.4v.9z"/></svg>';
function socialHtml() {
  const L = SITE.line, sns = SITE.social;
  if (!sns.length && !L.addFriendUrl) return '';
  const pills = sns.map(x => `<a class="sns sns-${x.k}" href="${esc(x.url)}" target="_blank" rel="noopener me">${SNS_ICON[x.k] || ''}<span>${x.label}</span></a>`).join('');
  const line = L.addFriendUrl ? `<div class="ft-line">
      ${L.qrImage ? `<img class="line-qr" src="${esc(asset(L.qrImage))}" alt="LINE 官方帳號 QR code" width="104" height="104" loading="lazy">` : ''}
      <div class="ft-line-t"><b>加入毛哥說 LINE</b><span>新酒介紹・活動消息${L.id ? `・${esc(L.id)}` : ''}</span>
      <a class="line-btn" href="${esc(L.addFriendUrl)}" target="_blank" rel="noopener">${LINE_ICON}<span>加入好友</span></a></div></div>` : '';
  return `<div class="ft">
    <div class="ft-brand"><div class="ft-id"><img src="${BASE}assets/logo-sugidama.png" width="155" height="192" alt="杉玉錄"><div><b>杉玉錄</b><span>毛哥說的日本酒資料庫</span></div></div>
      ${pills ? `<div class="sns-row" aria-label="毛哥說社群">${pills}</div>` : ''}</div>
    ${line}</div>`;
}
// 分享到 LINE（官方分享網址，不載入 LINE 的程式）
function lineShare(path) {
  const u = absUrl(path) || (typeof location !== 'undefined' && /^https?:/.test(location.href) ? location.origin + path : '');
  return u ? `<a class="ext-line" href="https://social-plugins.line.me/lineit/share?url=${encodeURIComponent(u)}" target="_blank" rel="noopener">分享到 LINE ↗</a>` : '';
}

// ---------- 每頁的標題、描述、結構化資料（瀏覽器與建置共用） ----------
const SITE_NAME = '杉玉錄';
const cut = (t, n) => { t = str(t).replace(/\s+/g, ' ').trim(); return t.length > n ? t.slice(0, n - 1) + '…' : t; };
// 有實質內容的銘柄才讓搜尋引擎收錄（有排名、得獎、風味資料或人工介紹）
const brandIndexable = id => IDX.overall.has(id) || IDX.areaRank.has(id) || IDX.awardsByBrand.has(id) || D.charts.has(id) || D.extra.has(id) || IDX.sakesByBrand?.has(id) || IDX.shopsByBrand?.has(id);
function crumbs(list) {
  const items = list.filter(x => x).map(([name, path], i) => ({ '@type': 'ListItem', position: i + 1, name, ...(absUrl(path) ? { item: absUrl(path) } : {}) }));
  return { '@context': 'https://schema.org', '@type': 'BreadcrumbList', itemListElement: items };
}
function org() {
  return { '@context': 'https://schema.org', '@type': 'Organization', '@id': absUrl(U()) + '#maoge', name: '毛哥說', url: absUrl(U()),
    logo: absUrl(U()) + 'assets/logo.png', sameAs: [...SITE.social.map(x => x.url), SITE.line.addFriendUrl].filter(Boolean) };
}
function pageMeta(k, v) {
  const home = [SITE_NAME, U()], m = { title: '', desc: '', robots: 'index,follow', path: pathOf(k, v), image: '', ld: [], ogType: k === 'brand' ? 'article' : 'website', extra: [], lastmod: '' };
  const ym = ymText() === '—' ? '' : ymText();
  if (!k) {
    m.title = `${SITE_NAME}｜日本酒銘柄總覽：全日本酒造、銘柄、人氣排名與得獎紀錄`;
    m.desc = `毛哥說的日本酒資料庫。依 47 都道府縣整理 ${fmt(D.breweries.length)} 間酒造、${fmt(D.brands.length)} 個銘柄，附人氣排名、風味圖與 IWC、Kura Master、全國新酒鑑評會得獎紀錄。`;
    if (SITE.siteUrl) m.ld.push({ '@context': 'https://schema.org', '@type': 'WebSite', name: SITE_NAME, alternateName: '杉玉錄 日本酒銘柄總覽', url: absUrl(U()), inLanguage: 'zh-Hant', publisher: { '@id': absUrl(U()) + '#maoge' },
      potentialAction: { '@type': 'SearchAction', target: { '@type': 'EntryPoint', urlTemplate: absUrl(U('search')) + '?q={search_term_string}' }, 'query-input': 'required name=search_term_string' } }, org());
  } else if (k === 'areas') {
    m.title = `依產地瀏覽日本酒｜47 都道府縣酒造地圖｜${SITE_NAME}`;
    m.desc = '用日本地圖瀏覽各都道府縣的酒造與日本酒銘柄數量，查看各縣人氣銘柄。';
    m.ld.push(crumbs([home, ['地區', m.path]]));
  } else if (k === 'area') {
    const a = IDX.area.get(v); if (!a) return { ...m, title: `找不到這一頁｜${SITE_NAME}`, robots: 'noindex,follow' };
    const brews = IDX.brewByArea.get(v) || [], top = (IDX.areaRankList.get(v) || []).slice(0, 3).map(r => IDX.brand.get(r.brandId)).filter(Boolean).map(Z);
    m.title = `${Z(a)}的日本酒：${brews.length} 間酒造、${IDX.brandCountByArea.get(v) || 0} 個銘柄與人氣排名｜${SITE_NAME}`;
    m.desc = cut(`${Z(a)}共收錄 ${brews.length} 間酒造。${top.length ? `人氣銘柄：${top.join('、')}。` : ''}依人氣排序的酒造名錄與縣內銘柄排名。`, 150);
    if (!brews.length) m.robots = 'noindex,follow';
    m.ld.push(crumbs([home, ['地區', U('areas')], [Z(a), m.path]]));
  } else if (k === 'brewery') {
    const b = IDX.brewery.get(v); if (!b) return { ...m, title: `找不到這一頁｜${SITE_NAME}`, robots: 'noindex,follow' };
    const a = IDX.area.get(b.areaId), bs = (IDX.brandByBrew.get(v) || []).slice().sort(brandSort);
    m.title = `${Z(b)}（${Z(a)}）的日本酒銘柄｜${SITE_NAME}`;
    m.desc = cut(`${Z(b)}位於${Z(a)}，收錄 ${bs.length} 個銘柄${bs.length ? `：${bs.slice(0, 6).map(Z).join('、')}` : ''}。附人氣排名、風味圖與得獎紀錄。`, 150);
    if (!bs.length) m.robots = 'noindex,follow';
    m.ld.push(crumbs([home, ['地區', U('areas')], a && [Z(a), U('area', b.areaId)], [Z(b), m.path]]),
      { '@context': 'https://schema.org', '@type': 'Organization', name: Z(b), alternateName: b.name !== Z(b) ? b.name : undefined, address: { '@type': 'PostalAddress', addressRegion: Z(a), addressCountry: 'JP' },
        brand: bs.slice(0, 20).map(x => ({ '@type': 'Brand', name: Z(x) })) });
  } else if (k === 'brand') {
    const b = IDX.brand.get(v); if (!b) return { ...m, title: `找不到這一頁｜${SITE_NAME}`, robots: 'noindex,follow' };
    const bw = IDX.brewery.get(b.breweryId), a = bw && IDX.area.get(bw.areaId), x = D.extra.get(v), aws = IDX.awardsByBrand.get(v) || [];
    m.title = `${Z(b)}｜${a ? Z(a) : ''}${bw ? Z(bw) : ''}的日本酒｜${SITE_NAME}`;
    m.desc = cut(x?.description || describe(b), 155);
    if (!brandIndexable(v)) m.robots = 'noindex,follow';
    if (x?.image) m.image = x.image;
    m.ld.push(crumbs([home, ['地區', U('areas')], a && [Z(a), U('area', a.id)], [Z(b), m.path]]),
      // 銘柄是品牌：用 Brand（不賣酒、沒有價格，不能用 Product；Google 會要求 offers／review／aggregateRating）
      { '@context': 'https://schema.org', '@type': 'Brand', ...(absUrl(m.path) ? { '@id': absUrl(m.path) + '#brand', url: absUrl(m.path) } : {}),
        name: Z(b), alternateName: b.name !== Z(b) ? b.name : undefined, description: m.desc,
        ...(x?.image && absUrl(U()) ? { logo: /^https:/.test(x.image) ? x.image : absUrl(U()) + x.image } : {}) },
      // 釀造這個品牌的酒造；得獎紀錄掛在酒造（Organization 可用 award）
      ...(bw ? [{ '@context': 'https://schema.org', '@type': 'Organization', name: Z(bw), alternateName: bw.name !== Z(bw) ? bw.name : undefined,
        ...(absUrl(U('brewery', bw.id)) ? { url: absUrl(U('brewery', bw.id)) } : {}),
        address: { '@type': 'PostalAddress', addressRegion: a ? Z(a) : undefined, addressCountry: 'JP' },
        brand: absUrl(m.path) ? { '@id': absUrl(m.path) + '#brand' } : { '@type': 'Brand', name: Z(b) },
        ...(aws.length ? { award: aws.map(w => `${w.year} ${w.competition} ${w.award}（${Z(b)}${w.product ? ' ' + w.product : ''}）`) } : {}) }] : []));
  } else if (k === 'ranking') {
    m.title = `日本酒人氣排名${ym ? ` ${ym}` : ''}：全國前 100 名與各縣排名｜${SITE_NAME}`;
    m.desc = 'Sakenowa 使用者打卡數據統計的日本酒人氣排名，可切換全國、九大地方與各都道府縣，並列出酒造排名。';
    m.ld.push(crumbs([home, ['人氣排名', m.path]]));
  } else if (k === 'awards') {
    m.title = `日本酒得獎紀錄：IWC、Kura Master、全國新酒鑑評會｜${SITE_NAME}`;
    m.desc = `整理 IWC 冠軍清酒、Kura Master 主席獎與評審團獎、全國新酒鑑評會金獎等 ${D.awards.length} 筆得獎紀錄，附來源連結。`;
    m.ld.push(crumbs([home, ['得獎紀錄', m.path]]));
  } else if (k === 'sake') {
    const s = IDX.sake.get(v), b = s && IDX.brand.get(s.brandId); if (!s || !b) return { ...m, title: `找不到這一頁｜${SITE_NAME}`, robots: 'noindex,follow' };
    const bw = IDX.brewery.get(b.breweryId), a = bw && IDX.area.get(bw.areaId);
    m.title = `${sakeName(s)}${s.grade ? `｜${s.grade}` : ''}${s.score != null ? `｜毛哥評分 ${s.score}` : ''}｜${SITE_NAME}`;
    m.desc = cut(s.summary || s.notes || `${sakeName(s)}${s.grade ? `（${s.grade}）` : ''}，${bw ? Z(bw) + '釀造' : ''}${s.score != null ? `，毛哥說評分 ${s.score} 分` : ''}。`, 155);
    if (s.image) m.image = s.image;
    m.ld.push(crumbs([home, ['地區', U('areas')], a && [Z(a), U('area', a.id)], [Z(b), U('brand', b.id)], [sakeName(s), m.path]]));
    // 有評分＝評論（Product 搭配 review 符合 Google 規範，不需價格）
    if (s.score != null) m.ld.push({ '@context': 'https://schema.org', '@type': 'Product', name: sakeName(s), category: s.grade ? `日本酒・${s.grade}` : '日本酒', ...(s.jan ? { [s.jan.length === 8 ? 'gtin8' : s.jan.length === 12 ? 'gtin12' : 'gtin13']: s.jan } : {}),
      brand: { '@type': 'Brand', name: Z(b) }, ...(s.image && absUrl(U()) ? { image: /^https:/.test(s.image) ? s.image : absUrl(U()) + s.image } : {}),
      review: { '@type': 'Review', reviewRating: { '@type': 'Rating', ratingValue: s.score, bestRating: 100, worstRating: 0 }, author: { '@type': 'Organization', name: '毛哥說' }, ...(s.notes ? { reviewBody: cut(s.notes, 300) } : {}), ...(s.date ? { datePublished: s.date } : {}) } });
  } else if (k === 'terms') {
    m.title = `服務條款｜${SITE_NAME}`; m.desc = '杉玉錄網站與 API 的服務條款：資料來源、飲酒警語、API 使用規範與智慧財產權。';
  } else if (k === 'scan') {
    if (!SITE.scanEnabled) m.robots = 'noindex,follow';
    m.title = `掃條碼查酒｜${SITE_NAME}`;
    m.desc = '在店裡拿起一瓶日本酒，用手機掃酒瓶背面的條碼，就能看到毛哥說的品飲評價、精米步合與得獎紀錄。';
  } else if (k === 'lookup' || k === 'join') {
    m.title = `${k === 'lookup' ? '銘柄編號查詢' : '店家免費刊登'}｜${SITE_NAME}`;
    m.desc = k === 'lookup' ? '查詢日本酒銘柄在杉玉錄的編號。' : '台灣日本酒店家免費刊登：說明、審核方式與申請表，填寫店家資料並選出店內販售的銘柄。';
    m.robots = 'noindex,follow';
  } else if (k === 'shops') {
    const n = D.shops?.length || 0;
    m.title = `台灣哪裡買日本酒：酒舖、網路商店與餐廳${n ? `（${n} 家）` : ''}｜${SITE_NAME}`;
    m.desc = `杉玉錄整理的台灣日本酒店家，依縣市列出酒舖、網路商店、餐廳與進口商，以及各店有賣的銘柄。`;
    if (!n) m.robots = 'noindex,follow';
    m.ld.push(crumbs([home, ['台灣店家', m.path]]));
  } else if (k === 'privacy') {
    m.title = `隱私權說明｜${SITE_NAME}`;
    m.desc = '杉玉錄如何收集、使用與保護聯絡表單與店家刊登申請的資料、保存多久，以及網站使用的工具。';
    m.ld.push(crumbs([home, ['隱私權說明', m.path]]));
  } else if (k === 'contact') {
    m.title = `聯絡我們｜${SITE_NAME}`; m.desc = '聯絡杉玉錄：意見與建議、資料勘誤、廣告與版位合作、店家資料更正或下架。';
    m.ld.push(crumbs([home, ['聯絡我們', m.path]]));
  } else if (k === 'advertise') {
    m.title = `廣告合作｜在日本酒資料庫刊登廣告｜${SITE_NAME}`;
    m.desc = `杉玉錄廣告版位：首頁輪播、側欄、橫幅與銘柄頁贊助卡片，可依縣、酒造、銘柄指定投放。收錄 ${fmt(D.brands.length)} 個銘柄。`;
    m.ld.push(crumbs([home, ['廣告合作', m.path]]));
  } else if (k === 'guide' && guideMeta(m, v, home)) {
  } else { m.title = k === 'search' ? `搜尋｜${SITE_NAME}` : `找不到這一頁｜${SITE_NAME}`; m.robots = 'noindex,follow'; }
  return m;
}
// 瀏覽器內換頁時更新標題與 meta（建置時則寫進每頁的 HTML）
function applyMeta(m) {
  document.title = m.title;
  const set = (sel, attr, val, make) => { let e = document.head.querySelector(sel); if (!val) { e?.remove(); return; } if (!e) { e = make(); document.head.append(e); } e.setAttribute(attr, val); };
  const meta = (n, prop) => () => { const e = document.createElement('meta'); e.setAttribute(prop ? 'property' : 'name', n); return e; };
  set('meta[name="description"]', 'content', m.desc, meta('description'));
  set('meta[name="robots"]', 'content', document.querySelector('meta[name="site-noindex"]') ? 'noindex,follow' : m.robots, meta('robots'));
  set('link[rel="canonical"]', 'href', m.robots.startsWith('index') ? absUrl(m.path) : '', () => { const e = document.createElement('link'); e.rel = 'canonical'; return e; });
}

// ---------- 廣告 ----------
// 台灣菸酒管理法第 37 條：酒類廣告應明顯標示警語
const WARN = '禁止酒駕　飲酒過量，有害健康';
let ADS = { contact: {}, carousel: [], railTop: [], railBottom: [], banner: [], sponsors: [] };
// 目前頁面的縣／酒造／銘柄，用來挑選指定投放的廣告（route() 每次換頁時設定）
let CTX = {};
// 從一組廣告中挑一則：指定這支銘柄 > 這間酒造 > 這個縣 > 全站廣告；同一層隨機（建置時固定取第一則）
function adPick(list) {
  const tier = a => {
    if (!a.brandIds.length && !a.breweryIds.length && !a.areaIds.length) return 1;
    if (CTX.brandId && a.brandIds.includes(CTX.brandId)) return 4;
    if (CTX.breweryId && a.breweryIds.includes(CTX.breweryId)) return 3;
    if (CTX.areaId && a.areaIds.includes(CTX.areaId)) return 2;
    return 0;
  };
  const ok = arr(list).map(x => [tier(x), x]).filter(x => x[0] > 0);
  if (!ok.length) return null;
  const top = Math.max(...ok.map(x => x[0])), pool = ok.filter(x => x[0] === top).map(x => x[1]);
  return pool[window.__SSR__ ? 0 : Math.floor(Math.random() * pool.length)];
}
// 銘柄頁／酒造頁的贊助卡片（沒有贊助時不顯示）
function sponsorCard() {
  const s = adPick(ADS.sponsors); if (!s || !(s.title || okImg(s.image))) return '';
  const body = `${okImg(s.image) ? `<img src="${esc(asset(s.image))}" alt="${esc(s.title || s.advertiser || '贊助')}" loading="lazy">` : ''}<span class="sp-t"><span class="sp-k">贊助${s.advertiser ? '・' + esc(s.advertiser) : ''}</span>${s.title ? `<b>${esc(s.title)}</b>` : ''}${s.text ? `<span class="sp-p">${esc(s.text)}</span>` : ''}${s.cta ? `<em>${esc(s.cta)} →</em>` : ''}</span>`;
  const link = okHref(s.href) ? `<a class="sp-link" href="${esc(s.href)}" target="_blank" rel="sponsored noopener">${body}</a>` : `<div class="sp-link">${body}</div>`;
  return `<aside class="sponsor" aria-label="贊助內容">${link}${s.warn ? `<p class="ad-warn">${WARN}</p>` : ''}</aside>`;
}
// 圖片只接受 https 網址或網站內 data/ 底下的檔案（擋掉 javascript:、http: 等）
const okImg = u => /^https:\/\/[^\s"'<>]+$/.test(u || '') || /^data\/(?!.*\.\.)[^"'<>:\\\n]+$/.test(u || '');
const okHref = u => /^https?:\/\//.test(u || '');
function adContact() {
  return `<a class="ad-c" href="${U('advertise')}">刊登方式與洽詢 →</a>`;
}
// 刊登洽詢：mailto 只接受格式正確的 email（主旨與內文先編碼）
const okMail = s => /^[^\s@<>"'()]+@[^\s@<>"'()]+\.[a-z]{2,}$/i.test(s || '');
function contactLinks(subject) {
  const c = ADS.contact || {}, out = [`<a class="btn-gold" data-form hidden href="${U('contact')}?t=ad">填寫洽詢表單</a>`, mailLine(subject), lineLink()];
  if (okHref(c.url)) out.push(`<a class="btn-ghost" href="${esc(c.url)}" target="_blank" rel="noopener">洽詢表單 ↗</a>`);
  if (c.phone) out.push(`<span class="btn-ghost">電話：${esc(c.phone)}</span>`);
  return out.join('');
}
// ---------- 聯絡表單 ----------
// 主旨代號和 hosting/inc/inbox.php 的 MSG_TOPICS 相同
const TOPICS = [['opinion', '意見與建議'], ['fix', '資料勘誤'], ['coop', '合作洽談'], ['ad', '廣告與版位合作'], ['shop', '店家資料更正或下架'], ['privacy', '個人資料查詢或刪除'], ['other', '其他']];
let FROM = '', LAST = ''; // 上一個站內頁面：讓我們知道訪客是從哪支酒來的
// 表單是否開放由主機決定（金鑰都設定好才開放）；沒開放或連不上時，保留 Email 聯絡方式
let FORM; const formCfg = () => FORM ??= fetch(U('form'), { headers: { Accept: 'application/json' } }).then(r => r.ok ? r.json() : {}).catch(() => ({}));
let RC; const recaptcha = key => RC ??= new Promise((ok, no) => {
  const s = document.createElement('script'), fail = () => { RC = null; no(new Error('recaptcha')); }, timer = setTimeout(fail, 15000);
  s.src = 'https://www.google.com/recaptcha/api.js?render=' + encodeURIComponent(key); s.onerror = fail;
  s.onload = () => window.grecaptcha ? window.grecaptcha.ready(() => { clearTimeout(timer); ok(window.grecaptcha); }) : fail(); document.head.append(s);
});
// Email 直接顯示並附複製按鈕：有些電腦沒有設定郵件程式，點 mailto 不會有反應
function mailLine(subject) {
  const c = ADS.contact || {}; if (!okMail(c.email)) return '';
  return `<a class="btn-ghost" href="mailto:${esc(c.email)}?subject=${encodeURIComponent(subject)}">Email：${esc(c.email)}</a><button type="button" data-copy="${esc(c.email)}">複製 Email</button>`;
}
function pageContact() {
  return `<section class="band"><div class="wrap doc" id="contact">
    <div class="ph"><div><h1>聯絡我們</h1><p class="lede">意見、資料勘誤、廣告合作，或店家資料更正與下架，都歡迎告訴我們。</p></div></div>
    <form class="join" id="cform" data-form hidden novalidate>
      <label>主旨 *<select name="topic" required><option value="">請選擇</option>${TOPICS.map(([k, l]) => `<option value="${k}">${l}</option>`).join('')}</select></label>
      <label>稱呼 *<input name="name" required maxlength="50" autocomplete="name"></label>
      <div class="join-2"><label>Email<small class="join-tip">Email 和 LINE ID 請至少填一項，方便回覆您</small><input name="email" type="email" maxlength="120" autocomplete="email"></label><label>LINE ID<small class="join-tip">請填 ID，不是顯示名稱</small><input name="line" maxlength="50" autocomplete="off"></label></div>
      <label>內容 *<textarea name="body" rows="7" required maxlength="2000"></textarea></label>
      <div class="trap" hidden aria-hidden="true"><label>請留白<input name="website" tabindex="-1" autocomplete="off"></label></div>
      ${FORM_NOTE()}
      <p class="join-err" id="cform-err" role="alert"></p>
      <div><button type="submit" class="btn-gold">送出</button></div>
      ${RC_NOTE}
    </form>
    <h2>其他聯絡方式</h2>
    <div class="adv-cta">${mailLine('杉玉錄 聯絡')}${lineLink()}</div>
    <p>店家想免費刊登，請使用<a href="${U('join')}">店家登錄</a>。</p>
  </div></section>`;
}
// 表單共用的文字：告知小字、reCAPTCHA 說明（連結都開新分頁，不讓填到一半的內容消失）
const FORM_NOTE = () => `<p class="form-note">您填寫的資料僅用於回覆本次聯絡（店家申請則用於審核與刊登聯繫），不會用於其他用途，也不會提供給第三方行銷。資料保存期限為 1 年（未通過審核的店家申請為 6 個月），到期刪除。詳細說明請見<a href="${U('privacy')}" target="_blank" rel="noopener">隱私權說明</a>。</p>`;
const RC_NOTE = '<p class="form-note">本表單受 reCAPTCHA 保護，適用 Google 的<a href="https://policies.google.com/privacy?hl=zh-TW" target="_blank" rel="noopener">隱私權政策</a>與<a href="https://policies.google.com/terms?hl=zh-TW" target="_blank" rel="noopener">服務條款</a>。</p>';
// 送出表單（聯絡、店家刊登共用）：檢查 → reCAPTCHA → 送到 /form/ → 感謝頁
function bindForm(f, err, { form, box, check, data, thanks, onFail }) {
  const btn = f.querySelector('button[type=submit]'), label = btn.textContent;
  let src = FROM; if (!src) { try { const r = new URL(document.referrer); if (r.origin === location.origin && r.pathname !== location.pathname) src = r.pathname; } catch { } }
  // 開始填寫才載入 reCAPTCHA，只是看看的人不會連到 Google
  f.addEventListener('focusin', () => formCfg().then(c => c.ready && recaptcha(c.siteKey)).catch(() => {}), { once: true });
  f.onsubmit = async e => {
    e.preventDefault(); if (btn.disabled || !check()) return;
    btn.disabled = true; btn.textContent = '送出中…';
    try {
      const c = await formCfg(); let token = '';
      if (!c.ready) throw new Error('目前無法送出，請改用下方的 Email 聯絡我們。');
      try { const g = await recaptcha(c.siteKey); token = await g.execute(c.siteKey, { action: form }); } catch { throw new Error('安全驗證沒有載入。請關閉阻擋廣告的程式再試，或改用下方的 Email 聯絡我們。'); }
      const r = await fetch(U('form'), { method: 'POST', headers: { 'Content-Type': 'application/json' }, body: JSON.stringify({ form, ...data(), website: f.elements.website.value, source: src, token }) }).catch(() => null);
      const j = r ? await r.json().catch(() => ({})) : {};
      if (!r || !r.ok || !j.ok) throw new Error(j.error || '目前無法送出，請稍後再試，或改用下方的 Email 聯絡我們。');
      const el = document.getElementById(box);
      if (el) { el.innerHTML = `<div class="ph"><div><h1 tabindex="-1">已收到，謝謝您</h1><p class="lede">${thanks}</p></div></div><p><a href="${U()}">回到首頁</a>　<a href="${U('ranking')}">繼續找酒</a></p>`; el.querySelector('h1').focus(); window.scrollTo(0, 0); }
    } catch (x) { err.textContent = x.message; btn.disabled = false; btn.textContent = label; onFail?.(); }
  };
}
function bindContact() {
  const f = document.getElementById('cform'); if (!f || window.__SSR__) return;
  const err = document.getElementById('cform-err'), t = new URLSearchParams(location.search).get('t'), v = k => f.elements[k].value.trim();
  if (TOPICS.some(x => x[0] === t)) f.elements.topic.value = t;
  bindForm(f, err, { form: 'contact', box: 'contact', data: () => ({ topic: v('topic'), name: v('name'), email: v('email'), line: v('line'), body: v('body') }),
    check: () => { err.textContent = !v('topic') ? '請選擇主旨。' : !v('name') ? '請填寫稱呼。' : !v('email') && !v('line') ? 'Email 或 LINE ID 請至少填一項，我們才能回覆您。' : v('email') && !okMail(v('email')) ? 'Email 格式不正確。' : v('body').length < 5 ? '內容請至少填 5 個字。' : ''; return !err.textContent; },
    thanks: '您的訊息已經送出，我們會用您填寫的聯絡方式回覆。若是資料勘誤，感謝您幫忙讓杉玉錄更正確。' });
}
// 表單開放後才顯示相關按鈕
function showForms() { if (!window.__SSR__ && document.querySelector('[data-form]')) formCfg().then(c => { if (c.ready) document.querySelectorAll('[data-form]').forEach(e => { e.hidden = false; }); }); }
const lineLink = () => SITE.line?.addFriendUrl ? `<a class="btn-line" href="${esc(SITE.line.addFriendUrl)}" target="_blank" rel="noopener">LINE 洽詢${SITE.line.id ? `（${esc(SITE.line.id)}）` : ''}</a>` : '';
function pagePrivacy() {
  const c = ADS.contact || {}, ga = !!SITE.gaId;
  return `<section class="band"><div class="wrap doc">
    <div class="ph"><div><h1>隱私權說明</h1><p class="lede">杉玉錄（sakego.com.tw）重視您的個人資料保護。本頁說明我們在您使用聯絡表單與店家刊登申請時，如何收集、使用與保護您的資料，以及本站使用的其他工具。</p></div></div>
    <h2>我們收集什麼</h2>
    <p>瀏覽杉玉錄不需要註冊或登入。當您填寫本站表單時，我們會收集您主動提供的資料，包括：姓名或稱呼、Email 或 LINE 聯絡方式、訊息內容；店家刊登申請另外包含店名、店家類型、地址、電話、網站或社群連結、聯絡人資料與想刊登的銘柄。表單也會記錄您送出時所在的頁面，方便我們理解您的問題背景。</p>
    <h2>使用目的</h2>
    <p>您的資料僅用於以下目的：</p>
    <ul><li>回覆您的聯絡、意見或資料勘誤</li><li>處理廣告與版位合作洽談</li><li>審核店家刊登申請，並於刊登後聯繫確認資料</li></ul>
    <p>我們不會將您的資料用於上述以外的用途，不會販售，也不會提供給第三方行銷。</p>
    <h2>保存期限</h2>
    <ul><li>一般聯絡與合作洽談資料：保存 1 年，到期刪除。</li><li>未通過審核的店家刊登申請：保存 6 個月，到期刪除。</li><li>已刊登店家的公開資料（店名、地址、電話等）：於刊登期間保存，店家要求下架後移除。</li></ul>
    <p>補充說明：本站每日會產生加密備份，並保留 7 天。您已刪除的資料，在備份到期前仍可能留存於備份檔案中，備份到期後即一併銷毀。備份僅供系統災難復原使用，不作其他用途。</p>
    <h2>資料保護方式</h2>
    <p>表單資料儲存於本站資料庫，聯絡方式等個人資料欄位經加密保存。後台檢視時預設以隱碼方式顯示（例如電話僅顯示末三碼），管理員需通過雙重驗證（OTP）才能查看完整資料，且查看紀錄會被留存備查。本站表單使用 Google reCAPTCHA 防範惡意訊息，該服務會依 Google 的<a href="https://policies.google.com/privacy?hl=zh-TW" target="_blank" rel="noopener">隱私權政策</a>處理必要的技術資料，開始填寫表單時才會載入。本站另外短期保存由 IP 位址轉換的代碼，用來限制送出次數，不保存 IP 位址本身。</p>
    <h2>您的權利</h2>
    <p>您可以隨時透過本站<a href="${U('contact')}?t=privacy">聯絡表單</a>，要求查詢、更正或刪除您提供給我們的個人資料，我們會在確認身分後處理。店家也可以透過<a href="${U('contact')}?t=shop">表單</a>要求更新或下架已刊登的店家資料。是否提供資料由您自由決定；沒有留下聯絡方式時，我們無法回覆或審核刊登。</p>
    <h2>定位：找離我最近的店</h2>
    <p>只有您按下按鈕並在瀏覽器同意後才會取得位置。位置只在您的裝置上計算與店家的距離，不會傳送到本站主機、不會記錄到 Google Analytics，也不會儲存在瀏覽器中，關閉或重新整理頁面就會清除。</p>
    <h2>相機：掃條碼查酒</h2>
    <p>只有您在「掃條碼查酒」頁按下按鈕並在瀏覽器同意後才會開啟相機。條碼在您的手機上辨識，相機畫面不會上傳、錄影或儲存；離開頁面或掃到條碼後相機立即關閉。Google Analytics 只記錄「有沒有查到酒款」，不記錄條碼數字。</p>
    <h2>拍酒標辨識（AI；開放時才提供）</h2>
    <p>您在網站「掃條碼查酒」頁現拍或上傳照片（含相簿舊照與截圖），或在 LINE 官方帳號傳送照片時，該張照片會經由本站主機傳送給 Anthropic, PBC（美國）的 AI 服務辨識酒標文字（銘柄、酒造），再由本站比對杉玉錄的銘柄。網站上的照片會先在您的手機縮小再傳送。除非您勾選「提供給杉玉錄使用」（見下一段），本站不儲存照片；Anthropic 依其商業服務條款處理 API 資料，不用於訓練模型，並可能為安全與濫用監控保留一段期間。請勿拍攝含有個人資料的畫面（例如人臉、收據）。</p>
    <p>為避免濫用，本站以 IP 位址或 LINE 帳號的單向雜湊值記錄「當天用了幾張」，不記錄 IP 或帳號本身，7 天後自動刪除。Google Analytics 只記錄「有沒有對到銘柄」。</p>
    <h2>拍酒標照片的處理方式</h2>
    <p><b>一般辨識：</b>您透過「拍酒標」上傳的照片，僅用於即時辨識，辨識完成後不會保存，也不會用於其他用途。</p>
    <p><b>照片投稿：</b>辨識完成後，若您主動勾選「這張照片是我拍的，同意提供杉玉錄使用」，該照片才會被保存，並可能用於對應酒款的頁面展示，頁面會標示「酒友提供」。未勾選同意的照片，一律不保存。</p>
    <p>若您已投稿照片，日後想撤回，請透過<a href="${U('contact')}?t=privacy">聯絡管道</a>告知，我們會刪除該照片。</p>
    <h3>照片投稿的細節（開放時才提供）</h3>
    <p>預設不勾選；不提供不影響辨識功能。</p>
    <ul><li><b>保存：</b>只有勾選並送出的照片才會保存，而且只存重新壓縮的版本（最長邊 1600 像素，並去除拍攝地點等照片資訊），原始檔不保留。本站不記錄提供者的姓名、IP 或帳號；為防止濫用，只以 IP 位址的單向雜湊值記錄「當天提供了幾張」，7 天後自動刪除。</li>
    <li><b>審核：</b>照片先進入後台待審，由管理人員人工確認（酒標清楚、不是網路或賣場圖片、沒有人臉或住址發票等個人資料），不會自動刊登。未通過的照片直接刪除。</li>
    <li><b>刊登：</b>通過審核的照片可能出現在對應酒款的頁面與銘柄頁的酒款列表，並標示「酒友提供」，不標示提供者身分。</li>
    <li><b>刪除：</b>想撤回已提供的照片，請透過<a href="${U('contact')}?t=privacy">聯絡表單</a>告訴我們酒款名稱與大約提供時間，我們確認後會刪除照片檔案，網站頁面於下次更新時移除。</li></ul>
    <h2>LINE「問毛哥」AI 問答（測試中；開放時才提供）</h2>
    <p>您在 LINE 官方帳號一對一聊天輸入的問題，若不是固定指令（例如「排名」、酒名、條碼），會經由本站主機連同杉玉錄查到的銘柄資料傳送給 Anthropic, PBC（美國）的 AI 服務產生回答；Anthropic 依其商業服務條款處理 API 資料，不用於訓練模型，並可能為安全與濫用監控保留一段期間。</p>
    <p>此功能開放期間，本站會記錄問題原文、回覆方式與字數、估算費用，用於控制用量與抽查回答品質；使用者只以 LINE 帳號的單向雜湊值記錄，不記錄帳號本身，紀錄保存 90 天後自動刪除，僅後台管理人員可查看。請勿在問題中輸入個人資料（例如姓名、電話、地址、健康狀況）。</p>
    <h2>網站流量統計（Google Analytics）</h2>
    <p>聯絡表單與店家刊登申請頁不載入 Google Analytics。</p>
    ${ga ? `<p>本站使用 Google Analytics 4 了解網站使用情形，例如：瀏覽了哪些頁面、停留時間、使用的裝置與瀏覽器、約略所在地區（國家或城市層級）、從哪個網站或搜尋連過來。</p>
    <ul><li>這些資料以統計方式呈現，本站無法從中辨識特定個人。</li>
    <li>Google Analytics 會在您的瀏覽器存放 Cookie（名稱以 <code>_ga</code> 開頭），用來區分不同的造訪。</li>
    <li>依 Google 說明，Google Analytics 4 不會記錄或儲存 IP 位址。資料由 Google 依其<a href="https://policies.google.com/privacy?hl=zh-TW" target="_blank" rel="noopener">隱私權政策</a>處理。</li>
    <li>使用目的：了解哪些內容受歡迎、改善網站內容與瀏覽體驗。本站不會將統計資料出售給第三方。</li></ul>` : '<p>本站目前沒有使用網站流量統計工具。</p>'}
    <h2>如何停用統計</h2>
    <ul><li>安裝 Google 提供的 <a href="https://tools.google.com/dlpage/gaoptout?hl=zh-TW" target="_blank" rel="noopener">Google Analytics 停用瀏覽器外掛程式</a>。</li>
    <li>在瀏覽器設定中封鎖或清除 Cookie，或使用無痕模式。停用後仍可正常瀏覽本站全部內容。</li></ul>
    <h2>其他第三方服務</h2>
    <ul><li><b>字型</b>：本站使用 Google Fonts 顯示字型，您的瀏覽器會向 Google 伺服器下載字型檔。</li>
    <li><b>廣告與外部連結</b>：本站廣告與贊助內容為圖片或文字連結，不使用廣告追蹤程式。點擊後會前往廣告主、LINE、Facebook、YouTube、TikTok 等網站，這些網站依各自的隱私權政策處理您的資料。</li>
    <li><b>毛哥說 LINE 官方帳號自動回覆</b>：您傳給毛哥說 LINE 官方帳號的文字或位置訊息，由 LINE 轉送到本站主機，只用來查詢並回覆清酒資訊與附近店家。本站主機不記錄、不儲存訊息內容、位置或 LINE 使用者識別碼；位置只用來計算與店家的距離。LINE 平台本身依 <a href="https://line.me/zh-hant/terms/policy/" target="_blank" rel="noopener">LINE 隱私權政策</a>處理您的資料。</li>
    <li><b>酒類資料</b>：酒造、銘柄、排名與風味資料來自 <a href="https://sakenowa.com" target="_blank" rel="noopener">Sakenowa 資料計畫</a>，於本站建置時取得，瀏覽時不會將您的資料傳給 Sakenowa。部分酒款規格來自酒結び石川縣開放資料，同樣於建置時取得。</li></ul>
    <h2>聯絡方式</h2>
    <p>對本說明有任何疑問，請使用<a href="${U('contact')}?t=privacy">聯絡頁</a>，或來信：${okMail(c.email) ? `<a href="mailto:${esc(c.email)}?subject=${encodeURIComponent('杉玉錄 隱私權詢問')}">${esc(c.email)}</a>` : '本站社群帳號'}。</p>
    <h2>修訂</h2>
    <p>本說明如有修訂，會直接更新於本頁，不另行通知。最後更新：2026 年 12 月 28 日。</p>
    <p>禁止酒駕，飲酒過量有害健康，未滿十八歲禁止飲酒。</p>
  </div></section>`;
}
function pageTerms() {
  const c = ADS.contact || {}, mail = okMail(c.email) ? `<a href="mailto:${esc(c.email)}">${esc(c.email)}</a>` : '本站社群帳號';
  return `<section class="band"><div class="wrap doc">
    <div class="ph"><div><h1>服務條款</h1><p class="lede">使用杉玉錄（sakego.com.tw，由毛哥說經營）網站與杉玉錄 API，即表示您同意以下條款。</p></div></div>
    <h2>一、服務內容</h2>
    <p>杉玉錄提供日本酒銘柄、酒造、人氣排名、風味、得獎紀錄、毛哥說評分、配餐建議與台灣店家等資訊，僅供參考。本站不販售、不代購任何酒類。</p>
    <h2>二、飲酒與未成年</h2>
    <p>依法未滿 18 歲不得飲酒或購買酒類。禁止酒駕，飲酒過量，有害健康。透過本站或 API 取得的資訊，若用於對外顯示，請一併標示飲酒警語。</p>
    <h2>三、資料來源與正確性</h2>
    <ul><li>酒造、銘柄、人氣排名與風味資料來自 <a href="https://sakenowa.com" target="_blank" rel="noopener">Sakenowa 資料計畫</a>，依其授權條款使用。</li>
    <li>部分酒款規格（石川縣）來自 <a href="https://www.find-sake.me/open-data/" target="_blank" rel="noopener">酒結び（Sake-Musubi）「石川県のお酒 味わいデータ（オープンデータ）」</a>，依 <a href="https://creativecommons.org/licenses/by/4.0/deed.zh-hant" target="_blank" rel="noopener">CC BY 4.0</a> 授權使用；杉玉錄轉換為繁體中文並整理格式。這些數值不是酒造官方數據，也不代表酒結び或酒造為本站背書。</li>
    <li>得獎紀錄由杉玉錄整理，附原始來源；毛哥說評分與配餐建議為個人品飲意見。</li>
    <li>店家資訊由店家提供或杉玉錄整理，實際庫存、價格與營業資訊請以店家為準。</li>
    <li>本站盡力維持資料正確，但不保證完整、即時或無誤，也不對使用資訊造成的結果負責。</li></ul>
    <h2>四、杉玉錄 API</h2>
    <ul><li>API 需使用本站核發的金鑰，請妥善保管，不得公開或轉讓；如有外洩請立即通知我們停用。</li>
    <li>請遵守頻率限制（每把金鑰每分鐘 120 次），不得以 API 大量下載或重建整個資料庫。</li>
    <li>對外顯示 API 資料時，請附上回應中的 <code>url</code> 連結，並標示「資料來源：杉玉錄、Sakenowa」。</li>
    <li>我們可能調整、暫停 API，或停用違反本條款的金鑰。</li></ul>
    <h2>五、智慧財產權</h2>
    <p>本站的文字、評分、版面與標誌屬毛哥說或原權利人所有。引用請註明出處並附連結；未經同意不得大量複製或作為商業用途。</p>
    <h2>六、廣告與外部連結</h2>
    <p>本站含廣告與外部網站連結，相關商品或服務由廣告主或該網站負責。</p>
    <h2>七、隱私權</h2>
    <p>個人資料的處理方式請見<a href="${U('privacy')}">隱私權說明</a>。</p>
    <h2>八、條款修訂與聯絡</h2>
    <p>本條款如有修訂，將公布於本頁。問題請聯絡：${mail}。最後更新：2026 年 12 月 24 日。</p>
  </div></section>`;
}
function shopPlansHtml(title = '店家版位方案') {
  const P = D.shopPlans; if (!P?.show || !P.plans.length) return '';
  return `<section class="plans"><h2>${esc(title)}</h2>${P.note ? `<p class="muted">${esc(P.note)}</p>` : ''}<div class="plan-grid">${P.plans.map(p => `<div class="plan t-${p.tier === '精選' ? 'feat' : p.tier === '推薦' ? 'rec' : 'free'}">
    <b class="plan-n">${esc(p.name)}</b><p class="plan-p">${esc(p.price || '洽詢')}${p.period ? `<small>／${esc(p.period)}</small>` : ''}</p>${p.features ? `<ul>${p.features.split(/\n+/).filter(x => x.trim()).map(x => `<li>${esc(x.trim())}</li>`).join('')}</ul>` : ''}</div>`).join('')}</div>
    <p class="muted" style="font-size:13px">付費版位會標示「贊助」，並附飲酒警語。</p></section>`;
}
function pageAdvertise() {
  const slot = (t, size, where, note) => `<li class="adv-slot"><div class="adv-size">${size}</div><div><b>${t}</b><p>${where}</p>${note ? `<p class="adv-note">${note}</p>` : ''}</div></li>`;
  return `<section class="band"><div class="wrap doc">
    <div class="ph"><div><h1>廣告合作</h1><p class="lede">杉玉錄是毛哥說經營的繁體中文日本酒資料庫，收錄 ${fmt(D.breweries.length)} 間酒造、${fmt(D.brands.length)} 個銘柄，讀者是正在查酒、比較、準備購買的日本酒愛好者。</p></div></div>
    <div class="adv-cta">${contactLinks('杉玉錄 廣告刊登洽詢')}</div>
    <h2>適合的合作夥伴</h2>
    <p>日本酒進口商與代理商、酒舖與網路商店、日本料理與居酒屋、酒器與周邊品牌、日本旅遊與酒藏體驗、品酒活動與課程。</p>
    <h2>廣告版位</h2>
    <ul class="adv-slots">
      ${slot('首頁輪播', '1600×600', '首頁最上方大圖，與網站精選內容交錯輪播，全站曝光最高的位置。', '重要文字請放在畫面中央，手機版會裁切左右兩側。')}
      ${slot('側欄上方', '300×250', '銘柄頁、酒造頁、各縣頁面、搜尋頁的右側（手機版在內容下方）。', '')}
      ${slot('側欄下方', '300×600', '同上，位於側欄下方的直式大版位。', '')}
      ${slot('橫幅', '970×90', '人氣排名頁與得獎紀錄頁的上方。', '')}
      ${slot('銘柄頁贊助卡片', '圖片 600×600＋文字', '銘柄介紹下方、酒造頁「旗下銘柄」上方，例如「在○○酒舖買得到 → 前往購買」。', '最貼近購買決定的位置，適合酒舖、進口商。')}
    </ul>
    <h2>指定投放</h2>
    <p>每則廣告都可以指定只出現在特定的<b>縣</b>、<b>酒造</b>或<b>銘柄</b>頁面，例如：新潟酒造的廣告只出現在新潟相關頁面，進口商的廣告只出現在自家代理酒款的頁面。同一版位可同時刊登多則廣告，每次瀏覽隨機輪替。</p>
    <h2>刊登須知</h2>
    <ul><li>所有廣告與贊助內容皆標示「廣告」或「贊助」，連結附 <code>rel="sponsored"</code>。</li>
    <li><b>酒類廣告</b>須符合菸酒管理法第 37 條：圖片中須清楚標示「禁止酒駕」及「飲酒過量，有害健康」警語，警語至少佔版面 10%、文字至少佔警語區塊一半，且不得以未成年人為對象、不得鼓勵飲酒或宣稱療效。</li>
    <li>點擊連結須為 https 網址。圖片請提供 JPG、PNG 或 WebP。</li>
    <li>價格依版位、期間與指定範圍報價，歡迎來信洽詢。</li></ul>
    ${shopPlansHtml()}
    <div class="adv-cta">${contactLinks('杉玉錄 廣告刊登洽詢')}</div>
  </div></section>`;
}
function adBox(ad, kind, label) {
  const has = ad && (okImg(ad.image) || ad.title);
  const tag = `<span class="ad-tag">廣告${has && ad.advertiser ? '・' + esc(ad.advertiser) : ''}</span>`;
  const body = !has ? `${tag}<span class="ad-txt"><b>廣告位招募中</b><span>${esc(label)}</span>${adContact()}</span>`
    : okImg(ad.image) ? `${tag}<img src="${esc(asset(ad.image))}" alt="${esc(ad.title || ad.advertiser || '廣告')}" loading="lazy">`
    : `${tag}<span class="ad-txt"><b>${esc(ad.title)}</b>${ad.text ? `<span>${esc(ad.text)}</span>` : ''}${ad.cta ? `<em>${esc(ad.cta)} →</em>` : ''}</span>`;
  const link = has && okHref(ad.href) ? `<a class="ad-link" href="${esc(ad.href)}" target="_blank" rel="sponsored noopener">${body}</a>` : `<div class="ad-link">${body}</div>`;
  // 側欄與橫幅不另加警語（依網站經營者決定）；酒類廣告請在廣告圖片內放入法定警語，頁面底部警語條仍常駐
  return `<div class="ad ad-${kind}${has ? '' : ' ad-ph'}">${link}</div>`;
}
const rail = () => `<aside class="rail" aria-label="廣告"><div class="rail-in">${adBox(adPick(ADS.railTop), 'mrec', '側欄廣告・300×250')}${adBox(adPick(ADS.railBottom), 'sky', '側欄廣告・300×600')}</div></aside>`;
const withRail = html => `<div class="shell"><div class="main">${html}</div>${rail()}</div>`;
const banner = () => `<div class="banner-wrap">${adBox(adPick(ADS.banner), 'banner', '橫幅廣告・970×90')}</div>`;

// ---------- 首頁輪播：網站自家內容與廣告交錯 ----------
function carousel() {
  const r1 = D.rankings?.overall?.[0], top = r1 && IDX.brand.get(r1.brandId), tbw = top && IDX.brewery.get(top.breweryId);
  const aw = D.awards.filter(a => a._id).sort((a, b) => b.year - a.year)[0], awb = aw && IDX.brand.get(aw._id);
  const house = [
    { href: U('areas'), tone: 'ink', k: '產地地圖', t: `日本 ${fmt(D.breweries.length)} 間酒造`, p: `依都道府縣瀏覽 ${fmt(D.brands.length)} 個銘柄`, cta: '打開產地地圖', v: '酒蔵' },
    top && { href: U('brand', top.id), tone: 'seal', k: `${ymText()} 全國人氣第一`, t: Z(top), p: tbw ? `${Z(tbw)}・${Z(IDX.area.get(tbw.areaId))}` : '', cta: '看銘柄介紹', v: Z(top) },
    awb && { href: U('awards'), tone: 'cedar', k: `${aw.year} ${aw.competition}`, t: Z(awb), p: String(aw.award).replace(/（.*）/, ''), cta: '看得獎銘柄', v: Z(awb) },
  ].filter(Boolean);
  const cs = arr(ADS.carousel).filter(x => !x.brandIds.length && !x.breweryIds.length && !x.areaIds.length);
  const ads = cs.length ? cs : [null, null];
  const slides = [];
  for (let i = 0; i < Math.max(house.length, ads.length); i++) { if (house[i]) slides.push(house[i]); if (i < ads.length) slides.push({ ad: ads[i] ?? {} }); }
  const html = slides.map((s, i) => {
    if (!s.ad) return `<a class="slide s-${s.tone}" href="${s.href}"><span class="s-v" aria-hidden="true">${[...String(s.v)].slice(0, 4).map(c => `<i>${esc(c)}</i>`).join('')}</span><span class="s-in"><span class="s-k">${esc(s.k)}</span><span class="s-t">${esc(s.t)}</span><span class="s-p">${esc(s.p)}</span><span class="s-cta">${esc(s.cta)} →</span></span></a>`;
    const a = s.ad;
    if (okImg(a.image)) {
      const img = `<img src="${esc(asset(a.image))}" alt="${esc(a.title || a.advertiser || '廣告')}" ${i ? 'loading="lazy"' : ''}>`;
      return `<div class="slide s-ad"><span class="ad-tag">廣告${a.advertiser ? '・' + esc(a.advertiser) : ''}</span>${okHref(a.href) ? `<a href="${esc(a.href)}" target="_blank" rel="sponsored noopener">${img}</a>` : img}</div>`;
    }
    return `<div class="slide s-ph"><span class="ad-tag">廣告</span><span class="s-in"><span class="s-k">首頁輪播廣告位</span><span class="s-t">刊登您的品牌</span><span class="s-p">建議圖片 1600×600・適合台灣酒商、餐廳、酒器與活動</span>${adContact()}</span></div>`;
  }).join('');
  return `<section class="car" aria-roledescription="carousel" aria-label="精選與廣告"><div class="car-track" tabindex="0">${html}</div>
    <div class="car-nav"><button class="car-prev" aria-label="上一張">‹</button><span class="car-dots">${slides.map((_, i) => `<button aria-label="第 ${i + 1} 張"${i ? '' : ' aria-current="true"'}></button>`).join('')}</span><button class="car-next" aria-label="下一張">›</button></div>
    </section>`;
}
// ---------- 飲酒警語（菸酒管理法第 37 條、施行細則第 11 條） ----------
// 規定：警語區塊 ≥ 版面 10%（連續獨立），文字面積 ≥ 警語底色 1/2，顏色與底色對比。
// 做法：依區塊寬度自動挑一行或兩行排版，算出最大字級與所需高度。文字面積以每字 1em×1em、不含空白保守計算。
const WARN_LAYOUTS = [['禁止酒駕　飲酒過量，有害健康'], ['禁止酒駕', '飲酒過量，有害健康']];
// 法規下限：佔版面 10%、文字 50%；保留 0.5% 與 3% 的安全空間（手機上高度約可少 8px）
const WARN_INK = 13, WARN_MIN_SHARE = 0.105, WARN_MIN_FILL = 0.53;
function warnLayout(W, H) {
  let best = null;
  for (const lines of WARN_LAYOUTS) {
    const f = Math.min(W * 0.96 / Math.max(...lines.map(l => [...l].length)), H * 0.9 / (lines.length * 1.08));
    const fill = WARN_INK * f * f / (W * H);
    if (!best || fill > best.fill) best = { lines, f, fill };
  }
  return best;
}
// el：警語元素；area：它所屬版面的高度（不含警語本身）；overlay：警語是否疊在版面內（輪播）
function fitWarn(el, area, overlay) {
  const W = el.clientWidth; if (!W || !area) return;
  const minH = Math.ceil(overlay ? area * WARN_MIN_SHARE : area * WARN_MIN_SHARE / (1 - WARN_MIN_SHARE));
  let pick = null;
  // 又寬又矮的版面（橫幅）要靠加高警語才能讓字夠大，所以搜尋上限也看寬度
  for (let h = minH; h <= Math.max(minH * 4, W * 0.12); h += 2) {
    const l = warnLayout(W, h);
    if (!pick || l.fill > pick.fill) pick = { ...l, h };
    if (l.fill >= WARN_MIN_FILL) { pick = { ...l, h }; break; }
  }
  el.style.height = pick.h + 'px'; el.style.fontSize = pick.f.toFixed(2) + 'px';
  el.dataset.fill = pick.fill.toFixed(3);
  // 「禁止酒駕」以金色強調（內容為程式內固定字串，非外部資料）
  el.innerHTML = pick.lines.map(l => `<span>${l.replace('禁止酒駕', '<b>禁止酒駕</b>')}</span>`).join('');
  return pick.h;
}
function fitWarnings() {
  if (window.__SSR__) return;
  const bar = document.querySelector('.warn-bar'); if (bar) fitWarn(bar, innerHeight, true);
  for (const w of document.querySelectorAll('.ad-warn:not(.car-warn)')) fitWarn(w, w.previousElementSibling?.getBoundingClientRect().height, false);
  const car = document.querySelector('.car'), cw = car?.querySelector('.car-warn');
  if (cw) { const th = car.querySelector('.car-track').getBoundingClientRect().height, h = fitWarn(cw, th, true); if (h) { car.style.setProperty('--cw', h + 'px'); car.style.setProperty('--car-h', th + 'px'); } }
}
let fitT; addEventListener('resize', () => { clearTimeout(fitT); fitT = setTimeout(fitWarnings, 120); });
document.fonts?.ready.then(() => fitWarnings());

let carTimer;
function bindCarousel() {
  clearInterval(carTimer);
  const t = document.querySelector('.car-track'); if (!t) return;
  const car = t.closest('.car'), n = t.children.length, dots = [...car.querySelectorAll('.car-dots button')];
  const cur = () => Math.round(t.scrollLeft / t.clientWidth);
  const go = i => t.scrollTo({ left: ((i + n) % n) * t.clientWidth, behavior: 'smooth' });
  car.querySelector('.car-prev').onclick = () => go(cur() - 1);
  car.querySelector('.car-next').onclick = () => go(cur() + 1);
  dots.forEach((d, i) => d.onclick = () => go(i));
  t.addEventListener('scroll', () => { const c = cur(); dots.forEach((d, i) => d.toggleAttribute('aria-current', i === c)); }, { passive: true });
  let paused = false;
  car.addEventListener('mouseenter', () => paused = true); car.addEventListener('mouseleave', () => paused = false);
  car.addEventListener('focusin', () => paused = true); car.addEventListener('touchstart', () => paused = true, { passive: true });
  if (n > 1 && !window.__SSR__ && !window.matchMedia?.('(prefers-reduced-motion: reduce)').matches)
    carTimer = setInterval(() => { if (!paused && !document.hidden && document.contains(t)) go(cur() + 1); }, 6000);
}

// 首頁「查酒專區」：掃碼、拍酒標、上傳照片都到 /scan/（?m= 直達該模式）。拍酒標與上傳照片、「提供照片」小字依後台開關顯示
function scanZone() {
  if (!SITE.scanEnabled) return '';
  const b = (m, t, ai) => `<a class="sz-b" href="${U('scan')}?m=${m}" data-sz="${m}"${ai ? ' data-ai' : ''}>${t}</a>`;
  return `<section class="band sz" aria-labelledby="sz-h"><div class="wrap"><h2 id="sz-h">手邊這支酒，拍一下就知道</h2>
    <p class="sz-p">掃條碼、拍酒標，或上傳一張照片，馬上看評分、排名和這支酒的介紹。</p>
    <div class="sz-bs">${b('jan', '<span aria-hidden="true">📷</span> 掃條碼')}${b('label', '<span aria-hidden="true">🍶</span> 拍酒標', 1)}${b('upload', '<span aria-hidden="true">🖼</span> 上傳照片', 1)}</div>
    <p class="sz-n" id="sz-share" hidden>查不到的酒，也可以提供照片給我們補上。</p></div></section>`;
}
// 後台開關：拍酒標辨識關閉時拿掉兩顆 AI 按鈕；照片提供打開時才顯示小字
function bindScanZone() {
  const z = document.querySelector('.sz'); if (!z) return;
  fetch(BASE + 'form/label.php', { headers: { accept: 'application/json' } }).then(r => r.ok ? r.json() : {}).then(j => {
    if (j.on !== true) z.querySelectorAll('[data-ai]').forEach(a => a.remove());
    const n = document.getElementById('sz-share'); if (n) n.hidden = !(j.on === true && j.share === true);
  }).catch(() => {});
  z.addEventListener('click', e => { const a = e.target.closest('[data-sz]'); if (a) ga('scan_zone', { mode: a.dataset.sz }); });
}
function pageHome() {
  const top = (D.rankings?.overall || []).slice(0, 10).map(r => IDX.brand.get(r.brandId)).filter(Boolean);
  const aws = D.awards.filter(a => /主席|冠軍/.test(a.award)).sort((a, b) => b.year - a.year || String(a.competition).localeCompare(b.competition)).slice(0, 6);
  const awItem = a => { const b = a._id && IDX.brand.get(a._id), bw = b && IDX.brewery.get(b.breweryId);
    return `<li><span class="n" style="font-size:15px">${esc(a.year)}</span><span><span class="nm">${b ? brandLink(b) : esc(a.brand_zh || a.brand)}</span><span class="sub">${esc(a.competition)} ${esc(String(a.award).replace(/（.*）/, ''))}${bw ? '・' + esc(Z(bw)) + '・' + areaName(bw.areaId) : ''}</span></span><span class="sc">${a.product ? esc(a.product) : ''}</span></li>`; };
  return `${carousel()}
  <div class="strip"><div class="strip-in"><span><b>${fmt(D.breweries.length)}</b> 間酒造</span><span><b>${fmt(D.brands.length)}</b> 個銘柄</span><span><b>${fmt(D.awards.length)}</b> 筆得獎紀錄</span><span>排名更新：${ymText()}</span></div></div>
  ${scanZone()}
  ${withRail(`<section class="band"><div class="wrap"><div class="panel-h"><h2>本月人氣前十</h2><a href="${U('ranking')}">完整排名</a></div>
      <p class="muted" style="margin:0 0 16px;font-size:13px">${ymText()} · Sakenowa 打卡數據</p><div class="cards top10">${top.map(brandCard).join('')}</div></div></section>
    ${D.guides.length ? `<section class="band"><div class="wrap"><div class="panel-h"><h2>毛哥說專欄</h2><a href="${U('guide')}">全部專欄</a></div>
      <div class="g-cards">${D.guides.slice(0, 3).map(guideCard).join('')}</div></div></section>` : ''}
    <section class="band"><div class="wrap"><div class="panel-h"><h2>得獎焦點</h2><a href="${U('awards')}">全部得獎紀錄</a></div>
      <p class="muted" style="margin:0 0 4px;font-size:13px">IWC 冠軍清酒與 Kura Master 主席獎</p><ol class="rank">${aws.map(awItem).join('')}</ol></div></section>
    <section class="band"><div class="wrap"><div class="panel-h"><h2>依地方瀏覽</h2><a href="${U('areas')}">打開產地地圖</a></div>
      <p class="lede" style="margin-top:0">數字為各縣收錄的銘柄數。</p><div class="regions">${regionsHtml()}</div></div></section>`)}`;
}

function regionsHtml() {
  return REGIONS.map(([rn, prefs]) => {
    const as = prefs.map(p => D.areas.find(a => a.name === p || short(a.name) === short(p))).filter(Boolean);
    const brews = as.reduce((s, a) => s + (IDX.brewByArea.get(a.id)?.length || 0), 0);
    return `<section class="region"><h3>${rn}<small>${fmt(brews)} 酒造</small></h3><ul class="prefs">${as.map(a =>
      `<li><a href="${U('area', a.id)}">${esc(Z(a))}<span>${fmt(IDX.brandCountByArea.get(a.id) || 0)}</span></a></li>`).join('')}</ul></section>`;
  }).join('');
}
const ymText = () => /^\d{6}$/.test(D.rankings?.yearMonth || '') ? `${D.rankings.yearMonth.slice(0, 4)} 年 ${+D.rankings.yearMonth.slice(4)} 月` : '—';

// ---------- 產地地圖（木版畫風：墨色濃淡、套色錯位的影子、青海波的海） ----------
function atlasHtml(lv, topArea) {
  const byJa = new Map(D.areas.map(a => [a.name, a]));
  const ring = (cx, cy) => [9, 6.5, 4, 1.6].map((r, i) => `<circle cx="${cx}" cy="${cy}" r="${r}"${i ? ' fill="none"' : ''}/>`).join('');
  const land = D.map.prefs.map(p => {
    const a = byJa.get(p.name), cnt = a ? IDX.brandCountByArea.get(a.id) || 0 : 0, nm = esc(a ? short(Z(a)) : short(p.name));
    return `<a class="pref d${lv(cnt)}${a && topArea.has(a.id) ? ' top' : ''}" data-pid="${p.id}"${a ? ` href="${U('area', a.id)}" data-area="${a.id}"` : ''} aria-label="${nm}：${fmt(cnt)} 個銘柄"><path d="${p.d}"/></a>`;
  }).join('');
  return `<div class="atlas">
    <figure class="atlas-map">
      <svg id="jmap" viewBox="${D.map.vb}" role="group" aria-label="日本各都道府縣的銘柄數地圖">
        <defs><pattern id="sgh" width="18" height="9" patternUnits="userSpaceOnUse"><g class="sgh">${ring(9, 4.5)}${ring(0, 9)}${ring(18, 9)}</g></pattern></defs>
        <rect class="sea" x="-600" y="-600" width="1700" height="1800" fill="url(#sgh)"/>
        <g class="inset" aria-hidden="true"></g>
        <g class="shadow" transform="translate(1.6 2.3)" aria-hidden="true">${D.map.prefs.map(p => `<path data-pid="${p.id}" d="${p.d}"/>`).join('')}</g>
        <g class="land">${land}</g>
        <g class="labels" aria-hidden="true"></g>
      </svg>
      <figcaption>地圖底圖：<a href="https://github.com/VictorCazanave/svg-maps" target="_blank" rel="noopener">svg-maps/japan</a>（CC BY 4.0），沖繩縣移至左上角框內。</figcaption>
    </figure>
    <aside class="atlas-panel" id="apanel" aria-live="polite"></aside>
  </div>`;
}
function atlasDefault() {
  return `<p class="ap-k">日本全國</p><h2 class="ap-t"><span class="ap-hover">滑過地圖<br>看各縣概況</span><span class="ap-touch">點選地圖<br>進入各縣</span></h2>
    <div class="ap-legend"><span>銘柄數</span><span class="ap-scale">${[0, 1, 2, 3, 4].map(i => `<i class="d${i}"></i>`).join('')}</span><span>少 → 多</span></div>
    <p class="ap-seal"><i></i>有銘柄進入全國人氣前十</p>
    <div class="panel-h" style="margin-top:22px"><h3>全國人氣前五</h3><a href="${U('ranking')}">完整排名</a></div>${rankList(D.rankings?.overall || [], { max: 5, showArea: true })}`;
}
function atlasInfo(a) {
  const brews = IDX.brewByArea.get(a.id) || [], rk = (IDX.areaRankList.get(a.id) || []).slice(0, 3);
  const region = REGIONS.find(([, p]) => p.some(x => short(x) === short(a.name)))?.[0] || '';
  return `<p class="ap-k">${esc(region)}</p><h2 class="ap-t">${esc(Z(a))}</h2>
    <div class="ap-figs"><div><b>${fmt(brews.length)}</b><span>酒造</span></div><div><b>${fmt(IDX.brandCountByArea.get(a.id) || 0)}</b><span>銘柄</span></div></div>
    ${rk.length ? `<h3 class="ap-h">縣內人氣前三</h3>${rankList(rk, { showArea: false })}` : '<p class="muted">此縣目前沒有排名資料。</p>'}
    <a class="ap-go" href="${U('area', a.id)}">進入${esc(Z(a))}的酒造名錄 →</a>`;
}
function bindAtlas() {
  const svg = document.getElementById('jmap'), panel = document.getElementById('apanel'); if (!svg || !panel) return;
  panel.innerHTML = atlasDefault();
  if (window.__SSR__ || typeof svg.getBBox !== 'function') return; // 建置時只輸出地圖本體，量測與互動留給瀏覽器
  const NS = 'http://www.w3.org/2000/svg', el = (t, at) => { const e = document.createElementNS(NS, t); for (const k in at) e.setAttribute(k, at[k]); return e; };
  const land = svg.querySelector('.land'), labels = svg.querySelector('.labels');
  // 沖繩移到左上角框內
  const oki = land.querySelector('a.pref[data-pid="okinawa"]'), okiSh = svg.querySelector('.shadow [data-pid="okinawa"]');
  if (oki) {
    const bb = oki.querySelector('path').getBBox(), sc = 1.45, tx = 22 - bb.x * sc, ty = 32 - bb.y * sc, tf = `translate(${tx} ${ty}) scale(${sc})`;
    oki.setAttribute('transform', tf); okiSh?.setAttribute('transform', tf); oki.classList.add('oki');
    const ins = svg.querySelector('.inset');
    ins.append(el('rect', { x: 14, y: 14, width: bb.width * sc + 20, height: bb.height * sc + 26, rx: 4 }));
    // 沖繩的島很小：整個框都可以滑過與點選
    if (oki.getAttribute('href')) { ins.classList.add('hit'); ins.removeAttribute('aria-hidden'); ins.setAttribute('role', 'link'); ins.setAttribute('tabindex', '-1'); }
    const t = el('text', { x: 20, y: 25 }); t.textContent = short(Z(D.areas.find(x => x.name === '沖縄県')) || '沖繩'); ins.append(t);
  }
  // 構圖：以本土與沖繩框為準裁切（鹿兒島的奄美群島、東京的小笠原等遠方離島不撐大畫面）
  let x0 = Infinity, y0 = Infinity, x1 = -Infinity, y1 = -Infinity;
  const grow = b => { x0 = Math.min(x0, b.x); y0 = Math.min(y0, b.y); x1 = Math.max(x1, b.x + b.width); y1 = Math.max(y1, b.y + b.height); };
  for (const a of land.querySelectorAll('a.pref')) if (!['okinawa', 'kagoshima', 'tokyo'].includes(a.dataset.pid)) grow(a.querySelector('path').getBBox());
  grow(svg.querySelector('.inset').getBBox());
  const pad = 10;
  svg.setAttribute('viewBox', `${x0 - pad} ${y0 - pad} ${x1 - x0 + pad * 2} ${y1 - y0 + pad * 2 + 26}`);
  // 縣名：取真正落在陸地上的點，面積夠大的縣才常駐顯示
  for (const a of land.querySelectorAll('a.pref')) {
    const path = a.querySelector('path'), pid = a.dataset.pid; if (pid === 'okinawa') continue;
    const bb = path.getBBox(), N = 18, pts = [];
    for (let i = 0; i < N; i++) for (let j = 0; j < N; j++) { const x = bb.x + (i + .5) * bb.width / N, y = bb.y + (j + .5) * bb.height / N; if (path.isPointInFill(new DOMPoint(x, y))) pts.push([x, y]); }
    if (!pts.length) continue;
    const cx = pts.reduce((s, p) => s + p[0], 0) / pts.length, cy = pts.reduce((s, p) => s + p[1], 0) / pts.length;
    const [lx, ly] = path.isPointInFill(new DOMPoint(cx, cy)) ? [cx, cy] : pts.reduce((b, p) => (p[0] - cx) ** 2 + (p[1] - cy) ** 2 < (b[0] - cx) ** 2 + (b[1] - cy) ** 2 ? p : b);
    const areaU = pts.length / (N * N) * bb.width * bb.height, fs = Math.max(6.5, Math.min(11, Math.sqrt(areaU) / 4.2));
    const lvl = +(a.className.baseVal.match(/d(\d)/) || [0, 0])[1];
    const t = el('text', { x: lx.toFixed(1), y: ly.toFixed(1), 'data-pid': pid, class: `lb${lvl >= 3 ? ' on-dark' : ''}${areaU < 260 ? ' sm' : ''}`, 'font-size': fs.toFixed(1) });
    t.textContent = (a.getAttribute('aria-label') || '').split('：')[0]; labels.append(t);
    if (a.classList.contains('top')) labels.append(el('circle', { class: 'seal-dot', cx: (lx + fs * 1.35).toFixed(1), cy: (ly - fs * .75).toFixed(1), r: 2.6 }));
  }
  // 互動：滑過浮起、面板顯示該縣
  let cur = null;
  const on = a => {
    if (cur === a) return; off(); cur = a; a.classList.add('on'); land.append(a);
    labels.querySelector(`text[data-pid="${a.dataset.pid}"]`)?.classList.add('show');
    const area = IDX.area.get(+a.dataset.area); if (area) panel.innerHTML = atlasInfo(area);
  };
  const off = () => { if (!cur) return; cur.classList.remove('on'); labels.querySelector(`text[data-pid="${cur.dataset.pid}"]`)?.classList.remove('show'); cur = null; };
  land.addEventListener('mouseover', e => { const a = e.target.closest('a.pref'); if (a) on(a); });
  land.addEventListener('focusin', e => { const a = e.target.closest('a.pref'); if (a) on(a); });
  svg.addEventListener('mouseleave', () => { off(); panel.innerHTML = atlasDefault(); });
  const ins = svg.querySelector('.inset.hit');
  if (ins && oki) { ins.addEventListener('mouseover', () => on(oki)); ins.addEventListener('click', () => go(oki.getAttribute('href'))); }
}

function pageAreas() {
  const counts = [...IDX.brandCountByArea.values()];
  const q = counts.filter(Boolean).sort((a, b) => a - b), cut = k => q[Math.floor((q.length - 1) * k)] ?? 0;
  const lv = n => !n ? 0 : n <= cut(.25) ? 1 : n <= cut(.5) ? 2 : n <= cut(.8) ? 3 : 4;
  const topArea = new Set(D.rankings?.overall.slice(0, 10).map(r => IDX.areaOfBrand(r.brandId)));
  const byName = new Map(D.areas.map(a => [short(a.name), a]));
  const tiles = Object.entries(TILES).map(([n, [c, r, w = 1, h = 1]]) => {
    const a = byName.get(n); if (!a) return `<span class="tile d0" style="grid-area:${r + 1}/${c + 1}/span ${h}/span ${w}">${n}</span>`;
    const cnt = IDX.brandCountByArea.get(a.id) || 0;
    return `<a class="tile d${lv(cnt)}${topArea.has(a.id) ? ' top1' : ''}" style="grid-area:${r + 1}/${c + 1}/span ${h}/span ${w}" href="${U('area', a.id)}" title="${esc(Z(a))}：${fmt(IDX.brewByArea.get(a.id)?.length || 0)} 酒造・${fmt(cnt)} 銘柄">${esc(short(Z(a)))}</a>`;
  }).join('');
  const regions = regionsHtml(), ym = ymText();
  return `<section class="band"><div class="wrap">
    <div class="hero-head"><div><h1>依產地瀏覽<br>日本全國的清酒</h1>
      <p class="lede">墨色越濃，代表該縣收錄的銘柄越多；朱印標示有銘柄進入全國前十的縣。滑過地圖看各縣概況，點選進入當地酒造名錄。</p></div>
      <div class="figs"><div><b>${fmt(D.areas.length)}</b><span>都道府縣</span></div><div><b>${fmt(D.breweries.length)}</b><span>酒造</span></div>
      <div><b>${fmt(D.brands.length)}</b><span>銘柄</span></div><div><b>${fmt(D.awards.length)}</b><span>得獎紀錄</span></div></div></div>
    ${D.map ? atlasHtml(lv, topArea) : `<div class="hero"><div class="map-box"><div class="tmap">${tiles}</div>
      <div class="legend">銘柄數 少 <i style="background:var(--t1)"></i><i style="background:var(--t2)"></i><i style="background:var(--t3)"></i><i style="background:var(--t4)"></i> 多
      <span style="margin-left:14px;display:inline-flex;gap:6px;align-items:center"><span class="dot"></span>有全國前十銘柄</span></div></div>
      <div><div class="panel-h"><h2>全國人氣前十</h2><a href="${U('ranking')}">完整 100 名</a></div>
      <p class="muted" style="margin:0 0 4px;font-size:13px">${ym} · Sakenowa 打卡數據</p>
      ${rankList(D.rankings?.overall || [], { max: 10 })}</div></div>`}
  </div></section>
  <section class="band" style="background:var(--paper)"><div class="wrap"><h2>九大地方</h2>
    <p class="lede">數字為各縣收錄的銘柄數。</p><div class="regions">${regions}</div></div></section>`;
}

function pageArea(id) {
  const a = IDX.area.get(id); if (!a) return notFound();
  const brews = (IDX.brewByArea.get(id) || []).slice();
  const rk = IDX.areaRankList.get(id) || [];
  const br = breweryRanking(brews, id).slice(0, 10);
  const region = REGIONS.find(([, p]) => p.some(x => short(x) === short(a.name)))?.[0] || '';
  // 有酒款的銘柄排前面（酒造依旗下酒款有無，再依縣內人氣）
  const nSake = z => IDX.sakesByBrand.get(z.id)?.length || 0, hasSake = b => (IDX.brandByBrew.get(b.id) || []).some(nSake) ? 0 : 1;
  brews.sort((x, y) => {
    const s = b => Math.min(999, ...(IDX.brandByBrew.get(b.id) || []).map(z => IDX.areaRank.get(z.id)?.areaId === id ? IDX.areaRank.get(z.id).rank : 999));
    return hasSake(x) - hasSake(y) || s(x) - s(y) || x.name.localeCompare(y.name, 'ja');
  });
  const ledger = brews.map(b => {
    const bs = (IDX.brandByBrew.get(b.id) || []).slice().sort((x, y) => (nSake(x) ? 0 : 1) - (nSake(y) ? 0 : 1) || brandSort(x, y));
    return `<li data-s="${esc((b.name + ' ' + Z(b) + ' ' + bs.map(x => x.name + ' ' + Z(x)).join(' ')).toLowerCase())}"><a class="bw" href="${U('brewery', b.id)}">${esc(Z(b))}</a>
      <div class="chips">${bs.map(x => `<a class="chip${IDX.overall.has(x.id) || IDX.areaRank.has(x.id) ? ' hot' : ''}${IDX.awardsByBrand.has(x.id) ? ' award' : ''}" href="${U('brand', x.id)}">${esc(Z(x))}${IDX.areaRank.has(x.id) ? `<em>${IDX.areaRank.get(x.id).rank}位</em>` : ''}${nSake(x) ? `<small class="ns">酒款 ${nSake(x)} 支</small>` : ''}</a>`).join('') || '<span class="muted">—</span>'}</div></li>`;
  }).join('');
  return `<section class="band"><div class="wrap">
    ${crumbBar([...geoTrail(null), [Z(a)]])}
    <div class="ph"><div><h1>${esc(Z(a))}</h1><p class="lede">${region ? esc(region) + '・' : ''}${fmt(brews.length)} 間酒造・${fmt(IDX.brandCountByArea.get(id) || 0)} 個銘柄</p></div></div>
    <div class="cols"><div><h2>縣內銘柄排名</h2>${rankList(rk, { showArea: false, scope: id })}</div>
    <div><h2>縣內酒造排名</h2><p class="muted" style="font-size:13px;margin:4px 0 0">依旗下最高分銘柄排序</p>
      ${br.length ? `<ol class="rank">${br.map((r, i) => `<li><span class="n">${i + 1}</span><span><span class="nm"><a href="${U('brewery', r.b.id)}">${esc(Z(r.b))}</a></span>
      <span class="sub">${(IDX.brandByBrew.get(r.b.id) || []).slice().sort(brandSort).slice(0, 3).map(x => esc(Z(x))).join('、')}</span></span>
      <span class="sc">${r.best != null ? r.best.toFixed(2) : '—'}</span></li>`).join('')}</ol>` : '<p class="muted">尚無資料。</p>'}</div></div>
  </div></section>
  <section class="band" style="background:var(--paper)"><div class="wrap"><h2>酒造名錄</h2>
    <div class="tools" style="margin-top:14px"><label class="sr" for="af">篩選</label><input id="af" type="search" placeholder="篩選酒造或銘柄"> <span class="muted" id="afn" style="font-size:14px"></span></div>
    <ul class="ledger" id="ledger">${ledger}</ul></div></section>`;
}

function pageBrewery(id) {
  const b = IDX.brewery.get(id); if (!b) return notFound();
  const bs = (IDX.brandByBrew.get(id) || []).slice().sort(brandSort);
  const best = bs.map(x => IDX.overall.get(x.id)).filter(Boolean).sort((x, y) => x.rank - y.rank)[0];
  const aw = bs.reduce((s, x) => s + (IDX.awardsByBrand.get(x.id)?.length || 0), 0);
  return `<section class="band"><div class="wrap">
    ${crumbBar([...geoTrail(b.areaId), [Z(b)]])}
    <div class="ph"><div><h1>${esc(Z(b))}</h1><p class="lede">${areaName(b.areaId)}</p>${ja(b)}${extLinks(null, b)}</div>
      <div class="figs"><div><b>${bs.length}</b><span>銘柄</span></div><div><b>${best ? best.rank + '位' : '—'}</b><span>全國最佳排名</span></div><div><b>${aw}</b><span>得獎紀錄</span></div></div></div>
    ${sponsorCard()}
    <h2 style="margin-bottom:16px">旗下銘柄</h2>
    ${bs.length ? `<div class="cards">${bs.map(brandCard).join('')}</div>` : '<p class="muted">尚無銘柄資料。</p>'}
  </div></section>`;
}

// 依資料自動產生的介紹：每一句都來自 Sakenowa 數據或得獎紀錄
function describe(b) {
  const bw = IDX.brewery.get(b.breweryId), o = IDX.overall.get(b.id), ar = IDX.areaRank.get(b.id);
  const out = [];
  out.push(`${Z(b)}是${bw ? `位於${Z(IDX.area.get(bw.areaId))}的${Z(bw)}` : ''}所釀造的日本酒銘柄。`);
  const ym = ymText() === '—' ? '' : ymText();
  if (o) out.push(`在 Sakenowa ${ym}的人氣排名中名列全國第 ${o.rank} 名${ar ? `、縣內第 ${ar.rank} 名` : ''}。`);
  else if (ar) out.push(`在 Sakenowa ${ym}的人氣排名中名列縣內第 ${ar.rank} 名。`);
  const c = D.charts.get(b.id);
  if (c) {
    const v = [c.f1, c.f2, c.f3, c.f4, c.f5, c.f6].map((x, i) => [x, FLAVORS[i]]).sort((x, y) => y[0] - x[0]);
    out.push(`依飲家評價繪出的風味圖中，最突出的是「${v[0][1]}」與「${v[1][1]}」，「${v[5][1]}」的表現最低。`);
  }
  const tags = (D.brandTags.get(b.id) || []).map(t => D.tags.get(t)).filter(Boolean).slice(0, 4);
  if (tags.length) out.push(`飲家最常用${tags.map(t => `「${t}」`).join('')}來形容它。`);
  const aws = (IDX.awardsByBrand.get(b.id) || []).slice().sort((x, y) => y.year - x.year);
  if (aws.length) out.push(`曾獲${aws.slice(0, 3).map(a => `${a.year} 年 ${a.competition} ${String(a.award).replace(/（.*）/, '')}`).join('、')}${aws.length > 3 ? ` 等 ${aws.length} 項獎項` : ''}。`);
  const sib = (IDX.brandByBrew.get(b.breweryId) || []).filter(x => x.id !== b.id).sort(brandSort);
  if (sib.length) out.push(`同一酒造還有${sib.slice(0, 3).map(x => `「${Z(x)}」`).join('')}${sib.length > 3 ? `等 ${sib.length} 個` : ''}銘柄。`);
  return out.join('');
}

// 外部連結：用日文原名搜尋圖片、Sakenowa 頁面與酒造官網（Sakenowa 銘柄網址與 API 編號不同，改用站內搜尋）
const gq = (q, img) => `https://www.google.com/search?${img ? 'tbm=isch&' : ''}q=${encodeURIComponent(q)}`;
// ---------- 酒款（毛哥說評分、得獎酒款）----------
const SAKE_GRADES = ['純米大吟釀', '大吟釀', '純米吟釀', '吟釀', '特別純米', '純米', '特別本釀造', '本釀造', '普通酒', '其他'];
// 品牌的代表酒款：後台勾選「代表酒款」的優先，否則取毛哥評分最高的一支
const repSake = brandId => { const l = IDX.sakesByBrand?.get(brandId) || []; return l.find(s => s.featured) || l[0] || null; };
const sakeName = s => `${Z(IDX.brand.get(s.brandId))} ${s.name}`;
// 獎項等級：國際賽最高獎 1、部門最高獎 2、金獎 3
const awardTier = a => /冠軍|Champion|主席|Président/i.test(a.award) ? 1 : /評審團|部門第一|Trophy/i.test(a.award) ? 2 : 3;
const sakeAwards = s => (IDX.awardsByBrand.get(s.brandId) || []).filter(a => a.product && (a.product.includes(s.name) || s.name.includes(a.product)));
function sakeCard(s) {
  const b = IDX.brand.get(s.brandId), bw = b && IDX.brewery.get(b.breweryId);
  return `<a class="sk" href="${U('sake', s.id)}">${okImg(s.image) ? `<img src="${esc(asset(s.image))}" alt="${esc(sakeName(s))}" loading="lazy">` : `<img class="sk-ph" src="${BASE}assets/noimg-card.jpg" alt="" aria-hidden="true" loading="lazy">`}
    <span class="sk-t"><b>${esc(sakeName(s))}</b><span>${[s.grade, bw && Z(bw)].filter(Boolean).map(esc).join('・')}</span>${s.summary ? `<span class="sk-d">${esc(s.summary)}</span>` : ''}</span>
    ${s.score != null ? `<span class="sk-s"><b>${s.score}</b><small>毛哥評分</small></span>` : ''}</a>`;
}
// 酒結び開放資料的出處標示（CC BY 4.0）：不暗示對方或酒造背書、不說是酒造官方數據
const MUSUBI_CREDIT = '<p class="muted src-credit" style="font-size:13px">酒款規格資料來源：<a href="https://www.find-sake.me/open-data/" target="_blank" rel="noopener">酒結び（Sake-Musubi）石川縣開放資料</a>，<a href="https://creativecommons.org/licenses/by/4.0/deed.zh-hant" target="_blank" rel="noopener">CC BY 4.0</a>。杉玉錄轉換為繁體中文並整理格式，數值不是酒造官方數據。</p>';
function pageSake(id) {
  const s = IDX.sake.get(id); if (!s) return notFound();
  const b = IDX.brand.get(s.brandId), bw = IDX.brewery.get(b.breweryId), aw = sakeAwards(s);
  const rank = [...IDX.sake.values()].filter(x => x.score != null).sort((x, y) => y.score - x.score).findIndex(x => x.id === id) + 1;
  const others = (IDX.sakesByBrand.get(s.brandId) || []).filter(x => x.id !== id);
  return `<section class="band"><div class="wrap">
    ${crumbBar([...geoTrail(bw?.areaId), [Z(b), U('brand', b.id)], [sakeName(s)]])}
    <div class="sake-hero">${okImg(s.image) ? `${s.imageBy === 'fan' ? `<figure class="sake-fig"><img class="sake-img" src="${esc(asset(s.image))}" alt="${esc(sakeName(s))}"><figcaption>酒友提供</figcaption></figure>` : `<img class="sake-img" src="${esc(asset(s.image))}" alt="${esc(sakeName(s))}">`}` : `<div class="sake-img sake-ph" aria-hidden="true"><img src="${BASE}assets/noimg.jpg" alt="" width="900" height="600"><small>照片整理中</small></div>`}
      <div><h1>${esc(sakeName(s))}</h1><p class="lede">${[s.grade, bw && Z(bw), bw && Z(IDX.area.get(bw.areaId))].filter(Boolean).map(esc).join('・')}</p>
      ${s.summary ? `<p class="sake-sum">${esc(s.summary)}</p>` : ''}
      ${s.comment ? `<div class="sake-cmt"><h3>毛哥評論</h3><p>${esc(s.comment)}</p></div>` : ''}
      ${(() => { // 有資料才顯示，缺的欄位整欄不出現
        const f = [[s.polish != null && s.polish + '%', '精米步合'], [s.abv && s.abv + '%', '酒精度'], [s.ml && s.ml + ' ml', '容量'], [s.smv, '日本酒度'], [s.acidity, '酸度'], [s.rice, '使用米'], [s.yeast, '酵母'], [s.date, '品飲日期']].filter(x => x[0]);
        const sc = s.score != null ? `<div class="sake-score"><b>${s.score}</b><span>毛哥評分／100（這支酒款）${rank ? `・評分榜第 ${rank} 名` : ''}</span></div>` : '';
        return sc || f.length ? `<div class="facts">${sc}${f.map(([v, l]) => `<div><b${String(v).length > 7 ? ' class="long"' : ''}>${esc(v)}</b><span>${l}</span></div>`).join('')}</div>` : ''; })()}
      ${(() => { const o = IDX.overall.get(b.id), ar = IDX.areaRank.get(b.id), sc = o?.score ?? ar?.score;
        return sc != null ? `<p class="sake-bscore"><b>${Number(sc).toFixed(2)}</b> <span>銘柄評分（${esc(Z(b))} 整個銘柄的 Sakenowa 人氣分數${o ? `・全國 ${o.rank} 位` : ar ? `・縣內 ${ar.rank} 位` : ''}，不是這支酒款的分數）</span></p>` : ''; })()}
      <p class="muted" style="font-size:13px">酒款編號 ${esc(s.id)}${s.jan ? `　JAN 條碼 ${esc(s.jan)}` : ''}</p>
      ${s.source === 'musubi' ? MUSUBI_CREDIT : ''}
      ${s.notes ? `<h3>毛哥說品飲筆記</h3><div class="intro">${paras(s.notes)}</div>` : ''}
      ${s.video ? `<p><a class="btn-video" href="${esc(s.video)}" target="_blank" rel="noopener">▶ 看毛哥說的影片</a></p>` : ''}
      ${aw.length ? `<h3>得獎紀錄</h3><ul class="rank">${aw.map(a => `<li><span class="n" style="font-size:15px">${esc(a.year)}</span><span><span class="nm">${esc(a.competition)}</span><span class="sub">${esc(a.award)}・${esc(a.product)}</span></span></li>`).join('')}</ul>` : ''}
      <p class="muted" style="font-size:13px">${s.score != null ? '評分為毛哥說個人品飲評價，僅供參考。' : ''}品牌人氣排名請見 <a href="${U('brand', b.id)}">${esc(Z(b))}</a>。</p>
      ${whereToBuy(s.brandId, b, true)}${sponsorCard()}</div></div>
  </div></section>
  ${others.length ? `<section class="band" style="background:var(--paper)"><div class="wrap"><h2 style="margin-bottom:16px">${esc(Z(b))} 的其他酒款</h2><div class="sks">${others.map(sakeCard).join('')}</div></div></section>` : ''}`;
}
// ---------- 台灣店家 ----------
const SHOP_TYPES = ['酒舖', '網路商店', '餐廳・居酒屋', '進口商・代理商'];
// 店家座標：後台貼 Google 地圖的「緯度, 經度」（限台灣範圍）
const geo = v => { const m = str(v).match(/^\s*(-?\d{1,2}(?:\.\d+)?)\s*[,，]\s*(-?\d{2,3}(?:\.\d+)?)\s*$/); if (!m) return {};
  const lat = +m[1], lng = +m[2]; return lat > 21 && lat < 27 && lng > 118 && lng < 123 ? { lat, lng } : {}; };
const kmBetween = (a, b) => { const r = Math.PI / 180, x = Math.sin((b.lat - a.lat) * r / 2) ** 2 + Math.cos(a.lat * r) * Math.cos(b.lat * r) * Math.sin((b.lng - a.lng) * r / 2) ** 2; return 12742 * Math.asin(Math.sqrt(x)); };
// 訪客位置：只存在這次瀏覽的記憶體中，不寫入瀏覽器、不傳到主機或統計
let HERE = null;
// 依距離排：附近範圍內的付費店家優先，其餘依遠近；沒有座標的排最後
const nearSort = (list, id) => { const K = D.shopPlans?.boostKm ?? 5;
  return list.map(s => ({ s, d: s.lat != null ? kmBetween(HERE, s) : Infinity })).sort((x, y) => {
    const bx = shopPaid(x.s, id) && x.d <= K, by = shopPaid(y.s, id) && y.d <= K;
    return by - bx || (bx && by ? slotOrder(x.s, id) - slotOrder(y.s, id) || SHOP_TIERS.indexOf(shopTier(x.s)) - SHOP_TIERS.indexOf(shopTier(y.s)) : 0) || x.d - y.d || shopSort(x.s, y.s); }); };
const kmText = d => d === Infinity ? '' : d < 1 ? `${Math.round(d * 1000 / 10) * 10} 公尺` : `${d < 10 ? d.toFixed(1) : Math.round(d)} 公里`;
const nearBtn = scope => (D.shops || []).some(s => s.lat != null) ? `<button type="button" class="near-btn" data-near="${scope}">📍 找離我最近的店</button><span class="near-msg" role="status"></span>` : '';
function drawNear(scope) {
  const box = document.querySelector(`[data-near-list="${scope}"]`); if (!box || !HERE) return;
  const id = scope.startsWith('brand:') ? +scope.slice(6) : null;
  const src = id != null ? (IDX.shopsByBrand.get(id) || []) : (D.shops || []).filter(s => s.lat != null);
  const rows = nearSort(src, id).slice(0, id != null ? 50 : 12);
  box.innerHTML = rows.map(({ s, d }) => shopCard(s, { brands: id == null, noImg: id == null, dist: d, brandId: id })).join('');
  box.hidden = false;
  const t = document.querySelector(`[data-near-title="${scope}"]`); if (t) t.hidden = false;
}
// 店家版位：精選＞推薦＞免費；同等級依後台「排序」數字（小的在前）
const SHOP_TIERS = ['精選', '推薦', '免費'];
const shopTier = s => s.tier;
const shopSort = (x, y) => SHOP_TIERS.indexOf(shopTier(x)) - SHOP_TIERS.indexOf(shopTier(y)) || x.order - y.order
  || (x.type === '網路商店') - (y.type === '網路商店') || TW_CITIES.indexOf(x.city) - TW_CITIES.indexOf(y.city) || x.name.localeCompare(y.name, 'zh-Hant');
const TW_CITIES = ['臺北市', '新北市', '基隆市', '桃園市', '新竹市', '新竹縣', '苗栗縣', '臺中市', '彰化縣', '南投縣', '雲林縣', '嘉義市', '嘉義縣', '臺南市', '高雄市', '屏東縣', '宜蘭縣', '花蓮縣', '臺東縣', '澎湖縣', '金門縣', '連江縣', '其他'];
// 單支銘柄的排序：贊助（整家店付費，或這支酒的贊助版位）→ 這支酒的人工順序 → 原規則。主機端 hosting/inc/source.php 的 shop_sort() 要一樣
const shopPaid = (s, id) => shopTier(s) !== '免費' || !!s.slots[id]?.[1];
const slotOrder = (s, id) => s.slots[id]?.[0] ?? 1e9;
const brandShopSort = id => (x, y) => shopPaid(y, id) - shopPaid(x, id) || slotOrder(x, id) - slotOrder(y, id) || shopSort(x, y);
const mapUrl = s => `https://www.google.com/maps/search/?api=1&query=${encodeURIComponent([s.name, s.address || s.city].filter(Boolean).join(' '))}`;
function shopCard(s, { brands, noImg, dist, brandId } = {}) {
  const tel = s.phone.replace(/[^\d+]/g, '');
  const acts = [
    s.address || s.city && s.type !== '網路商店' ? `<a href="${esc(mapUrl(s))}" target="_blank" rel="noopener noreferrer">地圖導航</a>` : '',
    s.url ? `<a href="${esc(s.url)}" target="_blank" rel="noopener noreferrer nofollow">${s.type === '網路商店' ? '前往購買' : '店家網站'} ↗</a>` : '',
    tel ? `<a href="tel:${esc(tel)}">撥打電話</a>` : '',
  ].filter(Boolean).join('');
  const bl = brands ? s.brandIds.map(i => IDX.brand.get(i)).filter(Boolean) : [];
  const t = shopTier(s), paid = shopPaid(s, brandId), feat = t === '精選';
  return `<li class="shop${paid ? ' paid t-' + (feat ? 'feat' : 'rec') : ''}">${feat && !noImg && okImg(s.image) ? `<img class="shop-img" src="${esc(asset(s.image))}" alt="${esc(s.name)}" loading="lazy">` : ''}
    <div class="shop-h"><b>${esc(s.name)}</b>${paid ? `<span class="shop-badge">${t === '免費' ? '' : t + '・'}贊助</span>` : ''}<span class="shop-t">${esc(s.type)}${s.city && s.city !== '其他' ? '・' + esc(s.city) : ''}</span>${dist != null && dist !== Infinity ? `<span class="shop-d">距離 ${kmText(dist)}</span>` : ''}</div>
    ${paid && s.intro ? `<p class="shop-i">${esc(s.intro)}</p>` : ''}${s.address ? `<p class="shop-a">${esc(s.address)}</p>` : ''}${s.note ? `<p class="shop-n">${esc(s.note)}</p>` : ''}
    ${bl.length ? `<p class="shop-b">有賣：${bl.slice(0, 12).map(brandLink).join('、')}${bl.length > 12 ? ` 等 ${bl.length} 支` : ''}</p>` : ''}
    ${acts ? `<div class="shop-act">${acts}</div>` : ''}${paid ? '<p class="shop-w">禁止酒駕　飲酒過量，有害健康</p>' : ''}</li>`;
}
// 銘柄頁「在台灣哪裡買」
// sake＝true：酒款頁用。店家資料只到銘柄層級，所以寫「有賣這個銘柄的店家」，不寫成這支酒買得到
function whereToBuy(id, b, sake = false) {
  const list = (IDX.shopsByBrand.get(id) || []).slice().sort(brandShopSort(id));
  const nb = list.some(s => s.lat != null) ? nearBtn('brand:' + id) : '';
  return `<section class="buy" aria-labelledby="buy-h"><h3 id="buy-h">${sake ? `台灣有賣 ${esc(Z(b))} 這個銘柄的店家` : '在台灣哪裡買'}</h3>${sake ? '<p class="buy-f">店家是依銘柄整理，不代表每家都有這一支酒款，購買前請先向店家確認。</p>' : ''}${nb ? `<div class="near">${nb}</div>` : ''}
    ${list.length ? `<ul class="shops" data-near-list="brand:${id}">${list.map(s => shopCard(s, { brandId: id })).join('')}</ul>
      <p class="buy-f">店家資訊由杉玉錄整理，實際庫存與價格請以店家為準。</p>`
    : `<p class="buy-e">目前還沒有收錄販售${sake ? '這個銘柄' : '這支酒'}的台灣店家。<a href="${gq(`${b.name} ${Z(b) !== b.name ? Z(b) + ' ' : ''}台灣 購買`)}" target="_blank" rel="noopener">用 Google 搜尋台灣販售資訊 ↗</a></p>`}
    <p class="buy-f">${D.shops?.length ? `<a href="${U('shops')}">看全部台灣店家</a>・` : ''}您的店有賣${sake ? '這個銘柄' : '這支酒'}？<a href="${U('join')}">免費登錄</a></p></section>`;
}
function pageShops() {
  const S = (D.shops || []).slice().sort(shopSort), feat = S.filter(s => shopTier(s) === '精選');
  const groups = [...TW_CITIES.filter(c => c !== '其他').map(c => [c, S.filter(s => s.city === c && s.type !== '網路商店')]), ['網路商店', S.filter(s => s.type === '網路商店')], ['其他地區', S.filter(s => s.city === '其他' && s.type !== '網路商店')]].filter(g => g[1].length);
  return `<section class="band"><div class="wrap">
    <div class="ph"><div><h1>台灣哪裡買日本酒</h1><p class="lede">杉玉錄整理的台灣日本酒店家${S.length ? `，共 ${S.length} 家` : ''}：酒舖、網路商店、餐廳與進口商。每支銘柄頁面也會列出買得到的店家。</p></div><a class="btn-join" href="${U('join')}">店家免費登錄 →</a></div>
    ${nearBtn('all') ? `<div class="near">${nearBtn('all')}</div><h2 class="city-h" data-near-title="all" hidden>離你最近的店家</h2><ul class="shops wide" data-near-list="all" hidden></ul>` : ''}
    ${feat.length ? `<h2 class="city-h">精選店家</h2><ul class="shops wide feat-list">${feat.map(s => shopCard(s, { brands: true })).join('')}</ul>` : ''}
    ${groups.length ? `<nav class="city-nav" aria-label="依縣市">${groups.map(([c, l]) => `<a href="#c-${encodeURIComponent(c)}">${esc(c)}<span>${l.length}</span></a>`).join('')}</nav>
      ${groups.map(([c, l]) => `<h2 class="city-h" id="c-${encodeURIComponent(c)}">${esc(c)}</h2><ul class="shops wide">${l.map(s => shopCard(s, { brands: true, noImg: true })).join('')}</ul>`).join('')}`
    : '<div class="empty"><h3>店家資料整理中</h3><p>即將上線。</p></div>'}
    <p class="buy-f" style="margin-top:28px">店家資訊僅供參考，實際庫存與價格請以店家為準。店家想刊登，請使用<a href="${U('join')}">店家登錄</a>（免費）；店家可隨時要求更正或下架，請<a href="${U('contact')}?t=shop">聯絡我們</a>。依法未滿 18 歲不得購買酒類。</p>
  </div></section>`;
}
function extLinks(b, bw) {
  const L = [];
  if (b) {
    L.push([gq(`${b.name} ${bw?.name || ''} 日本酒`, true), '在 Google 看酒標圖片']);
    L.push([gq(`site:sakenowa.com ${b.name} ${bw?.name || ''}`), '在 Sakenowa 看飲家評價']);
  } else if (bw) L.push([gq(`${bw.name} 日本酒`, true), '在 Google 看圖片']);
  if (bw) L.push([gq(`${bw.name} ${IDX.area.get(bw.areaId)?.name || ''} 酒蔵 公式サイト`), '搜尋酒造官網']);
  return `<div class="ext">${L.map(([u, t]) => `<a href="${esc(u)}" target="_blank" rel="noopener">${esc(t)} ↗</a>`).join('')}</div>`;
}

// 多段文字：空行分段、單一換行轉成 <br>（每段都先跳脫）
const paras = t => str(t).trim() ? str(t).trim().split(/\n\s*\n/).map(p => `<p>${esc(p.trim()).replace(/\n/g, '<br>')}</p>`).join('') : '';

// 銘柄頁「酒款」：只列已上線的（sakes.json 只有已上線）；依特定名稱等級，同等級依酒款名；沒有酒款時整塊不顯示
const gradeRank = g => { const i = SAKE_GRADES.indexOf(g); return i < 0 || g === '其他' ? SAKE_GRADES.length : i; };
const brandSakeList = id => (IDX.sakesByBrand.get(id) || []).slice().sort((x, y) => gradeRank(x.grade) - gradeRank(y.grade) || x.name.localeCompare(y.name, 'ja') || (x.id < y.id ? -1 : 1));
function brandSakes(id) {
  const list = brandSakeList(id);
  if (!list.length) return '';
  const spec = s => [s.polish != null && `精米步合 ${s.polish}%`, s.abv && `酒精度 ${s.abv}%`, s.ml && `${s.ml} ml`].filter(Boolean);
  return `<section class="bsk" aria-labelledby="bsk-h"><h3 id="bsk-h">酒款<small>${list.length} 支</small></h3><ul class="bsk-l">${list.map(s => `<li><a href="${U('sake', s.id)}">${okImg(s.image) ? `<img src="${esc(asset(s.image))}" alt="" loading="lazy">` : ''}<span class="bsk-t"><b>${esc(s.name)}</b>${s.nameJa && s.nameJa !== s.name ? `<span class="bsk-ja" lang="ja">${esc(s.nameJa)}</span>` : ''}<span class="bsk-m">${[s.grade && `<span class="bsk-g">${esc(s.grade)}</span>`, ...spec(s).map(esc)].filter(Boolean).join('<span aria-hidden="true">・</span>')}</span></span></a></li>`).join('')}</ul></section>`;
}
function pageBrand(id) {
  const b = IDX.brand.get(id); if (!b) return notFound();
  const bw = IDX.brewery.get(b.breweryId), o = IDX.overall.get(id), ar = IDX.areaRank.get(id);
  const tags = (D.brandTags.get(id) || []).map(t => D.tags.get(t)).filter(Boolean);
  const aws = IDX.awardsByBrand.get(id) || [];
  const sib = (IDX.brandByBrew.get(b.breweryId) || []).filter(x => x.id !== id).sort(brandSort);
  return `<section class="band"><div class="wrap">
    ${crumbBar([...geoTrail(bw?.areaId), [Z(b)]])}
    <div class="label">${(() => { const x = D.extra.get(id); return okImg(x?.image) ? `<figure class="photo"><img src="${esc(asset(x.image))}" alt="${esc(Z(b))} 酒標" loading="lazy">${x.imageCredit ? `<figcaption>圖片：${esc(x.imageCredit)}</figcaption>` : ''}</figure>` : ''; })() || `<div class="label-card"><span class="small">${bw ? esc(Z(bw)) : ''}<br>${bw ? areaName(bw.areaId) : ''}</span><span class="big">${esc(Z(b))}</span>
      ${o && o.rank <= 10 ? `<span class="stamp">全國<br>${o.rank}位</span>` : aws.length ? '<span class="stamp">得獎</span>' : ''}</div>`}
    <div><h1>${esc(Z(b))}</h1>${ja(b)}${bw ? `<p class="by">酒造：<a href="${U('brewery', bw.id)}">${esc(Z(bw))}</a></p>` : ''}
      <div class="intro">${paras(D.extra.get(id)?.description)}${D.extra.get(id)?.description && /^https:\/\//.test(D.extra.get(id).source || '') ? `<p class="src"><a href="${esc(D.extra.get(id).source)}" target="_blank" rel="noopener">介紹來源 ↗</a></p>` : ''}${D.extra.get(id)?.description ? '<h3 class="intro-h">數據摘要</h3>' : ''}<p>${esc(describe(b))}</p></div>${extLinks(b, bw)}${lineShare(U('brand', id))}${brandSakes(id)}${whereToBuy(id, b)}${sponsorCard()}
      ${b.own ? '<p class="muted no-sn">尚無 Sakenowa 評分資料</p>' : `<div class="facts"><div><b>${o ? o.rank + ' 位' : '—'}${o ? rankMove(id, o.rank, 'all') : ''}</b><span>全國排名</span></div><div><b>${ar ? ar.rank + ' 位' : '—'}${ar ? rankMove(id, ar.rank, ar.areaId) : ''}</b><span>縣內排名</span></div>
      <div><b>${o ? Number(o.score).toFixed(2) : ar ? Number(ar.score).toFixed(2) : '—'}</b><span>人氣分數</span></div><div><b>${aws.length}</b><span>得獎紀錄</span></div></div>`}
      <div class="cols">${b.own ? '' : `<div><h3>風味圖</h3>${radar(D.charts.get(id))}</div>`}
      <div>${b.own ? '' : `<h3>風味標籤</h3>${tags.length ? `<div class="tags">${tags.map(t => `<span class="tag">${esc(t)}</span>`).join('')}</div>` : '<p class="muted">尚無標籤。</p>'}`}
      <h3${b.own ? '' : ' style="margin-top:24px"'}>得獎紀錄</h3>${aws.length ? `<ul class="rank">${aws.map(a => `<li><span class="n" style="font-size:15px">${esc(a.year)}</span><span><span class="nm">${esc(a.competition)}</span><span class="sub">${esc(a.award)}${a.product ? '・' + esc(a.product) : ''}${a.category ? '・' + esc(a.category) : ''}${a.note ? '<br>※ ' + esc(a.note) : ''}</span></span><span class="sc">${/^https?:\/\//.test(a.source || '') ? `<a href="${esc(a.source)}" rel="noopener">來源</a>` : ''}</span></li>`).join('')}</ul>` : '<p class="muted">尚無紀錄。</p>'}</div></div>
    </div></div>
  </div></section>
  ${twInfo(id)}${(IDX.guidesByBrand.get(id) || []).length ? `<section class="band"><div class="wrap"><h2 style="margin-bottom:16px">相關專欄</h2><div class="g-cards">${IDX.guidesByBrand.get(id).slice(0, 3).map(guideCard).join('')}</div></div></section>` : ''}
  ${sib.length ? `<section class="band" style="background:var(--paper)"><div class="wrap"><h2 style="margin-bottom:16px">同酒造的其他銘柄</h2><div class="cards">${sib.map(brandCard).join('').replaceAll('class="card"', 'class="card" style="background:var(--bg)"')}</div></div></section>` : ''}`;
}

function pageRanking() {
  const opts = REGIONS.map(([rn, ps]) => `<optgroup label="${rn}">${ps.map(p => D.areas.find(a => a.name === p)).filter(Boolean).map(a => `<option value="${a.id}">${esc(Z(a))}</option>`).join('')}</optgroup>`).join('');
  const ym = ymText() === '—' ? '' : ymText();
  return `<section class="band"><div class="wrap">
    <div class="ph"><div><h1>人氣排名</h1><p class="lede">依 Sakenowa 使用者打卡與評價統計${ym ? `（${ym}）` : ''}，每月更新。全國排名為前 100 名、各縣排名為縣內前 50 名，兩者分開計算。${IDX.prevYm ? `▲▼ 為與上月（${IDX.prevYm.slice(0, 4)} 年 ${+IDX.prevYm.slice(4)} 月）相比的名次變化。` : ''}</p></div></div>
    ${IDX.guide.has('best-sake-2026') ? `<p class="g-promo"><a href="${U('guide', 'best-sake-2026')}">📖 ${esc(IDX.guide.get('best-sake-2026').title)} →</a></p>` : ''}
    <div class="tabs" id="rtabs"><button aria-pressed="true" data-k="all">全國 100</button>${IDX.prevOverall ? '<button aria-pressed="false" data-k="move">本月升降</button>' : ''}<button aria-pressed="false" data-k="pref">縣別實力</button><button aria-pressed="false" data-k="rep">人氣代表酒款</button>${SITE.showMaogeScore ? '<button aria-pressed="false" data-k="sake">酒款評分</button>' : ''}<button aria-pressed="false" data-k="awardp">得獎酒款</button>${REGIONS.map(([rn]) => `<button aria-pressed="false" data-k="r:${rn}">${rn}</button>`).join('')}</div>
    <div class="tools"><label for="rsel">單一縣</label><select id="rsel"><option value="">—</option>${opts}</select></div>
    <div class="cols w"><div id="rlist"></div><div id="rbrew"></div></div>
  </div></section>`;
}
// 酒造排名清單（national＝依全國前 100 名，否則依縣內排名）
function brewList(br, national) {
  if (!br.length) return '<p class="muted">尚無資料。</p>';
  return `<ol class="rank">${br.map((r, i) => `<li><span class="n">${i + 1}</span><span><span class="nm"><a href="${U('brewery', r.b.id)}">${esc(Z(r.b))}</a></span><span class="sub">${areaName(r.b.areaId)}・${national ? '前 100 名' : '縣內'}上榜 ${r.n} 銘柄</span></span><span class="sc">第 ${r.best} 名</span></li>`).join('')}</ol>`;
}
function drawRanking(key) {
  const L = document.getElementById('rlist'), Rb = document.getElementById('rbrew'), all = D.rankings?.overall || [];
  const brewHead = (t, n) => `<h2>${t}</h2><p class="muted" style="font-size:13px;margin:4px 0 0">${n}</p>`;
  if (key === 'all') {
    L.innerHTML = `<h2>全國・銘柄 100</h2>${rankList(all, { scope: 'all' })}`;
    Rb.innerHTML = brewHead('全國酒造排名', '依旗下銘柄在全國前 100 名中的最佳名次排序，同名次時比上榜支數') + brewList(breweryRanking(D.breweries).slice(0, 30), true);
  } else if (key === 'move') {
    const ups = all.map(r => ({ ...r, d: IDX.prevOverall.has(r.brandId) ? IDX.prevOverall.get(r.brandId) - r.rank : null }));
    const rise = ups.filter(r => r.d > 0).sort((x, y) => y.d - x.d).slice(0, 20), fresh = ups.filter(r => r.d == null);
    L.innerHTML = `<h2>名次上升最多</h2>${rise.length ? rankList(rise, { scope: 'all' }) : '<p class="muted">本月沒有名次上升的銘柄。</p>'}`;
    Rb.innerHTML = `<h2>新進全國前 100</h2><p class="muted" style="font-size:13px;margin:4px 0 0">上月不在全國前 100 名</p>${fresh.length ? rankList(fresh, { scope: 'all' }) : '<p class="muted">本月沒有新進榜的銘柄。</p>'}`;
  } else if (key === 'rep') {
    const top = (D.rankings?.overall || []).slice(0, 20).map(r => ({ r, b: IDX.brand.get(r.brandId) })).filter(x => x.b);
    const done = top.filter(x => repSake(x.b.id)).length;
    L.innerHTML = `<h2>全國人氣前 20 名・代表酒款</h2><p class="muted" style="font-size:13px;margin:4px 0 0">${ymText()}・名次為 Sakenowa 全國人氣排名（品牌），每個品牌由毛哥說挑選一支代表酒款</p>
      <ol class="rank rep">${top.map(({ r, b }) => { const s = repSake(b.id);
        return `<li><span class="n">${r.rank}</span><span>${s
          ? `<span class="nm"><a href="${U('sake', s.id)}">${esc(sakeName(s))}</a>${rankMove(b.id, r.rank, 'all')}</span><span class="sub">${[s.grade, brewName(b.breweryId), areaName(IDX.brewery.get(b.breweryId)?.areaId)].filter(Boolean).join('・')}・<a href="${U('brand', b.id)}">品牌頁</a></span>`
          : `<span class="nm">${brandLink(b)}${rankMove(b.id, r.rank, 'all')}</span><span class="sub">${[brewName(b.breweryId), areaName(IDX.brewery.get(b.breweryId)?.areaId)].filter(Boolean).join('・')}・<span class="rep-todo">代表酒款整理中</span></span>`}</span>
          <span class="sc">${s && s.score != null ? `<span class="sc-big">${s.score}</span><small class="rep-l">毛哥評分</small>` : `<span class="rep-pop">${Number(r.score).toFixed(2)}</span><small class="rep-l">人氣分數</small>`}</span></li>`; }).join('')}</ol>`;
    Rb.innerHTML = brewHead('這個榜怎麼排', '') + `<div class="rep-note"><p>Sakenowa 的人氣排名只統計到品牌（例如「十四代」），沒有單一酒款的排名。</p>
      <p>所以這個榜用<b>品牌的全國人氣名次</b>，每個品牌搭配一支<b>毛哥說挑選的代表酒款</b>：點酒名看品飲筆記${SITE.showMaogeScore ? '與評分' : ''}，點「品牌頁」看人氣與風味。</p>
      <p>目前已整理 <b>${done}</b>／${top.length} 支代表酒款。名次每月隨 Sakenowa 更新。</p></div>`;
  } else if (key === 'sake') {
    const list = [...IDX.sake.values()].filter(s => s.score != null).sort((x, y) => y.score - x.score || (y.date || '').localeCompare(x.date || ''));
    L.innerHTML = `<h2>毛哥說酒款評分榜</h2><p class="muted" style="font-size:13px;margin:4px 0 0">毛哥說親自品飲的酒款，100 分制。個人評價，僅供參考</p>${list.length ? `<ol class="rank">${list.map((s, i) => { const b = IDX.brand.get(s.brandId); return `<li><span class="n">${i + 1}</span><span><span class="nm"><a href="${U('sake', s.id)}">${esc(sakeName(s))}</a></span><span class="sub">${[s.grade, brewName(b.breweryId)].filter(Boolean).join('・')}</span></span><span class="sc sc-big">${s.score}</span></li>`; }).join('')}</ol>` : '<p class="muted">評分整理中，即將上線。</p>'}`;
    const recent = [...IDX.sake.values()].filter(s => s.date).sort((x, y) => y.date.localeCompare(x.date)).slice(0, 10);
    Rb.innerHTML = `<h2>最新品飲</h2>${recent.length ? `<div class="sks one">${recent.map(sakeCard).join('')}</div>` : '<p class="muted">尚無資料。</p>'}`;
  } else if (key === 'awardp') {
    const list = D.awards.filter(a => a.product).slice().sort((x, y) => awardTier(x) - awardTier(y) || (y.year || 0) - (x.year || 0));
    L.innerHTML = `<h2>得獎酒款榜</h2><p class="muted" style="font-size:13px;margin:4px 0 0">依獎項等級排序：國際賽最高獎（IWC 冠軍清酒、Kura Master 主席獎）→ 部門最高獎 → 金獎，同等級依年份新到舊</p>
      <ol class="rank">${list.map((a, i) => { const b = a._brandId && IDX.brand.get(a._brandId), nm = `${b ? Z(b) : esc(a.brand_zh || a.brand)} ${esc(a.product)}`;
        return `<li><span class="n">${i + 1}</span><span><span class="nm">${b ? `<a href="${U('brand', b.id)}">${nm}</a>` : nm}</span><span class="sub">${esc(a.year)} ${esc(a.competition)}・${esc(a.award)}${a.brewery_zh || a.brewery ? '・' + esc(a.brewery_zh || a.brewery) : ''}</span></span><span class="sc"><span class="tier t${awardTier(a)}">${['', '最高獎', '部門首獎', '金獎'][awardTier(a)]}</span></span></li>`; }).join('')}</ol>`;
    const cnt = new Map(); D.awards.forEach(a => { if (a._brandId) cnt.set(a._brandId, (cnt.get(a._brandId) || 0) + 1); });
    const top = [...cnt].sort((x, y) => y[1] - x[1]).slice(0, 15);
    Rb.innerHTML = brewHead('得獎次數最多的品牌', '收錄的 IWC、Kura Master、全國新酒鑑評會紀錄') + `<ol class="rank">${top.map(([id, n], i) => { const b = IDX.brand.get(id); return `<li><span class="n">${i + 1}</span><span><span class="nm">${brandLink(b)}</span><span class="sub">${brewName(b.breweryId)}</span></span><span class="sc">${n} 次</span></li>`; }).join('')}</ol>`;
  } else if (key === 'pref') {
    const st = areaStrength();
    L.innerHTML = `<h2>縣別實力榜</h2><p class="muted" style="font-size:13px;margin:4px 0 0">依各縣在全國前 100 名的銘柄數排序，同數時比最佳名次</p>
      <ol class="rank">${st.map((x, i) => `<li><span class="n">${i + 1}</span><span><span class="nm"><a href="${U('area', x.a.id)}">${esc(Z(x.a))}</a></span><span class="sub">${x.n ? `前 100 名 ${x.n} 支・最佳第 ${x.best} 名` : '未進全國前 100 名'}</span></span><span class="sc">${x.n} 支</span></li>`).join('')}</ol>`;
    const champs = st.slice().sort((x, y) => (IDX.overall.get(x.champ.brandId)?.rank ?? 999) - (IDX.overall.get(y.champ.brandId)?.rank ?? 999) || x.a.id - y.a.id);
    Rb.innerHTML = brewHead('各縣冠軍', '各都道府縣縣內排名第 1 名的銘柄，依全國名次排序') + `<ol class="rank">${champs.map(x => { const b = IDX.brand.get(x.champ.brandId), o = IDX.overall.get(x.champ.brandId); return b ? `<li><span class="n" style="font-size:13px">${esc(short(Z(x.a)))}</span><span><span class="nm">${brandLink(b)}</span><span class="sub">${brewName(b.breweryId)}</span></span><span class="sc">${o ? `全國 ${o.rank}` : '—'}</span></li>` : ''; }).join('')}</ol>`;
  } else if (key.startsWith('r:')) {
    const rn = key.slice(2), ps = REGIONS.find(([n]) => n === rn)[1];
    const ids = new Set(D.areas.filter(a => ps.includes(a.name)).map(a => a.id));
    const inR = r => ids.has(IDX.brewery.get(IDX.brand.get(r.brandId)?.breweryId)?.areaId);
    const champs = [...ids].map(i => ({ ...(IDX.areaRankList.get(i) || [])[0], areaId: i })).filter(r => r.brandId).map(r => ({ ...r, rank: short(Z(IDX.area.get(r.areaId))), note: '縣內第 1' }));
    L.innerHTML = `<h2>${esc(rn)}・全國前 100 名中的銘柄</h2><p class="muted" style="font-size:13px;margin:4px 0 0">名次為全國名次</p>${rankList(all.filter(inR), { scope: 'all' })}
      <h2 style="margin-top:28px">${esc(rn)}・各縣第 1 名</h2>${rankList(champs, { showArea: false })}`;
    Rb.innerHTML = brewHead(`${esc(rn)}・酒造`, '依旗下銘柄在全國前 100 名中的最佳名次排序') + brewList(breweryRanking(D.breweries.filter(b => ids.has(b.areaId))), true);
  } else {
    const id = +key.slice(2), t = esc(Z(IDX.area.get(id)));
    L.innerHTML = `<h2>${t}・縣內銘柄排名</h2>${rankList(IDX.areaRankList.get(id) || [], { scope: id, showArea: false })}`;
    Rb.innerHTML = brewHead(`${t}・酒造`, '依旗下銘柄的最佳縣內名次排序') + brewList(breweryRanking(IDX.brewByArea.get(id) || [], id).slice(0, 30), false);
  }
}

function pageAwards() {
  const list = D.awards.slice().sort((a, b) => (b.year || 0) - (a.year || 0));
  const comps = [...new Set(list.map(a => a.competition))];
  if (!list.length) return `<section class="band"><div class="wrap"><div class="ph"><div><h1>得獎銘柄</h1><p class="lede">Sakenowa 不含得獎資料，這裡讀取 <code>data/awards.json</code>。</p></div></div>
    <div class="empty"><h3>目前還沒有得獎紀錄</h3><p>建議從官方公開名單整理，每筆一列，會自動連結到對應的銘柄頁：</p>
    <ul><li>全國新酒鑑評會 金賞（酒類總合研究所）</li><li>IWC 國際葡萄酒競賽 SAKE 部門</li><li>Kura Master</li><li>全米日本酒歓評会</li></ul>
    <pre>[
  { "brand": "銘柄名", "brewery": "酒造名", "prefecture": "山形県", "competition": "IWC",
    "year": 2025, "award": "Gold", "product": "商品名", "category": "純米吟醸", "source": "https://…" }
]</pre><p class="muted" style="font-size:14px">brand 與 brewery 必須和 Sakenowa 的寫法一致；也可以直接填 brandId。</p></div></div></section>`;
  const rows = list.map(a => { const b = a._id && IDX.brand.get(a._id); const bw = b && IDX.brewery.get(b.breweryId);
    return `<tr data-c="${esc(a.competition)}"><td class="num" data-l="年份">${esc(a.year)}</td><td data-l="銘柄">${b ? brandLink(b) : esc(a.brand_zh || a.brand)}</td><td data-l="酒造">${bw ? `<a href="${U('brewery', bw.id)}">${esc(Z(bw))}</a>` : esc(a.brewery_zh || a.brewery)}</td>
    <td data-l="地區">${bw ? areaName(bw.areaId) : esc(a.prefecture || '—')}</td><td data-l="賽事">${esc(a.competition)}</td>
    <td data-l="獎項">${esc(a.award)}${a.product ? `<span class="sub muted" style="display:block;font-size:13px">${esc(a.product)}</span>` : ''}${a.note ? `<span class="sub" style="display:block;font-size:12px;color:var(--seal)">※ ${esc(a.note)}</span>` : ''}${/^https?:\/\//.test(a.source || '') ? `<a href="${esc(a.source)}" rel="noopener" style="display:block;font-size:13px">來源</a>` : ''}</td></tr>`; }).join('');
  const byArea = new Map(); list.forEach(a => { const aid = (a._id && IDX.areaOfBrand(a._id)) || D.areas.find(x => a.prefecture && short(x.name) === short(a.prefecture))?.id; if (aid) byArea.set(aid, (byArea.get(aid) || 0) + 1); });
  const ar = [...byArea].sort((a, b) => b[1] - a[1]).slice(0, 10), mx = ar[0]?.[1] || 1;
  return `<section class="band"><div class="wrap"><div class="ph"><div><h1>得獎銘柄</h1><p class="lede">${fmt(list.length)} 筆紀錄・${comps.length} 個賽事。</p></div></div>
    <div class="cols w"><div><div class="tabs" id="atabs"><button aria-pressed="true" data-c="">全部</button>${comps.map(c => `<button aria-pressed="false" data-c="${esc(c)}">${esc(c)}</button>`).join('')}</div>
    <div class="scroll"><table class="stack"><thead><tr><th>年份</th><th>銘柄</th><th>酒造</th><th>地區</th><th>賽事</th><th>獎項</th></tr></thead><tbody id="atb">${rows}</tbody></table></div></div>
    <div><h2>得獎最多的縣</h2><ol class="rank">${ar.map(([aid, n], i) => `<li><span class="n">${i + 1}</span><span><span class="nm"><a href="${U('area', aid)}">${areaName(aid)}</a></span><span class="bar"><i style="width:${(n / mx * 100).toFixed(0)}%"></i></span></span><span class="sc">${n} 次</span></li>`).join('')}</ol></div></div>
  </div></section>`;
}

function pageSearch(q) {
  const s = q.trim().toLowerCase();
  const hit = o => o.name.toLowerCase().includes(s) || Z(o).toLowerCase().includes(s);
  const bs = D.brands.filter(hit).sort(brandSort).slice(0, 60);
  const ws = D.breweries.filter(hit).slice(0, 40);
  return `<section class="band"><div class="wrap"><div class="ph"><div><h1>「${esc(q)}」</h1><p class="lede">銘柄 ${bs.length}・酒造 ${ws.length}${bs.length === 60 ? '（僅列前 60）' : ''}</p></div></div>
    ${bs.length ? `<h2 style="margin-bottom:16px">銘柄</h2><div class="cards">${bs.map(brandCard).join('')}</div>` : ''}
    ${ws.length ? `<h2 style="margin:32px 0 8px">酒造</h2><ul class="ledger">${ws.map(b => `<li><a class="bw" href="${U('brewery', b.id)}">${esc(Z(b))}</a><span class="muted">${areaName(b.areaId)}・${(IDX.brandByBrew.get(b.id) || []).length} 銘柄</span></li>`).join('')}</ul>` : ''}
    ${!bs.length && !ws.length ? '<p class="muted">找不到符合的銘柄或酒造。日文名稱請試試漢字或平假名。</p>' : ''}</div></section>`;
}
// ---------- 銘柄編號查詢、店家自助登錄 ----------
// 搜尋全部銘柄（含未收錄頁面的），回傳 [{ b, bw }]
function findBrands(q, max = 30) {
  const s = q.trim().toLowerCase(); if (!s) return [];
  const hit = o => o && (o.name.toLowerCase().includes(s) || Z(o).toLowerCase().includes(s));
  return D.brands.filter(b => hit(b) || hit(IDX.brewery.get(b.breweryId))).sort((x, y) => (hit(y) - hit(x)) || brandSort(x, y)).slice(0, max).map(b => ({ b, bw: IDX.brewery.get(b.breweryId) }));
}
const pickerHtml = (title, note) => `<div class="picker" id="picker"><label class="pk-l" for="pk-q">${title}</label><p class="pk-n">${note}</p>
  <input id="pk-q" type="search" placeholder="輸入酒名或酒造，例：十四代、獺祭、新政" autocomplete="off">
  <ul class="pk-res" id="pk-res"></ul>
  <div class="pk-sel"><b>已選 <span id="pk-n">0</span> 支</b><div id="pk-chips" class="pk-chips"></div>
  <div class="pk-out"><code id="pk-ids">—</code><button type="button" id="pk-copy" class="pk-btn">複製編號</button><button type="button" id="pk-clear" class="pk-btn ghost">清除</button></div></div></div>`;
async function copyText(t, btn) {
  try { await navigator.clipboard.writeText(t); } catch { const x = document.createElement('textarea'); x.value = t; document.body.append(x); x.select(); try { document.execCommand('copy'); } catch { } x.remove(); }
  if (btn) { const o = btn.textContent; btn.textContent = '已複製 ✓'; setTimeout(() => btn.textContent = o, 1500); }
}
function bindPicker(onChange) {
  const q = document.getElementById('pk-q'); if (!q) return;
  const res = document.getElementById('pk-res'), sel = new Map();
  const draw = () => {
    const ids = [...sel.keys()];
    document.getElementById('pk-n').textContent = ids.length;
    document.getElementById('pk-ids').textContent = ids.length ? ids.join(',') : '—';
    document.getElementById('pk-chips').innerHTML = ids.map(id => `<button type="button" class="pk-chip" data-id="${id}">${esc(Z(sel.get(id)))} <small>#${id}</small> ✕</button>`).join('');
    res.querySelectorAll('[data-id]').forEach(li => li.classList.toggle('on', sel.has(+li.dataset.id)));
    onChange && onChange(ids, sel);
  };
  let t;
  q.oninput = () => { clearTimeout(t); t = setTimeout(() => {
    const r = findBrands(q.value);
    res.innerHTML = r.length ? r.map(({ b, bw }) => `<li data-id="${b.id}"><button type="button" class="pk-add"><b>${esc(Z(b))}</b>${b.name !== Z(b) ? `<span class="pk-ja">${esc(b.name)}</span>` : ''}<span class="pk-sub">${bw ? esc(Z(bw)) + '・' + areaName(bw.areaId) : ''}</span><span class="pk-id">#${b.id}</span></button></li>`).join('')
      : q.value.trim() ? '<li class="muted" style="padding:10px">找不到。日文名稱請試試漢字或平假名。</li>' : '';
    draw();
  }, 150); };
  res.onclick = e => { const li = e.target.closest('[data-id]'); if (!li) return; const id = +li.dataset.id; sel.has(id) ? sel.delete(id) : sel.set(id, IDX.brand.get(id)); draw(); };
  document.getElementById('pk-chips').onclick = e => { const c = e.target.closest('[data-id]'); if (c) { sel.delete(+c.dataset.id); draw(); } };
  document.getElementById('pk-copy').onclick = e => sel.size && copyText([...sel.keys()].join(','), e.target);
  document.getElementById('pk-clear').onclick = () => { sel.clear(); draw(); };
  draw();
}
// ---- 掃條碼查酒：相機畫面只在手機上辨識，不上傳；手機沒有內建辨識功能時才載入 ZXing（本站自己的檔案）----
let SCAN = null;
function stopScan() { if (!SCAN) return; SCAN.on = false; clearTimeout(SCAN.t); SCAN.stream?.getTracks().forEach(x => x.stop()); SCAN = null; }
const janCount = () => [...IDX.sake.values()].filter(s => s.jan).length;
const scanOff = () => `<section class="band"><div class="wrap doc"><div class="ph"><div><h1>掃條碼查酒</h1><p class="lede">這個功能暫停中，調整好會再開放。</p></div></div><p>想查一支酒，可以直接<a href="${U('search')}">搜尋銘柄或酒造</a>，或看<a href="${U('ranking')}">人氣排名</a>。</p></div></section>`;
function pageScan() {
  const n = janCount();
  return `<section class="band"><div class="wrap doc scan">
    <div class="ph"><div><h1>掃條碼查酒</h1><p class="lede">在店裡拿起一瓶酒，掃酒瓶背面的條碼，就能看到這支的評分、排名，還有毛哥的評價。</p></div></div>
    <div class="scan-box">
      <div class="scan-cam" id="scan-cam" hidden><video id="scan-v" playsinline muted></video><span class="scan-aim" aria-hidden="true"></span></div>
      <p class="scan-go"><button type="button" class="btn" id="scan-start">開啟相機掃條碼</button></p>
      <p class="scan-st" id="scan-st" role="status"></p>
      <div class="scan-photo" id="scan-photo" hidden><p class="scan-go scan-2"><label class="btn btn-ghost" id="scan-shot">📸 拍酒標・查評價<input type="file" id="scan-file" accept="image/jpeg,image/png,image/webp,image/*" capture="environment" class="sr"></label><label class="btn btn-ghost" id="scan-up">🖼 上傳酒標照片<input type="file" id="scan-upfile" accept="image/*" class="sr"></label></p><p class="muted" style="font-size:13px;margin:6px 0 0">沒有條碼、或條碼查不到時，對準酒瓶正面的酒標拍照；也可以上傳相簿裡的舊照片或截圖（JPG、PNG）。照片會送到 AI（Anthropic）辨識；除非你勾選提供使用，否則杉玉錄不會保存你的照片。</p></div>
      <form class="scan-in" id="scan-form"><label for="scan-num">或輸入條碼下方的數字</label><span><input id="scan-num" inputmode="numeric" autocomplete="off" maxlength="20" placeholder="例 4901234567894"><button class="btn" type="submit">查詢</button></span></form>
      <div id="scan-out" aria-live="polite"></div>
    </div>
    <p class="muted" style="font-size:13px">相機畫面只在你的手機上辨識，不會上傳或儲存。目前收錄 ${n} 支有條碼的酒款，毛哥評過的酒會陸續補上。</p>
  </div></section>`;
}
function scanResult(code) {
  const out = document.getElementById('scan-out'); if (!out) return;
  const v = String(code).replace(/[\s-]/g, '');
  if (!janOk(v)) { out.innerHTML = `<p class="scan-msg bad">「${esc(v)}」不是正確的條碼數字，請再對一次（通常是 13 位數）。</p>`; return; }
  const s = IDX.sakeByJan.get(v) || IDX.sakeByJan.get(v.replace(/^0(?=\d{12}$)/, ''));
  ga('scan_lookup', { found: s ? 1 : 0 });
  if (s) { out.innerHTML = `<p class="scan-msg ok">找到了：條碼 ${esc(v)}</p><div class="sks one">${sakeCard(s)}</div>`; const a = out.querySelector('a[href]'); a?.focus(); return; }
  out.innerHTML = `<p class="scan-msg">條碼 ${esc(v)}：杉玉錄還沒收錄這支酒款。</p><p>可以用<a href="${U('search')}">銘柄搜尋</a>找這個牌子的介紹、排名和台灣哪裡買；想看毛哥評這支酒，歡迎到 LINE 或粉絲頁跟毛哥說。</p>`;
}
// 拍酒標辨識：後台打開才顯示；照片先在手機上縮小（最長邊 1568 像素）再送出
const LABEL_KIND = { sake: '日本酒', craft_sake: 'Craft Sake', liqueur: '梅酒・利口酒', shochu: '燒酎・泡盛' };
// 只讀到銘柄名時的示意圖（自己畫的酒瓶，不用外部照片）：告訴使用者再拍瓶頸小標籤或背標
const LABEL_HINT = `<div class="scan-hint"><p>只讀到銘柄名，<b>分不出是哪一支酒款</b>。再拍一張印有品名的地方：</p>
<svg viewBox="0 0 340 250" role="img" aria-label="酒瓶示意圖：正面大字多半只有銘柄，品名多在瓶頸小標籤和背標">
<g fill="none" stroke="currentColor" stroke-opacity=".55" stroke-width="2"><path d="M70 20h24v40c0 10 20 18 20 40v130a8 8 0 0 1-8 8H58a8 8 0 0 1-8-8V100c0-22 20-30 20-40z"/><path d="M246 20h24v40c0 10 20 18 20 40v130a8 8 0 0 1-8 8h-48a8 8 0 0 1-8-8V100c0-22 20-30 20-40z"/></g>
<rect class="hl" x="64" y="64" width="36" height="22" rx="3"/><text class="hlt" x="82" y="80" text-anchor="middle" font-size="9">純米</text>
<rect class="lb" x="56" y="110" width="52" height="96" rx="4"/><g class="lbt" font-size="18" font-weight="700" text-anchor="middle"><text x="82" y="138">銘</text><text x="82" y="160">柄</text><text x="82" y="182">名</text></g>
<rect class="hl" x="232" y="110" width="52" height="96" rx="4"/><g class="hls" stroke-width="2"><line x1="240" y1="124" x2="276" y2="124"/><line x1="240" y1="134" x2="270" y2="134"/><line x1="240" y1="144" x2="276" y2="144"/><line x1="240" y1="154" x2="266" y2="154"/></g>
<g fill="currentColor">${[[242, 2], [246, 1], [249, 3], [254, 1], [257, 2], [261, 1], [264, 3], [269, 1], [272, 2]].map(([x, w]) => `<rect x="${x}" y="172" width="${w}" height="22"/>`).join('')}</g>
<g font-size="12" fill="currentColor"><text x="82" y="232" text-anchor="middle">正面</text><text x="258" y="232" text-anchor="middle">背面</text></g>
<g font-size="12"><text class="hlt" x="120" y="70">① 瓶頸小標籤</text><text class="mt" x="120" y="86">常寫純米、吟釀</text><text class="mt" x="116" y="192">正面大字</text><text class="mt" x="116" y="208">多半只有銘柄</text>
<text class="hlt" x="226" y="122" text-anchor="end">② 背標</text><text class="mt" x="226" y="138" text-anchor="end">品名・規格</text><text class="mt" x="226" y="154" text-anchor="end">條碼</text></g>
<line class="hls" x1="102" y1="72" x2="117" y2="68" stroke-width="1.5"/></svg>
<p class="muted" style="font-size:13px">示意圖，各酒造的標籤位置不同。背標有條碼的話，也可以直接用「開啟相機掃條碼」。</p></div>`;
function labelResult(j) {
  const out = document.getElementById('scan-out'); if (!out) return;
  const r = j.read || {}, ms = j.matches || [], kind = r.kind || (r.is_sake ? 'sake' : 'other');
  const li = m => { const t = `${esc(m.zh || m.ja)}${m.ja && m.ja !== m.zh ? `（${esc(m.ja)}）` : ''}<span class="muted">｜${esc(m.brewery)}・${esc(m.area)}</span>`; return `<li>${hasPage('brand', m.id) ? `<a href="${U('brand', m.id)}">${t}</a>` : t}</li>`; };
  const ul = a => `<ul class="scan-hits">${a.map(li).join('')}</ul>`;
  if (kind === 'other') {
    ga('label_scan', { found: 0, kind });
    out.innerHTML = r.product
      ? `<p class="scan-msg bad">AI 看到：${esc(r.product)}</p><p>拍酒標辨識只收日本酒、Craft Sake、梅酒、燒酎和泡盛，這張不在範圍內，<b>不扣你的辨識次數</b>。</p>`
      : '<p class="scan-msg bad">這張讀不到酒標，換個角度、靠近酒標再拍一次（不扣你的辨識次數）。</p>';
    return;
  }
  const seen = [r.brand && (r.guessed ? `${r.brand}（酒標是羅馬拼音，AI 推測的寫法）` : r.brand), r.brewery, r.grade].filter(Boolean).join('・') || r.product;
  const own = ms.filter(m => m.byBrand), same = ms.filter(m => !m.byBrand);
  // 命中酒款：直接顯示這支酒款（網站資料還沒更新到這支時，退回銘柄結果）
  const hit = j.sake && IDX.sake.get(j.sake.id);
  if (hit) {
    ga('label_scan', { found: 2, kind });
    out.innerHTML = `<p class="scan-msg ok">找到了：${esc(sakeName(hit))}</p><div class="sks one">${sakeCard(hit)}</div>
      <p><a href="${U('sake', hit.id)}">看酒款介紹、規格和有賣這個銘柄的店家 →</a></p><p class="muted" style="font-size:13px">AI 辨識可能有誤，請以酒標為準。</p>`;
    return;
  }
  // 中低信心：列候選讓使用者點（附酒造與銘柄），不硬猜單一答案
  const cs = (j.cands || []).filter(c => IDX.sake.get(c.id));
  ga('label_scan', { found: own.length || cs.length ? 1 : 0, kind });
  const tag = kind !== 'sake' ? `<span class="muted">（${LABEL_KIND[kind]}）</span>` : '';
  let h = `<p class="scan-msg${own.length || cs.length ? ' ok' : ''}">AI 讀到：${esc(seen || '（看不清楚）')}${tag}</p>`;
  const li2 = c => `<li><a href="${U('sake', c.id)}">${esc(c.brewery)}｜${esc(c.brand)}｜${esc(c.name)}</a>${c.specs && c.specs.length ? `<span class="muted">（${esc(c.specs.join('、'))}吻合）</span>` : ''}</li>`;
  const backBtn = (j.photos || 1) < 2 && LABEL_FRONT ? '<p class="scan-back"><label class="btn">再拍一張背標，辨識更準<input type="file" accept="image/*" capture="environment" id="scan-back-file" hidden></label><br><span class="muted" style="font-size:13px">背標印有製造者、精米步合、酒精度，會和剛剛的正面一起判斷。</span></p>' : '';
  if (cs.length && cs[0].best) {
    // 品名唯一對上、但沒有規格可以核對：大大顯示這一支，請使用者確認
    const b0 = IDX.sake.get(cs[0].id);
    h += `<p>最可能是這支：<b>${esc(cs[0].brewery)}｜${esc(cs[0].brand)}｜${esc(cs[0].name)}</b></p><div class="sks one">${sakeCard(b0)}</div><p class="muted" style="font-size:13px">酒標上沒有讀到精米步合、酒精度可以核對，請確認是不是你手上的酒。</p>`;
    if (cs.length > 1) h += `<p>其他可能：</p><ul class="scan-hits">${cs.slice(1).map(li2).join('')}</ul>`;
  } else if (cs.length) h += `<p>${own.length ? '可能是這幾支，點你手上那支：' : '依製造者和規格，可能是這幾支，點你手上那支：'}</p><ul class="scan-hits">${cs.map(li2).join('')}</ul>`;
  if (own.length) h += `<p>${own.length > 1 ? '可能是這幾個銘柄：' : '對應的銘柄：'}</p>${ul(own)}`;
  // 銘柄定了、酒款沒定（item_unknown）：列出這個銘柄已上線的酒款當候選（照銘柄頁的排序），不能說「還沒有收錄」
  const list = own.length ? brandSakeList(own[0].id) : [];
  const pick = l => `<ul class="bsk-l scan-pick">${l.map(s => `<li><a href="${U('sake', s.id)}">${okImg(s.image) ? `<img src="${esc(asset(s.image))}" alt="" loading="lazy">` : ''}<span class="bsk-t"><b>${esc(s.name)}</b>${s.nameJa && s.nameJa !== s.name ? `<span class="bsk-ja" lang="ja">${esc(s.nameJa)}</span>` : ''}${s.grade ? `<span class="muted">${esc(s.grade)}</span>` : ''}</span></a></li>`).join('')}</ul>`;
  if (list.length && cs.length) h += `<details class="scan-more"><summary>都不是？看這個銘柄已上線的 ${list.length} 支酒款</summary>${pick(list)}</details>`;
  else if (list.length) h += `<p class="scan-msg ok">有找到這個銘柄，你拍的是哪一支？</p>${pick(list)}${j.needName ? `<details class="scan-more"><summary>分不出是哪一支？看品名通常印在哪裡</summary>${LABEL_HINT}</details>` : ''}`;
  else if (own.length) h += `<p>這個銘柄目前還沒有上線的酒款資料。${hasPage('brand', own[0].id) ? `可以先看<a href="${U('brand', own[0].id)}">銘柄介紹、排名和哪裡買</a>。` : ''}</p>`;
  if (own.length && !list.length && j.drafted) h += '<p class="muted">已經記下這支酒款，整理後會上架。</p>';
  if (own.length || cs.length) h += backBtn; // 背標可以在候選裡繼續縮小範圍
  else if (!r.brand && (r.grade || r.name)) h += `<p>只讀到「${esc(r.grade || r.name)}」這類酒的類型，全日本有幾百家都這樣寫，分不出是哪一家。請拍銘柄（通常是直書的漢字，字不一定最大）或背標的製造者。</p>`;
  else h += `<p>杉玉錄還沒有收錄這款${kind === 'sake' ? '' : LABEL_KIND[kind]}。${r.brand ? `可以試試<a href="${U('search')}?q=${encodeURIComponent(r.brand)}">搜尋「${esc(r.brand)}」</a>。` : ''}</p>`;
  if (same.length) h += `<p>${own.length ? '同一間酒造的其他銘柄：' : '同一間酒造的日本酒：'}</p>${ul(same)}`;
  if (!own.length && !cs.length) h += backBtn; // 背標印有製造者、精米步合、酒精度：和剛剛的正面一起判斷
  if (ms.length || cs.length) h += '<p class="muted" style="font-size:13px">AI 辨識可能有誤，請以酒標為準。</p>';
  out.innerHTML = h;
  const bf = document.getElementById('scan-back-file');
  if (bf) bf.addEventListener('change', e => { const f = e.target.files?.[0]; e.target.value = ''; if (f) labelSend(f, true); });
}
// 照片提供（投稿待審）：辨識完才問；預設不勾；沒送出就什麼都不存
function shareBox(j) {
  const out = document.getElementById('scan-out'); if (!out || typeof j.share !== 'string' || !LABEL_FRONT) return;
  const box = document.createElement('form'); box.className = 'scan-share';
  box.innerHTML = `<label class="scan-share-ck"><input type="checkbox" name="agree"> 這張照片是我拍的，我同意提供給杉玉錄使用（可能出現在這支酒的頁面）</label>
    <p class="muted" style="font-size:13px;margin:6px 0">照片只用於杉玉錄網站，會先經審核；不提供也不影響辨識功能。</p><button type="submit" class="btn btn-ghost" disabled>提供照片</button><p class="scan-share-st" role="status"></p>`;
  const ck = box.elements.agree, bt = box.querySelector('button'), st = box.querySelector('.scan-share-st'), token = j.share, photo = LABEL_FRONT, src = LABEL_SRC;
  ck.addEventListener('change', () => { bt.disabled = !ck.checked; });
  box.addEventListener('submit', async e => {
    e.preventDefault(); if (!ck.checked) return;
    bt.disabled = true; st.textContent = '送出中…';
    try {
      const fd = new FormData(); fd.append('token', token); fd.append('agree', '1'); fd.append('src', src); fd.append('photo', photo, 'photo.jpg');
      const r = await fetch(BASE + 'form/photo.php', { method: 'POST', body: fd }), x = await r.json().catch(() => ({}));
      if (!r.ok) { st.textContent = x.error || '照片沒有送出，請稍後再試。'; bt.disabled = false; return; }
      ga('photo_share', { src, matched: j.sake ? 1 : 0 });
      box.innerHTML = '<p class="scan-msg ok">謝謝你提供照片！審核通過後會放上杉玉錄。</p>';
    } catch { st.textContent = '網路連線中斷，請稍後再試。'; bt.disabled = false; }
  });
  out.append(box);
}
let LABEL_FRONT = null; // 這次辨識的正面照（只留在這個網頁裡，給「再拍一張背標」一起送出）
const labelShrink = async file => {
  let bmp; try { bmp = await createImageBitmap(file); } catch { throw new Error(/heic|heif/i.test(file.type + file.name) ? 'heic' : 'read'); }
  const k = Math.min(1, 1568 / Math.max(bmp.width, bmp.height));
  const cv = document.createElement('canvas'); cv.width = Math.round(bmp.width * k); cv.height = Math.round(bmp.height * k); cv.getContext('2d').drawImage(bmp, 0, 0, cv.width, cv.height);
  return new Promise(ok => cv.toBlob(ok, 'image/jpeg', 0.85));
};
const LABEL_RAW_MAX = 40 * 1048576; // 縮圖前的原始檔上限（手機原圖通常 2～10 MB）
let LABEL_SRC = 'shot'; // 這次的照片是現拍（shot）還是上傳（upload）
async function labelSend(file, back = false, src = 'shot') {
  const st = document.getElementById('scan-st'), out = document.getElementById('scan-out');
  const bad = t => { st.textContent = ''; out.innerHTML = `<p class="scan-msg bad">${t}</p>`; };
  if (!back) LABEL_SRC = src;
  if (file.type && !/^image\//.test(file.type)) return bad('這個檔案不是圖片，請選 JPG 或 PNG 照片。');
  if (file.size > LABEL_RAW_MAX) return bad('照片檔案太大（超過 40 MB），請改用截圖或較小的照片。');
  st.textContent = back ? 'AI 正在一起看正面和背標，大約 10～20 秒…' : 'AI 辨識中，大約 5～15 秒…'; out.innerHTML = '';
  let blob;
  try { blob = await labelShrink(file); if (!blob) throw new Error('read'); }
  catch (e) { return bad(e.message === 'heic' ? '這個瀏覽器讀不了 iPhone 的 HEIC 照片。請改用截圖、用「拍酒標」直接拍，或在 iPhone「設定 ＞ 相機 ＞ 格式」選「最相容」。' : '照片讀不出來，請改用 JPG 或 PNG 照片再試一次。'); }
  const ac = new AbortController(), to = setTimeout(() => ac.abort(), 45000);
  try {
    let body = blob, headers = { 'Content-Type': 'image/jpeg' };
    if (back && LABEL_FRONT) { body = new FormData(); body.append('front', LABEL_FRONT, 'front.jpg'); body.append('back', blob, 'back.jpg'); headers = {}; }
    else LABEL_FRONT = blob;
    const r = await fetch(BASE + 'form/label.php', { method: 'POST', headers, body, signal: ac.signal });
    const j = await r.json().catch(() => ({}));
    st.textContent = '';
    if (!r.ok) return bad(esc(j.error || (r.status === 413 ? '照片太大了，請改用截圖或較小的照片。' : '辨識暫時失敗，請再試一次。')));
    ga('label_send', { src: LABEL_SRC });
    labelResult(j); shareBox(j);
  } catch (e) { bad(e?.name === 'AbortError' ? 'AI 辨識逾時（超過 45 秒），網路可能比較慢，請再試一次。' : '網路連線中斷，請確認網路後再試一次。'); }
  finally { clearTimeout(to); }
}
async function zxing() {
  if (window.ZXing) return window.ZXing;
  await new Promise((ok, no) => { const el = document.createElement('script'); el.src = BASE + 'assets/vendor/zxing.min.js'; el.onload = ok; el.onerror = no; document.head.append(el); });
  return window.ZXing;
}
function bindScan() {
  const st = document.getElementById('scan-st'), btn = document.getElementById('scan-start'), cam = document.getElementById('scan-cam'), vid = document.getElementById('scan-v');
  // LINE 內建瀏覽器：有些手機不給相機權限，提供「用手機瀏覽器開啟」
  if (/\bLine\//i.test(navigator.userAgent)) { const u = new URL(location.href); u.searchParams.set('openExternalBrowser', '1'); const p = document.createElement('p'); p.className = 'scan-line'; p.innerHTML = `在 LINE 裡相機打不開？<a href="${esc(u.href)}">改用手機瀏覽器開啟</a>`; btn.parentElement.after(p); }
  const q = new URLSearchParams(location.search).get('jan'); if (q) { document.getElementById('scan-num').value = q; scanResult(q); }
  fetch(BASE + 'form/label.php', { headers: { accept: 'application/json' } }).then(r => r.ok ? r.json() : {}).then(j => { const el = document.getElementById('scan-photo'); if (el && j.on === true) el.hidden = false; }).catch(() => {});
  [['scan-file', 'shot'], ['scan-upfile', 'upload']].forEach(([k, src]) => document.getElementById(k).addEventListener('change', e => { const f = e.target.files?.[0]; e.target.value = ''; if (f) { stopScan(); cam.hidden = true; btn.hidden = false; labelSend(f, false, src); } }));
  // 首頁「查酒專區」直達：?m=jan（掃條碼）、?m=label（拍酒標）、?m=upload（上傳照片）
  const mode = new URLSearchParams(location.search).get('m'), pick = { jan: 'scan-start', label: 'scan-shot', upload: 'scan-up' }[mode];
  if (pick) { const el = document.getElementById(pick); el.classList.add('scan-pick'); (el.closest('[hidden]') ? btn : el).scrollIntoView({ block: 'center' }); (el.closest('label') ? el.querySelector('input') : el).focus({ preventScroll: true }); }
  document.getElementById('scan-form').addEventListener('submit', e => { e.preventDefault(); stopScan(); cam.hidden = true; btn.hidden = false; scanResult(document.getElementById('scan-num').value); });
  btn.addEventListener('click', async () => {
    if (!navigator.mediaDevices?.getUserMedia) { st.textContent = '這個瀏覽器不能使用相機，請直接輸入條碼數字。'; return; }
    stopScan(); const me = SCAN = { on: true }; st.textContent = '正在開啟相機…'; document.getElementById('scan-out').innerHTML = '';
    try {
      me.stream = await navigator.mediaDevices.getUserMedia({ video: { facingMode: { ideal: 'environment' }, width: { ideal: 1280 }, height: { ideal: 720 } }, audio: false });
      if (!me.on) { me.stream.getTracks().forEach(x => x.stop()); return; }
      vid.srcObject = me.stream; cam.hidden = false; btn.hidden = true; await vid.play();
      let read;
      const fmts = ['ean_13', 'ean_8', 'upc_a'];
      if ('BarcodeDetector' in window && (await BarcodeDetector.getSupportedFormats()).includes('ean_13')) { const d = new BarcodeDetector({ formats: fmts }); read = async () => (await d.detect(vid))[0]?.rawValue; }
      else {
        const Z = await zxing(), r = new Z.MultiFormatReader(), h = new Map();
        h.set(Z.DecodeHintType.POSSIBLE_FORMATS, [Z.BarcodeFormat.EAN_13, Z.BarcodeFormat.EAN_8, Z.BarcodeFormat.UPC_A]); h.set(Z.DecodeHintType.TRY_HARDER, true); r.setHints(h);
        const cv = document.createElement('canvas'), cx = cv.getContext('2d', { willReadFrequently: true });
        read = async () => { const w = vid.videoWidth, hh = vid.videoHeight; if (!w) return; const sh = Math.round(hh * 0.5); cv.width = w; cv.height = sh; cx.drawImage(vid, 0, (hh - sh) / 2, w, sh, 0, 0, w, sh);
          try { return r.decode(new Z.BinaryBitmap(new Z.HybridBinarizer(new Z.HTMLCanvasElementLuminanceSource(cv)))).getText(); } catch { return; } };
      }
      st.textContent = '把條碼放進框裡，對準後會自動辨識。'; let last = '';
      const tick = async () => {
        if (!me.on) return; let v; try { v = await read(); } catch { }
        if (v && janOk(v)) { if (v === last) { stopScan(); cam.hidden = true; btn.hidden = false; btn.textContent = '再掃一瓶'; st.textContent = ''; navigator.vibrate?.(60); document.getElementById('scan-num').value = v; scanResult(v); return; } last = v; }
        if (me.on) me.t = setTimeout(tick, 120);
      };
      tick();
    } catch (e) {
      stopScan(); cam.hidden = true; btn.hidden = false;
      st.textContent = e?.name === 'NotAllowedError' ? '沒有相機權限：請在瀏覽器設定允許本網站使用相機，或直接輸入條碼數字。' : '相機無法開啟，請直接輸入條碼數字。';
    }
  });
}
function pageLookup() {
  return `<section class="band"><div class="wrap doc">
    <div class="ph"><div><h1>銘柄編號查詢</h1><p class="lede">後台填「銘柄編號」用：搜尋酒名，點選要的銘柄（可多選），按「複製編號」，再貼到後台欄位。</p></div></div>
    ${pickerHtml('搜尋銘柄', '點一下加入，再點一次取消。編號會依點選順序排列。')}
    <p class="muted" style="font-size:13px;margin-top:18px">店家想自己提供有賣的酒？請他們使用 <a href="${U('join')}">店家登錄</a>。</p>
  </div></section>`;
}
// 申請表的類型（和 hosting/inc/inbox.php 的 JOIN_TYPES 相同）
const JOIN_TYPES = ['酒舖/專賣店', '餐廳/居酒屋', '清酒吧', '百貨/量販酒區', '其他'];
function pageJoin() {
  const opt = l => '<option value="">請選擇</option>' + l.map(x => `<option>${x}</option>`).join('');
  return `<section class="band"><div class="wrap doc" id="joinpage">
    <div class="ph"><div><h1>店家免費刊登說明</h1><p class="lede">您的店有賣清酒嗎？歡迎免費登錄杉玉錄，讓找酒的人找得到您。</p></div><button type="button" class="btn-join" id="join-go">直接填寫申請表</button></div>
    <h2>免費刊登包含什麼</h2>
    <ul><li>在您販售的銘柄頁面「台灣哪裡買」區塊中，列出您的店名與基本資訊。</li><li>在附近店家查詢中被搜尋到。</li></ul>
    <p>免費刊登為基本列名，排序依站方規則安排，不保證特定位置。</p>
    <h2>付費版位（另計）</h2>
    <p>希望排在更前面的店家，可以洽談付費版位：付費店家會優先排序，並標示「贊助」字樣，讓讀者清楚分辨。版位洽談請用<a href="${U('contact')}?t=ad">聯絡表單</a>選「廣告與版位合作」。</p>
    ${shopPlansHtml('想讓店家排在前面？')}
    <h2>申請與審核</h2>
    <ul><li>填寫申請表單後，我們會人工審核，確認資料無誤後才會刊登，不會自動上架。</li><li>審核通過或需要補充資料時，我們會用您填寫的聯絡方式與您聯繫。</li><li>同一家店請勿重複申請；資料有變動請用<a href="${U('contact')}?t=shop">聯絡表單</a>告知，我們會協助更新。</li></ul>
    <h2>資料正確性</h2>
    <p>刊登資料由店家提供，實際庫存與售價以店家現場為準。杉玉錄不販售酒類商品，也不保證各店庫存狀況；前往購買前，建議先向店家確認。</p>
    <h2>下架</h2>
    <p>店家可隨時透過<a href="${U('contact')}?t=shop">聯絡表單</a>要求更新或下架刊登資料，我們確認身分後會儘速處理。</p>
    <h2 id="join-form">店家刊登申請表</h2>
    <form class="join" id="join" novalidate>
      <h3 class="join-h">店家資訊<small>以下資料審核後會公開刊登</small></h3>
      <label>店名 *<input name="name" required maxlength="60" autocomplete="organization"></label>
      <div class="join-2"><label>類型 *<select name="type" required>${opt(JOIN_TYPES)}</select></label><label>縣市 *<select name="city" required>${opt(TW_CITIES)}</select></label></div>
      <label>地址<small class="join-tip">店面地址會公開；住家或個人工作室請只選縣市、不要填地址</small><input name="address" maxlength="120" autocomplete="off"></label>
      <div class="join-2"><label>網站或社群連結<input name="url" type="url" placeholder="https://" maxlength="300"></label><label>店家電話<small class="join-tip">會公開，請填店家市話或公司電話，勿填個人手機</small><input name="phone" maxlength="30" inputmode="tel" autocomplete="off"></label></div>
      <label>店家簡介（一句話）<input name="intro" maxlength="100"></label>
      <label>備註（營業時間、可試飲、有冷藏櫃…）<input name="note" maxlength="120"></label>
      ${pickerHtml('想刊登的銘柄', '搜尋店內有賣的酒並點選，可多選。找不到的酒請寫在下方「其他」。')}
      <label>其他有賣的酒（找不到的請寫這裡）<textarea name="others" rows="2" maxlength="500"></textarea></label>
      <h3 class="join-h">聯絡人<small>不公開，只用於審核與聯繫</small></h3>
      <label>聯絡人 *<input name="contact" required maxlength="50" autocomplete="name"></label>
      <p class="form-note">聯絡電話、Email、LINE ID 請至少填一項。</p>
      <div class="join-2"><label>聯絡電話<input name="tel" maxlength="30" inputmode="tel" autocomplete="tel"></label><label>Email<input name="email" type="email" maxlength="120" autocomplete="email"></label></div>
      <label>LINE ID<small class="join-tip">請填 ID，不是顯示名稱</small><input name="line" maxlength="50" autocomplete="off"></label>
      <div class="trap" hidden aria-hidden="true"><label>請留白<input name="website" tabindex="-1" autocomplete="off"></label></div>
      <label class="join-ck"><input type="checkbox" name="owner"> 我是這家店的負責人，或已取得店家同意代為登錄 *</label>
      <label class="join-ck"><input type="checkbox" name="agree"> 我同意杉玉錄刊登上述店家資料，並確認資料正確；實際庫存與售價以本店為準。 *</label>
      ${FORM_NOTE()}
      <p class="join-err" id="join-err" role="alert"></p>
      <div data-form hidden><button type="submit" class="btn-gold">送出申請</button></div>
      <div id="join-alt" hidden><p class="form-note">也可以改用下面的方式，把內容寄給我們：</p><div class="adv-cta" id="join-send"></div></div>
      ${RC_NOTE}
    </form>
    <p>禁止酒駕，飲酒過量有害健康，未滿十八歲禁止飲酒。</p>
  </div></section>`;
}
function bindJoin() {
  const f = document.getElementById('join'); if (!f) return;
  let ids = [], sel = new Map();
  // 去掉控制字元並把換行改成「、」，避免在內容裡偽造其他欄位
  const v = k => (f.elements[k]?.value || '').replace(/[\u0000-\u001f\u007f\u200b-\u200f\u202a-\u202e\u2066-\u2069]+/g, '、').replace(/、{2,}/g, '、').replace(/^、|、$/g, '').trim();
  const text = () => ['【杉玉錄 店家登錄】', `店名：${v('name')}`, `類型：${v('type')}`, `縣市：${v('city')}`, `地址：${v('address')}`, `網址：${v('url')}`, `電話：${v('phone')}`, `簡介：${v('intro')}`, `備註：${v('note')}`,
    `有賣的銘柄編號：${ids.join(',')}`, `（${ids.map(i => Z(sel.get(i))).join('、')}）`, `其他有賣的酒：${v('others')}`, '', `聯絡人：${v('contact')}`, `聯絡方式：${[v('tel'), v('email'), v('line') && 'LINE ' + v('line')].filter(Boolean).join('／')}`].join('\n');
  const err = document.getElementById('join-err'), badTel = s => s && !/^[\d+\-() #轉]{6,30}$/.test(s);
  const check = () => {
    err.textContent = !v('name') ? '請填寫店名。' : !v('type') ? '請選擇類型。' : !v('city') ? '請選擇縣市。' : v('url') && !/^https:\/\/[^\s<>"]+$/.test(v('url')) ? '網址請填 https:// 開頭。' : badTel(v('phone')) ? '店家電話格式不正確。'
      : !ids.length && !v('others') ? '請至少選一支有賣的酒，或寫在「其他有賣的酒」。' : !v('contact') ? '請填寫聯絡人。' : !v('tel') && !v('email') && !v('line') ? '聯絡電話、Email、LINE ID 請至少填一項，我們才能與您聯繫。'
      : badTel(v('tel')) ? '聯絡電話格式不正確。' : v('email') && !okMail(v('email')) ? 'Email 格式不正確。' : !f.elements.owner.checked ? '請確認您是店家負責人或已取得店家同意。' : !f.elements.agree.checked ? '請勾選同意刊登聲明。' : '';
    return !err.textContent;
  };
  const c = ADS.contact || {}, L = SITE.line || {}, alt = document.getElementById('join-alt');
  document.getElementById('join-send').innerHTML = [
    okMail(c.email) ? '<button type="button" class="btn-ghost" id="join-mail">用 Email 寄出</button>' : '',
    '<button type="button" class="btn-ghost" id="join-copy">複製內容</button>',
    L.addFriendUrl ? `<a class="btn-line" href="${esc(L.addFriendUrl)}" target="_blank" rel="noopener">開啟 LINE 貼上傳送</a>` : '',
  ].join('');
  const mail = document.getElementById('join-mail');
  if (mail) mail.onclick = () => { if (check()) location.href = `mailto:${c.email}?subject=${encodeURIComponent('杉玉錄 店家登錄：' + v('name'))}&body=${encodeURIComponent(text())}`; };
  document.getElementById('join-copy').onclick = e => { if (check()) copyText(text(), e.target); };
  document.getElementById('join-go').onclick = () => { window.scrollTo(0, document.getElementById('join-form').getBoundingClientRect().top + window.scrollY - (document.querySelector('header.top')?.offsetHeight || 0) - 16); f.elements.name.focus({ preventScroll: true }); };
  bindPicker((i, s) => { ids = i; sel = s; });
  if (window.__SSR__) return;
  formCfg().then(x => { if (!x.ready) alt.hidden = false; }); // 表單還沒開放或連不上：保留 Email、LINE
  bindForm(f, err, { form: 'join', box: 'joinpage', check, onFail: () => { alt.hidden = false; },
    data: () => ({ shop: v('name'), type: v('type'), city: v('city'), address: v('address'), phone: v('phone'), url: v('url'), intro: v('intro'), note: v('note'), others: v('others'), brands: ids.slice(0, 100), name: v('contact'), tel: v('tel'), email: v('email'), line: v('line'), owner: f.elements.owner.checked, agree: f.elements.agree.checked }),
    thanks: '您的刊登申請已經送出，我們會人工審核，通過或需要補充資料時會主動與您聯繫，請留意您填寫的聯絡方式。' });
}
const notFound = () => `<section class="band"><div class="wrap"><h1>找不到這一頁</h1><p><a href="${U()}">回到首頁</a></p></div></section>`;

function pageLoader() {
  return `<section class="band"><div class="wrap"><div class="empty"><h1 style="font-size:34px">尚未載入資料</h1>
    <p>網站讀取 <code>data/</code> 資料夾裡的 Sakenowa JSON，失敗時會直接連線 Sakenowa API。兩者都無法取得時，請擇一：</p>
    <ol><li>在專案根目錄執行 <code>node scripts/fetch-data.mjs</code>，再以本機伺服器開啟（<code>npx serve .</code>）。</li>
    <li>從 Sakenowa 下載 7 個 API 的 JSON，直接拖曳到下方。</li></ol>
    <div class="drop" id="drop"><p>拖曳 areas / breweries / brands / rankings / flavor-charts / flavor-tags / brand-flavor-tags 的 JSON</p>
    <label class="btn">選擇檔案<input id="files" type="file" accept=".json,application/json" multiple hidden></label></div></div></div></section>`;
}
function bindLoader() {
  const drop = document.getElementById('drop'), inp = document.getElementById('files');
  const take = async fl => { for (const f of fl) { try { ingest(JSON.parse(await f.text())); } catch (e) { } }
    if (D.brands.length && D.breweries.length && D.areas.length) { index(); route(); } else drop.querySelector('p').textContent = `已讀取 ${fl.length} 個檔案，至少需要 areas、breweries、brands。`; };
  inp.onchange = () => take(inp.files);
  drop.ondragover = e => { e.preventDefault(); drop.classList.add('on'); };
  drop.ondragleave = () => drop.classList.remove('on');
  drop.ondrop = e => { e.preventDefault(); drop.classList.remove('on'); take(e.dataTransfer.files); };
}

// ---------- 專欄／指南 ----------
const GCATS = { guide: '指南', opinion: '毛哥觀點', episode: '集數延伸' };
const GSLUG = /^[a-z0-9]+(?:-[a-z0-9]+)*$/;
const TW_AVAIL = ['常見', '專賣店', '需預訂', '台灣少見'];
const GWARN = '禁止酒駕　飲酒過量，有害健康　未滿十八歲禁止飲酒';
const LINE_ADD = () => SITE.line.addFriendUrl || 'https://lin.ee/Y8D3yzx';
// 建置程式產生的文章資料（HTML 已在建置時過濾）：這裡再檢查一次欄位格式
function cleanGuide(g) {
  if (!g || typeof g !== 'object' || !/^[\w-]{1,64}$/.test(str(g.id))) return null;
  const local = p => /^data\/(?!.*\.\.)[^"'<>:\\\n]+$/.test(str(p)) ? str(p) : /^https:\/\/[^\s"'<>]+$/.test(str(p)) ? str(p) : '';
  return { id: str(g.id), slug: str(g.slug), title: str(g.title), category: GCATS[g.category] ? g.category : 'guide', summary: str(g.summary),
    date: ymd(g.date), updated: ymd(g.updated) || ymd(g.date), author: str(g.author) || '毛哥',
    cover: local(g.cover), coverAlt: str(g.coverAlt), coverWebp: local(g.coverWebp), og: local(g.og), coverSize: Array.isArray(g.coverSize) ? g.coverSize.map(Number) : null,
    html: str(g.html), toc: arr(g.toc).filter(t => t && str(t.id)).map(t => ({ id: str(t.id), text: str(t.text) })),
    faq: arr(g.faq).filter(f => f && str(f.q)).map(f => ({ q: str(f.q), aHtml: str(f.aHtml) })),
    brands: arr(g.brands).map(num).filter(Number.isInteger), related: arr(g.related).map(str), ranking: g.ranking === true,
    seoTitle: str(g.seoTitle), seoDesc: str(g.seoDesc),
    status: ['published', 'scheduled', 'draft'].includes(g.status) ? g.status : 'published', publishAt: str(g.publishAt), checks: arr(g.checks).map(str), live: g.live === true };
}
const ga = (ev, p) => { if (!window.__SSR__ && typeof window.gtag === 'function') window.gtag('event', ev, p); };
const gText = h => str(h).replace(/<[^>]+>/g, ' ').replace(/&nbsp;/g, ' ').replace(/&amp;/g, '&').replace(/&lt;/g, '<').replace(/&gt;/g, '>').replace(/&quot;/g, '"').replace(/&#39;/g, "'").replace(/\s+/g, ' ').trim();
const gDate = s => s ? s.replace(/-/g, '.') : '';
// 網址 → 頁面類型
function guideResolve(v) {
  const s = str(v);
  if (!s) return { type: 'list' };
  let m = s.match(/^category\/([a-z]+)$/); if (m) return GCATS[m[1]] ? { type: 'cat', cat: m[1] } : {};
  m = s.match(/^preview\/([\w-]{1,64})$/); if (m) { const g = D.previews.get(m[1]); return g ? { type: 'preview', g } : { type: 'preview-missing', id: m[1] }; }
  if (IDX.guide?.has(s)) return { type: 'article', g: IDX.guide.get(s) };
  if (D.guideRedirects[s] && IDX.guide?.has(D.guideRedirects[s])) return { redirect: U('guide', D.guideRedirects[s]) };
  return {};
}
const gImg = (g, cls, eager) => {
  if (!g.cover || !okImg(g.cover)) return '';
  const sz = g.coverSize && g.coverSize[0] ? ` width="${g.coverSize[0]}" height="${g.coverSize[1]}"` : '';
  const img = `<img src="${esc(asset(g.cover))}" alt="${esc(g.coverAlt || g.title)}"${sz} ${eager ? 'fetchpriority="high"' : 'loading="lazy"'} decoding="async">`;
  return `<picture class="${cls}">${g.coverWebp ? `<source type="image/webp" srcset="${esc(asset(g.coverWebp))}">` : ''}${img}</picture>`;
};
function guideCard(g) {
  return `<a class="g-card" href="${U('guide', g.slug)}">${gImg(g, 'g-card-img')}<span class="g-card-t"><span class="g-cat">${GCATS[g.category]}</span><b>${esc(g.title)}</b>
    <span class="g-card-s">${esc(cut(g.summary, 70))}</span><span class="g-card-d">最後更新 ${gDate(g.updated)}</span></span></a>`;
}
// 榜單表：[[榜單]] 依「關聯銘柄」的順序
function guideTable(g) {
  const rows = g.brands.map(id => IDX.brand.get(id)).filter(Boolean);
  if (!rows.length) return '';
  return `<div class="g-tbl" role="region" aria-label="榜單（可左右捲動）" tabindex="0"><table class="g-list"><thead><tr><th>#</th><th>銘柄</th><th>酒造・產地</th><th>台灣參考價格帶</th><th>台灣入手難度</th><th>全國人氣</th></tr></thead><tbody>
    ${rows.map((b, i) => { const bw = IDX.brewery.get(b.breweryId), x = D.extra.get(b.id), o = IDX.overall.get(b.id);
      return `<tr><td>${i + 1}</td><td><a href="${U('brand', b.id)}" data-gb="${b.id}">${esc(Z(b))}</a></td><td>${bw ? `${esc(Z(bw))}・${areaName(bw.areaId)}` : '—'}</td><td>${esc(x?.twPrice || '—')}</td><td>${esc(x?.twAvail || '—')}</td><td>${o ? `第 ${o.rank} 名` : '—'}</td></tr>`; }).join('')}
  </tbody></table></div><p class="g-note">價格帶與入手難度僅供參考，實際以店家為準；台灣法規不允許網路販售酒類，本站不提供購買連結。</p>`;
}
function gBrandCard(b) {
  const bw = IDX.brewery.get(b.breweryId), x = D.extra.get(b.id), o = IDX.overall.get(b.id);
  return `<a class="g-bc" href="${U('brand', b.id)}" data-gb="${b.id}"><b>${esc(Z(b))}</b><span>${bw ? `${esc(Z(bw))}・${areaName(bw.areaId)}` : ''}</span>
    <span class="g-bc-m">${[o ? `全國人氣第 ${o.rank} 名` : '', x?.twPrice ? `台灣約 ${esc(x.twPrice)}` : '', x?.twAvail ? esc(x.twAvail) : ''].filter(Boolean).join('・')}</span></a>`;
}
function guideArticle(g, preview) {
  const cat = GCATS[g.category], rel = g.related.map(id => IDX.guideById.get(id)).filter(x => x && x.id !== g.id);
  if (rel.length < 3) for (const x of D.guides) if (rel.length < 3 && x.id !== g.id && !rel.includes(x) && x.category === g.category) rel.push(x);
  const brands = g.brands.map(id => IDX.brand.get(id)).filter(Boolean);
  const body = g.html.replace(/<div data-g-list="1"><\/div>/g, () => guideTable(g));
  const st = { published: '已發布', scheduled: `已排程（${esc(g.publishAt.slice(0, 16).replace('T', ' '))}）`, draft: '草稿' }[g.status];
  return `<article class="guide" data-slug="${esc(g.slug)}">${preview ? `<div class="g-pv"><b>預覽・${st}</b>　這個網址只給你檢查用，搜尋引擎不會收錄。${g.live ? `正式網址：<a href="${U('guide', g.slug)}">${U('guide', g.slug)}</a>` : ''}
      ${g.checks.length ? `<p><b>發布前檢查</b></p><ul>${g.checks.map(c => `<li>${esc(c)}</li>`).join('')}</ul>` : '<p>✓ 發布前檢查全部通過</p>'}</div>` : ''}
    <nav class="crumbs" aria-label="麵包屑"><a href="${U()}">首頁</a> / <a href="${U('guide')}">專欄</a> / <a href="${U('guide', 'category/' + g.category)}">${cat}</a></nav>
    <h1>${esc(g.title)}</h1>
    <p class="g-meta"><span>作者　${esc(g.author)}</span><span>發布　<time datetime="${g.date}">${gDate(g.date)}</time></span><span>最後更新　<time datetime="${g.updated}">${gDate(g.updated)}</time></span></p>
    ${gImg(g, 'g-cover', true)}
    <div class="g-sum" role="note"><b>重點摘要</b><p>${esc(g.summary)}</p></div>
    ${g.toc.length >= 2 ? `<nav class="g-toc" aria-label="目錄"><b>目錄</b><ol>${g.toc.map(t => `<li><a href="#${esc(t.id)}">${esc(t.text)}</a></li>`).join('')}${g.faq.length ? '<li><a href="#faq">常見問題</a></li>' : ''}</ol></nav>` : ''}
    <div class="g-body">${body}</div>
    ${g.faq.length ? `<section class="g-faq" aria-labelledby="faq"><h2 id="faq">常見問題</h2>${g.faq.map((f, i) => `<details${i === 0 ? ' open' : ''}><summary><h3>${esc(f.q)}</h3></summary><div class="g-a">${f.aHtml}</div></details>`).join('')}</section>` : ''}
    ${brands.length ? `<section class="g-brands"><h2>本文提到的銘柄</h2><div class="g-bcs">${brands.map(gBrandCard).join('')}</div></section>` : ''}
    <aside class="g-line"><div><b>加入毛哥說 LINE</b><span>新文章、新酒介紹與活動消息，第一時間通知你。</span></div>
      <a class="line-btn" href="${esc(LINE_ADD())}" target="_blank" rel="noopener" data-gline="1">${LINE_ICON}<span>加入好友</span></a></aside>
    ${rel.length ? `<section class="g-more"><h2>延伸閱讀</h2><div class="g-cards">${rel.slice(0, 3).map(guideCard).join('')}</div></section>` : ''}
    <p class="g-warn" role="note">${GWARN.split('　').map(t => `<span>${t}</span>`).join('')}</p>
  </article>`;
}
function guideIndex(cat) {
  const list = cat ? D.guides.filter(g => g.category === cat) : D.guides;
  const sec = c => { const l = D.guides.filter(g => g.category === c); return l.length ? `<section class="g-sec"><div class="panel-h"><h2>${GCATS[c]}</h2>${cat ? '' : `<a href="${U('guide', 'category/' + c)}">看全部</a>`}</div><div class="g-cards">${l.map(guideCard).join('')}</div></section>` : ''; };
  return `<section class="band"><div class="wrap">
    ${cat ? `<nav class="crumbs" aria-label="麵包屑"><a href="${U()}">首頁</a> / <a href="${U('guide')}">專欄</a></nav>` : ''}
    <div class="ph"><div><h1>${cat ? GCATS[cat] : '毛哥說專欄'}</h1><p class="lede">${cat ? GUIDE_CAT_DESC[cat] : '日本酒怎麼選、怎麼配、在台灣去哪裡找：毛哥用杉玉錄的資料，把選酒這件事講清楚。'}</p></div></div>
    <nav class="g-tabs" aria-label="專欄分類"><a href="${U('guide')}"${cat ? '' : ' aria-current="page"'}>全部</a>${Object.entries(GCATS).map(([c, n]) => `<a href="${U('guide', 'category/' + c)}"${cat === c ? ' aria-current="page"' : ''}>${n}</a>`).join('')}</nav>
    ${!list.length ? '<p class="muted" style="margin:32px 0">第一篇專欄即將推出，先<a href="' + esc(LINE_ADD()) + '" target="_blank" rel="noopener">加入毛哥說 LINE</a>，上線時通知你。</p>'
      : cat ? `<div class="g-cards">${list.map(guideCard).join('')}</div>` : Object.keys(GCATS).map(sec).join('')}
  </div></section>`;
}
const GUIDE_CAT_DESC = { guide: '選酒、送禮、保存與配餐的完整指南，附榜單與常見問題。', opinion: '毛哥對日本酒的觀察與看法。', episode: '毛哥說影片的延伸整理：片中提到的酒款、酒造與資料出處。' };
function guidePage(r) {
  if (r.type === 'list') return guideIndex('');
  if (r.type === 'cat') return guideIndex(r.cat);
  if (r.type === 'article') return `<section class="band"><div class="wrap">${guideArticle(r.g)}</div></section>`;
  if (r.type === 'preview') return `<section class="band"><div class="wrap">${guideArticle(r.g, true)}</div></section>`;
  if (r.type === 'preview-missing') return `<section class="band"><div class="wrap"><h1>預覽還沒準備好</h1><p class="lede">後台存檔後約 3 分鐘網站才會更新，請稍後重新整理。</p></div></section>`;
  return notFound();
}
function guideMeta(m, v, home) {
  const r = guideResolve(v), sfx = `｜${SITE_NAME}`;
  if (r.type === 'list' || r.type === 'cat') {
    const list = r.cat ? D.guides.filter(g => g.category === r.cat) : D.guides;
    m.title = r.cat ? `${GCATS[r.cat]}｜毛哥說專欄${sfx}` : `毛哥說專欄：日本酒選酒、送禮、配餐指南${sfx}`;
    m.desc = r.cat ? GUIDE_CAT_DESC[r.cat] : '毛哥說的日本酒專欄：新手選酒、送禮推薦、台灣哪裡買、配餐與保存，搭配杉玉錄的排名與銘柄資料。';
    m.lastmod = list.reduce((x, g) => g.updated > x ? g.updated : x, '');
    if (!list.length) m.robots = 'noindex,follow'; // 還沒有文章的分類：先不收錄（避免空白頁）
    m.ld.push(crumbs([home, ['專欄', U('guide')], r.cat && [GCATS[r.cat], m.path]]),
      { '@context': 'https://schema.org', '@type': 'CollectionPage', name: m.title.replace(sfx, ''), description: m.desc, url: absUrl(m.path), inLanguage: 'zh-TW',
        mainEntity: { '@type': 'ItemList', itemListElement: list.map((g, i) => ({ '@type': 'ListItem', position: i + 1, name: g.title, url: absUrl(U('guide', g.slug)) })) } });
    return true;
  }
  if (r.type === 'preview' || r.type === 'preview-missing') { m.title = `預覽：${r.g?.title || '專欄'}${sfx}`; m.desc = r.g?.summary || ''; m.robots = 'noindex,nofollow'; return true; }
  if (r.type !== 'article') return false;
  const g = r.g, url = absUrl(m.path), site = absUrl(U()), img = g.og ? (/^https:/.test(g.og) ? g.og : site + g.og) : site + 'assets/og.jpg';
  m.title = g.seoTitle || `${g.title}${sfx}`; m.desc = cut(g.seoDesc || g.summary, 160); m.image = g.og; m.ogType = 'article'; m.lastmod = g.updated;
  m.extra = [['article:published_time', g.date], ['article:modified_time', g.updated], ['article:section', GCATS[g.category]], ['article:author', g.author]];
  const brands = g.brands.map(id => IDX.brand.get(id)).filter(Boolean);
  m.ld.push({ '@context': 'https://schema.org', '@type': 'Article', headline: cut(g.title, 110), description: g.summary, image: [img], datePublished: g.date, dateModified: g.updated, inLanguage: 'zh-TW',
      author: { '@type': 'Person', name: g.author, url: site, ...(SITE.social.length ? { sameAs: SITE.social.map(x => x.url) } : {}) },
      publisher: { '@type': 'Organization', name: SITE_NAME, url: site, logo: { '@type': 'ImageObject', url: site + 'assets/logo.png' } },
      mainEntityOfPage: { '@type': 'WebPage', '@id': url }, url, articleSection: GCATS[g.category],
      speakable: { '@type': 'SpeakableSpecification', cssSelector: ['h1', '.g-sum'] },
      ...(brands.length ? { mentions: brands.map(b => ({ '@type': 'Brand', name: Z(b), ...(hasPage('brand', b.id) ? { url: absUrl(U('brand', b.id)) } : {}) })) } : {}) },
    crumbs([home, ['專欄', U('guide')], [GCATS[g.category], U('guide', 'category/' + g.category)], [g.title, m.path]]));
  if (g.faq.length) m.ld.push({ '@context': 'https://schema.org', '@type': 'FAQPage', mainEntity: g.faq.map(f => ({ '@type': 'Question', name: f.q, acceptedAnswer: { '@type': 'Answer', text: gText(f.aHtml) } })) });
  if (g.ranking && brands.length) m.ld.push({ '@context': 'https://schema.org', '@type': 'ItemList', name: g.title, itemListOrder: 'https://schema.org/ItemListOrderAscending', numberOfItems: brands.length,
    itemListElement: brands.map((b, i) => ({ '@type': 'ListItem', position: i + 1, name: Z(b), ...(hasPage('brand', b.id) ? { url: absUrl(U('brand', b.id)) } : {}) })) });
  return true;
}
// 銘柄頁：台灣參考價格帶與入手難度（不提供購買連結）
function twInfo(id) {
  const x = D.extra.get(id); if (!x?.twPrice && !x?.twAvail) return '';
  return `<section class="band tw-ref"><div class="wrap"><h2>在台灣的參考資訊</h2><dl class="tw-dl">${x.twPrice ? `<div><dt>參考價格帶</dt><dd>${esc(x.twPrice)}</dd></div>` : ''}${x.twAvail ? `<div><dt>入手難度</dt><dd>${esc(x.twAvail)}</dd></div>` : ''}</dl>
    <p class="g-note">僅供參考，實際以店家為準。台灣法規不允許網路販售酒類，本站不提供購買連結。</p></div></section>`;
}

// ---------- 路由 ----------
function parsePath() {
  let p = decodeURIComponent(location.pathname);
  p = p.startsWith(BASE) ? p.slice(BASE.length) : '';
  const segs = p.split('/').filter(Boolean), [k = '', v] = segs;
  if (k === 'guide') return [k, segs.slice(1).join('/')];
  if (k === 'sake') return [k, v != null && SAKE_ID.test(v) ? v : NaN];
  return [k, v != null && /^\d+$/.test(v) ? +v : NaN];
}
function go(href, replace) { history[replace ? 'replaceState' : 'pushState'](null, '', href); route(); }
const ROUTES = ['', 'areas', 'area', 'brewery', 'brand', 'sake', 'ranking', 'awards', 'search', 'privacy', 'terms', 'advertise', 'contact', 'shops', 'lookup', 'join', 'guide', 'scan'];
// 預先產生的頁面（有 canonical、不是 noindex）：第一次載入時若瀏覽器端資料讀取失敗或不完整，
// 保留伺服器產生的內容與 meta，不改成「找不到這一頁」（避免 Google 轉譯時因資料檔失敗而判成 noindex）
const SSR_OK = !window.__SSR__ && !!document.querySelector('link[rel="canonical"]') && !/noindex/.test(document.querySelector('meta[name="robots"]')?.content || '');
let FIRST = true;
function route() {
  const first = FIRST; FIRST = false;
  if (!D.brands.length) { if (first && SSR_OK) return; app.innerHTML = pageLoader(); bindLoader(); return; }
  let [k, v] = parsePath();
  // 專欄：舊網址轉到新網址；找不到的文章顯示 404
  if (k === 'guide') { const r = guideResolve(v); if (r.redirect) { history.replaceState(null, '', r.redirect + location.hash); return route(); } if (!r.type) k = '404'; }
  if (!ROUTES.includes(k) || (['area', 'brewery', 'brand'].includes(k) && !Number.isFinite(v)) || (k === 'sake' && typeof v !== 'string')) k = '404';
  if (k === '404' && first && SSR_OK) return;
  let nav = 'home';
  if (LAST && LAST !== location.pathname) FROM = LAST; LAST = location.pathname;
  // 店家登錄頁、聯絡頁含個人資料欄位：停用 Google Analytics（離開後恢復）
  if (SITE.gaId) window['ga-disable-' + SITE.gaId] = k === 'join' || k === 'contact';
  // 目前頁面的縣／酒造／銘柄（指定投放的廣告依此挑選）
  CTX = {};
  if (k === 'sake') { const s = IDX.sake.get(v), b = s && IDX.brand.get(s.brandId), bw = b && IDX.brewery.get(b.breweryId); CTX = { brandId: s?.brandId, breweryId: bw?.id, areaId: bw?.areaId }; }
  else if (k === 'brand') { const b = IDX.brand.get(v), bw = b && IDX.brewery.get(b.breweryId); CTX = { brandId: v, breweryId: bw?.id, areaId: bw?.areaId }; }
  else if (k === 'brewery') CTX = { breweryId: v, areaId: IDX.brewery.get(v)?.areaId };
  else if (k === 'area') CTX = { areaId: v };
  clearInterval(carTimer); stopScan();
  if (k === 'areas') { app.innerHTML = pageAreas(); nav = 'areas'; bindAtlas(); }
  else if (k === 'area') { app.innerHTML = withRail(pageArea(v)); nav = 'areas'; }
  else if (k === 'brewery') app.innerHTML = withRail(pageBrewery(v));
  else if (k === 'brand') app.innerHTML = withRail(pageBrand(v));
  else if (k === 'sake') { app.innerHTML = withRail(pageSake(v)); nav = 'ranking'; }
  else if (k === 'ranking') { app.innerHTML = banner() + pageRanking(); nav = 'ranking'; bindRanking(); }
  else if (k === 'awards') { app.innerHTML = banner() + pageAwards(); nav = 'awards'; bindAwards(); }
  else if (k === 'search') { const q = new URLSearchParams(location.search).get('q') || ''; const inp = document.getElementById('q'); if (inp && inp.value !== q) inp.value = q; app.innerHTML = withRail(pageSearch(q)); }
  else if (k === 'shops') { app.innerHTML = pageShops(); nav = 'shops'; }
  else if (k === 'guide') { const r = guideResolve(v); app.innerHTML = guidePage(r); nav = 'guide'; if (r.type === 'article') ga('guide_view', { slug: r.g.slug, category: r.g.category }); }
  else if (k === 'terms') app.innerHTML = pageTerms();
  else if (k === 'lookup') { app.innerHTML = pageLookup(); bindPicker(); }
  else if (k === 'scan') { app.innerHTML = SITE.scanEnabled ? pageScan() : scanOff(); nav = 'scan'; if (SITE.scanEnabled) bindScan(); }
  else if (k === 'join') { app.innerHTML = pageJoin(); nav = 'shops'; bindJoin(); }
  else if (k === 'privacy') app.innerHTML = pagePrivacy();
  else if (k === 'advertise') app.innerHTML = pageAdvertise();
  else if (k === 'contact') { app.innerHTML = pageContact(); bindContact(); }
  else if (k === '404') app.innerHTML = notFound();
  else { app.innerHTML = pageHome(); bindCarousel(); bindScanZone(); }
  document.querySelectorAll('a[data-nav=scan]').forEach(a => { a.hidden = !SITE.scanEnabled; });
  if (typeof topClose === 'function') topClose();
  showForms();
  unlinkMissing(app);
  applyMeta(pageMeta(k === '404' ? '404' : k, v));
  const sns = document.getElementById('sns'); if (sns) sns.innerHTML = socialHtml();
  fitWarnings();
  document.body.classList.toggle('luxe', k === '');
  document.querySelectorAll('[data-nav]').forEach(a => a.toggleAttribute('aria-current', a.dataset.nav === nav && k !== 'search'));
  const af = document.getElementById('af');
  if (af) { const lis = [...document.querySelectorAll('#ledger>li')], n = document.getElementById('afn');
    af.oninput = () => { const s = af.value.trim().toLowerCase(); let c = 0; lis.forEach(li => { li.hidden = !!s && !li.dataset.s.includes(s); c += !li.hidden; }); n.textContent = s ? `${c} 間` : ''; }; }
  if (k !== 'search' && typeof window.scrollTo === 'function' && !window.__SSR__) { const h = location.hash && document.getElementById(decodeURIComponent(location.hash.slice(1))); h ? h.scrollIntoView() : window.scrollTo(0, 0); }
}
function bindRanking() {
  const tabs = document.getElementById('rtabs'), sel = document.getElementById('rsel');
  const set = key => { tabs.querySelectorAll('button').forEach(b => b.setAttribute('aria-pressed', b.dataset.k === key)); drawRanking(key); };
  tabs.onclick = e => { const b = e.target.closest('button'); if (b) { sel.value = ''; set(b.dataset.k); } };
  sel.onchange = () => sel.value ? set('a:' + sel.value) : set('all');
  set('all');
}
function bindAwards() {
  const tabs = document.getElementById('atabs'); if (!tabs) return;
  tabs.onclick = e => { const b = e.target.closest('button'); if (!b) return;
    tabs.querySelectorAll('button').forEach(x => x.setAttribute('aria-pressed', x === b));
    document.querySelectorAll('#atb tr').forEach(tr => tr.hidden = !!b.dataset.c && tr.dataset.c !== b.dataset.c); };
}
let qt;
document.getElementById('q').addEventListener('input', e => { clearTimeout(qt); qt = setTimeout(() => {
  if (!D.brands.length) return;
  const q = e.target.value.trim(), onSearch = parsePath()[0] === 'search';
  if (q) go(U('search') + '?q=' + encodeURIComponent(q), onSearch); else if (onSearch) go(U());
}, 200); });

// 頁首（手機版）：☰ 開合選單、🔍 展開搜尋框；換頁或按 Esc 會收起來
const TOP = document.querySelector('.top');
function topToggle(cls, btn, open) {
  if (!TOP || !btn) return; open = open ?? !TOP.classList.contains(cls);
  TOP.classList.toggle(cls, open); btn.setAttribute('aria-expanded', open);
  if (cls === 'menu-open') btn.setAttribute('aria-label', open ? '關閉選單' : '開啟選單');
  return open;
}
const MENU_BTN = document.querySelector('.menu-btn'), Q_BTN = document.querySelector('.q-btn');
function topClose() { topToggle('menu-open', MENU_BTN, false); if (!document.getElementById('q')?.value) topToggle('q-open', Q_BTN, false); }
MENU_BTN?.addEventListener('click', () => { if (topToggle('menu-open', MENU_BTN)) { topToggle('q-open', Q_BTN, false); ga('menu_open', {}); } });
Q_BTN?.addEventListener('click', () => { if (topToggle('q-open', Q_BTN)) { topToggle('menu-open', MENU_BTN, false); document.getElementById('q').focus(); ga('search_open', {}); } });
document.addEventListener('keydown', e => { if (e.key === 'Escape') topClose(); });
// GA：頁首每個入口的點擊（item＝ranking／areas／awards／shops／guide／scan／logo）
TOP?.addEventListener('click', e => {
  const a = e.target.closest('a'); if (!a) return;
  const item = a.dataset.nav || (a.classList.contains('logo') ? 'logo' : '');
  if (item) ga('nav_click', { item, label: a.textContent.trim().replace(/^📷/, '').trim(), from: location.pathname, layout: MENU_BTN && getComputedStyle(MENU_BTN).display !== 'none' ? 'mobile' : 'desktop' });
});

if (window.__SSR__) {
  // 建置時（scripts/build-site.mjs）由 jsdom 呼叫，預先產生每一頁的 HTML
  window.__SSR__({ load, index, route, pageMeta, brandIndexable, hasPage, REGIONS, socialHtml, U, BASE, D, IDX, site: () => SITE, abs: absUrl, pathOf, cleanGuide, GCATS });
} else {
  // 舊網址（#brand-123、#areas）自動導向新網址
  const old = location.hash.match(/^#(area|brewery|brand)-(\d+)$/) || location.hash.match(/^#(areas|ranking|awards)$/);
  if (old) history.replaceState(null, '', U(old[1], old[2]));
  // 「找離我最近的店」：瀏覽器詢問同意後才取得位置；位置只在本機計算距離
  document.addEventListener('click', e => {
    const b = e.target.closest('[data-near]'); if (!b) return;
    const scope = b.dataset.near, msg = b.nextElementSibling;
    if (HERE) { drawNear(scope); return; }
    if (!navigator.geolocation) { if (msg) msg.textContent = '這個瀏覽器不支援定位。'; return; }
    b.disabled = true; if (msg) msg.textContent = '定位中…';
    navigator.geolocation.getCurrentPosition(p => {
      HERE = { lat: p.coords.latitude, lng: p.coords.longitude }; b.disabled = false;
      if (msg) msg.textContent = '已依距離排列（位置只在你的裝置上計算）'; drawNear(scope);
    }, err => { b.disabled = false; if (msg) msg.textContent = err.code === 1 ? '未取得定位權限，維持依縣市排列。' : '定位失敗，請稍後再試。'; },
    { enableHighAccuracy: false, timeout: 10000, maximumAge: 300000 });
  });
  document.addEventListener('click', e => { const b = e.target.closest('button[data-copy]'); if (b) copyText(b.dataset.copy, b); });
  // 專欄 GA4 事件：點銘柄、點加入 LINE
  document.addEventListener('click', e => {
    const art = e.target.closest('.guide[data-slug]'); if (!art) return;
    const b = e.target.closest('a[data-gb]'), l = e.target.closest('a[data-gline]');
    if (b) ga('guide_brand_click', { slug: art.dataset.slug, brand_id: b.dataset.gb });
    if (l) ga('guide_line_click', { slug: art.dataset.slug });
  }, true);
  // 站內連結不重新載入整頁
  document.addEventListener('click', e => {
    const a = e.target.closest('a[href]');
    if (!a || e.defaultPrevented || e.button !== 0 || e.metaKey || e.ctrlKey || e.shiftKey || e.altKey || a.getAttribute('target') === '_blank' || a.hasAttribute('download')) return;
    const url = new URL(a.getAttribute('href'), location.href);
    if (url.origin !== location.origin || !url.pathname.startsWith(BASE)) return;
    if (url.hash && url.pathname === location.pathname && url.search === location.search) return; // 頁內錨點（例：專欄目錄）交給瀏覽器
    if (/^(data|assets|admin)\//.test(url.pathname.slice(BASE.length)) || /\.\w+$/.test(url.pathname)) return;
    e.preventDefault(); go(url.pathname + url.search);
  });
  window.addEventListener('popstate', route);
  load().then(ok => { if (ok) index(); route(); });
}
}
