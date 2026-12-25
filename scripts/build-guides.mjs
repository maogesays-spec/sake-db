// 專欄／指南：把後台（Sveltia CMS）寫的 data/guides/*.md 轉成網站用的資料
//
// 輸出（都在輸出資料夾）：
//   data/guides.json              已發布文章（含已轉好、已過濾的 HTML）與舊網址轉址表
//   data/guide-preview/{id}.json  每篇文章的預覽（含草稿、排程中），附「發布前檢查」
//   data/guide-redirects.json     舊網址 → 文章 id（每次部署從正式網站取回再累加，網址改幾次都轉得到）
//   data/og/{id}.jpg              1200×630 分享圖（由封面圖裁切）
//   data/uploads/*.webp           文章與封面圖片的 WebP 版本
//   guide/.htaccess               舊網址 301 轉址（只有遠振正式網站）
//
// 文章來源 data/guides/*.md 不會複製到網站上（草稿不公開於網站；但 GitHub repo 是公開的，草稿在 repo 看得到）。
import { readdir, readFile, writeFile, mkdir, rm, stat } from 'node:fs/promises';
import { join, extname } from 'node:path';
import { execFileSync } from 'node:child_process';
import { marked } from 'marked';
import createDOMPurify from 'dompurify';
import { JSDOM } from 'jsdom';
import YAML from 'yaml';
import sharp from 'sharp';

export const CATEGORIES = { guide: '指南', opinion: '毛哥觀點', episode: '集數延伸' };
const SLUG_RE = /^[a-z0-9]+(?:-[a-z0-9]+)*$/;
const RESERVED = new Set(['category', 'preview', 'page', 'feed']);
const str = v => (v == null ? '' : String(v)).trim();
const arr = v => (Array.isArray(v) ? v : []);
const ids = v => (Array.isArray(v) ? v : str(v).split(/[,，、\s]+/)).map(x => Number(String(x).trim())).filter(n => Number.isInteger(n) && n > 0);
// 後台的日期時間沒有時區時，視為台灣時間
const toDate = v => { const s = str(v); if (!s) return null; const d = new Date(/[zZ]|[+-]\d\d:?\d\d$/.test(s) || !/T|\d:\d/.test(s) ? s : s.replace(' ', 'T') + '+08:00'); return isNaN(d) ? null : d; };
const twDay = d => new Date(d.getTime() + 8 * 3600e3).toISOString().slice(0, 10);
const plain = html => str(html).replace(/<[^>]+>/g, ' ').replace(/&nbsp;/g, ' ').replace(/&amp;/g, '&').replace(/&lt;/g, '<').replace(/&gt;/g, '>').replace(/&quot;/g, '"').replace(/&#39;/g, "'").replace(/\s+/g, ' ').trim();

function frontmatter(text) {
  const m = text.replace(/^\uFEFF/, '').match(/^---\r?\n([\s\S]*?)\r?\n---\r?\n?([\s\S]*)$/);
  if (!m) return { data: {}, body: text };
  const data = YAML.parse(m[1]) || {};
  return { data, body: data.body != null ? String(data.body) : m[2] };
}

// 最後修改日：GitHub 上這個檔案最後一次 commit 的日期（部署時 checkout 完整歷史）
function gitDate(root, file) {
  try { const s = execFileSync('git', ['log', '-1', '--format=%cI', '--', file], { cwd: root, encoding: 'utf8', stdio: ['ignore', 'pipe', 'ignore'] }).trim(); return s ? new Date(s) : null; }
  catch { return null; }
}

export default async function buildGuides({ ROOT, OUT, BASE, NOW = new Date(), live = true }) {
  const warn = [];
  const dir = join(ROOT, 'data', 'guides');
  let files = [];
  try { files = (await readdir(dir)).filter(f => /\.md$/i.test(f)).sort(); } catch { }
  await rm(join(OUT, 'data', 'guides'), { recursive: true, force: true }); // 原始檔不放上網站

  // 銘柄名稱 → 編號（[[十四代]] 這類寫法用）
  const J = async f => { try { return JSON.parse(await readFile(join(OUT, 'data', f), 'utf8')); } catch { return null; } };
  const brands = arr((await J('brands.json'))?.brands);
  const rankIds = new Set(arr((await J('rankings.json'))?.overall).map(r => r.brandId));
  const byName = new Map();
  for (const b of brands) for (const n of new Set([b.zh, b.name].filter(Boolean))) { const l = byName.get(n) || []; l.push(b); byName.set(n, l); }
  const brandById = new Map(brands.map(b => [b.id, b]));
  const findBrand = (name, prefer) => {
    const l = byName.get(name) || [];
    if (l.length <= 1) return l[0] || null;
    return l.find(b => prefer.includes(b.id)) || l.find(b => rankIds.has(b.id)) || l[0];
  };

  const window = new JSDOM('').window;
  const DOMPurify = createDOMPurify(window);
  const BODY_TAGS = ['h2', 'h3', 'h4', 'p', 'br', 'hr', 'strong', 'b', 'em', 'i', 'del', 's', 'code', 'pre', 'blockquote', 'ul', 'ol', 'li', 'a', 'img', 'table', 'thead', 'tbody', 'tr', 'th', 'td', 'figure', 'figcaption', 'div', 'span', 'sup', 'sub'];
  const ATTRS = ['href', 'src', 'alt', 'title', 'colspan', 'rowspan', 'data-g-list', 'data-gb'];
  const internal = h => h.startsWith('#') || (h.startsWith('/') && !h.startsWith('//'));
  const okHref = h => /^https:\/\/[^\s"'<>]+$/.test(h) || /^mailto:[^\s"'<>]+$/.test(h) || internal(h);
  const localImg = s => (s.match(/^\/?(data\/uploads\/[^?#"'<>\\]+)$/) || [])[1] || '';
  const okImgSrc = s => /^https:\/\/[^\s"'<>]+$/.test(s) || (!!localImg(s) && !localImg(s).includes('..'));
  const webp = new Map(); // 本機圖片 → WebP 路徑
  const toWebp = async rel => {
    if (webp.has(rel)) return webp.get(rel);
    let out = '';
    if (/\.(jpe?g|png)$/i.test(rel)) {
      const src = join(ROOT, rel), dst = rel.replace(/\.(jpe?g|png)$/i, '.webp');
      try { await stat(src); await sharp(src).rotate().resize({ width: 1600, withoutEnlargement: true }).webp({ quality: 80 }).toFile(join(OUT, dst)); out = dst; }
      catch (e) { warn.push(`圖片轉 WebP 失敗：${rel}（${e.message}）`); }
    }
    webp.set(rel, out); return out;
  };
  const exists = async rel => { try { return (await stat(join(ROOT, rel))).isFile(); } catch { return false; } };
  const imgSize = async rel => { try { const m = await sharp(join(ROOT, rel)).metadata(); return m.width && m.height ? [m.width, m.height] : null; } catch { return null; } };

  marked.setOptions({ gfm: true, breaks: false });
  const items = [];
  for (const f of files) {
    const id = f.replace(/\.md$/i, '');
    if (!/^[\w-]{1,64}$/.test(id)) { warn.push(`檔名不合規則，略過：${f}`); continue; }
    let parsed;
    try { parsed = frontmatter(await readFile(join(dir, f), 'utf8')); } catch (e) { warn.push(`讀不到 ${f}：${e.message}`); continue; }
    const d = parsed.data, checks = [];
    const title = str(d.title) || '（未命名）';
    const slug = str(d.url ?? d.slug).toLowerCase();
    const category = CATEGORIES[str(d.category)] ? str(d.category) : 'guide';
    const status = str(d.status) === 'published' ? 'published' : 'draft';
    const publishAt = toDate(d.publish_at);
    const date = toDate(d.date) || gitDate(ROOT, join('data', 'guides', f)) || NOW;
    const updated = toDate(d.updated) || gitDate(ROOT, join('data', 'guides', f)) || date;
    const summary = str(d.summary).replace(/\s+/g, ' ');
    const brandIds = ids(d.brands).filter(n => brandById.has(n));
    for (const n of ids(d.brands)) if (!brandById.has(n)) checks.push(`關聯銘柄編號 ${n} 不存在`);

    if (!SLUG_RE.test(slug) || RESERVED.has(slug)) checks.push(`網址「${slug || '（空白）'}」不合規則：只能用英文小寫、數字與連字號，例 best-sake-2026`);
    if (summary.length < 80 || summary.length > 120) checks.push(`摘要 ${summary.length} 字，建議 80–120 字`);
    if (!str(d.cover)) checks.push('缺封面圖（建議 1200×630），分享時會用網站預設圖');

    // ---- 內文：短碼 → Markdown → HTML → 過濾 ----
    let md = String(parsed.body || '').replace(/\r\n/g, '\n');
    md = md.replace(/^[ \t]*\[\[\s*榜單\s*\]\][ \t]*$/gm, '\n<div data-g-list="1"></div>\n');
    md = md.replace(/\[\[([^\]\n|]{1,40})(?:\|([^\]\n]{1,40}))?\]\]/g, (all, a, label) => {
      a = a.trim();
      const b = /^\d+$/.test(a) ? brandById.get(+a) : findBrand(a, brandIds);
      if (!b) { checks.push(`找不到銘柄「${a}」（[[ ]] 連結）`); return label || a; }
      return `<a href="${BASE}brand/${b.id}/" data-gb="${b.id}">${(label || (/^\d+$/.test(a) ? (b.zh || b.name) : a)).replace(/[<>&"]/g, '')}</a>`;
    });
    let html = marked.parse(md.replace(/^#\s/gm, '## ')); // 內文不放 H1（標題已是 H1）
    html = DOMPurify.sanitize(html, { ALLOWED_TAGS: BODY_TAGS, ALLOWED_ATTR: ATTRS, ALLOW_DATA_ATTR: false });
    const doc = new JSDOM(`<body>${html}</body>`).window.document;
    // 連結：只留 https、mailto 與站內；外部連結開新分頁
    for (const a of doc.querySelectorAll('a')) {
      const h = str(a.getAttribute('href'));
      if (!okHref(h)) { a.replaceWith(...a.childNodes); continue; }
      if (h.startsWith('/') && BASE !== '/' && !h.startsWith(BASE)) a.setAttribute('href', BASE + h.slice(1));
      const m = h.match(/\/brand\/(\d+)\/?$/); if (m && internal(h)) a.setAttribute('data-gb', m[1]);
      if (/^https:/.test(h)) { a.setAttribute('target', '_blank'); a.setAttribute('rel', 'noopener'); }
    }
    // 圖片：只留本站上傳與 https；必填替代文字；延遲載入；本站圖片加 WebP
    for (const img of [...doc.querySelectorAll('img')]) {
      const s = str(img.getAttribute('src'));
      if (!okImgSrc(s)) { img.remove(); checks.push(`圖片網址不合規則，已略過：${s.slice(0, 60)}`); continue; }
      if (!str(img.getAttribute('alt'))) { checks.push(`有圖片沒有替代文字（alt）：${s.split('/').pop()}`); img.setAttribute('alt', title); }
      img.setAttribute('loading', 'lazy'); img.setAttribute('decoding', 'async');
      const rel = localImg(s);
      if (rel && !(await exists(rel))) { const par = img.parentElement; img.remove(); if (par && par.tagName === 'P' && !par.textContent.trim() && !par.children.length) par.remove(); checks.push(`圖片還沒上傳，先不顯示：${rel.split('/').pop()}（後台上傳同檔名圖片後會自動出現）`); continue; }
      if (rel) {
        img.setAttribute('src', BASE + rel);
        const sz = await imgSize(rel); if (sz) { img.setAttribute('width', sz[0]); img.setAttribute('height', sz[1]); }
        const w = await toWebp(rel);
        if (w) { const p = doc.createElement('picture'), so = doc.createElement('source'); so.setAttribute('type', 'image/webp'); so.setAttribute('srcset', BASE + w); img.replaceWith(p); p.append(so, img); }
      }
    }
    // 表格：可橫向捲動；表格中的關聯銘柄名稱自動連到銘柄頁
    const rel = new Map(brandIds.map(n => brandById.get(n)).flatMap(b => [[b.zh, b], [b.name, b]]).filter(([k]) => k));
    for (const t of [...doc.querySelectorAll('table')]) {
      for (const c of t.querySelectorAll('td,th')) {
        const b = rel.get(c.textContent.trim());
        if (b && !c.querySelector('a') && c.closest('tbody')) { const a = doc.createElement('a'); a.href = `${BASE}brand/${b.id}/`; a.setAttribute('data-gb', b.id); a.textContent = c.textContent.trim(); c.textContent = ''; c.append(a); }
      }
      const w = doc.createElement('div'); w.className = 'g-tbl'; w.setAttribute('role', 'region'); w.setAttribute('aria-label', '表格（可左右捲動）'); w.setAttribute('tabindex', '0');
      t.replaceWith(w); w.append(t);
    }
    // 目錄：H2 加上錨點
    const toc = [], used = new Set();
    for (const h of doc.querySelectorAll('h2,h3')) {
      let a = h.textContent.trim().replace(/[\s\u3000]+/g, '-').replace(/[^\p{L}\p{N}\-]/gu, '').slice(0, 40) || 's';
      while (used.has(a)) a += '-2'; used.add(a); h.id = a;
      if (h.tagName === 'H2') toc.push({ id: a, text: h.textContent.trim() });
    }
    if (!toc.length) checks.push('內文沒有小標題（## 開頭），不會產生目錄');
    html = doc.body.innerHTML;

    // ---- FAQ ----
    const faq = arr(d.faq).map(x => ({ q: str(x?.q ?? x?.question), aHtml: DOMPurify.sanitize(marked.parse(str(x?.a ?? x?.answer)), { ALLOWED_TAGS: ['p', 'br', 'strong', 'b', 'em', 'a', 'ul', 'ol', 'li'], ALLOWED_ATTR: ['href'] }) }))
      .filter(x => x.q && plain(x.aHtml)).map(x => ({ ...x, aHtml: x.aHtml.replace(/<a href="(?!https:\/\/|\/)[^"]*"/g, '<a') }));
    if (!faq.length) checks.push('沒有 FAQ（建議 3–6 題，AI 搜尋常直接引用問答）');

    // ---- 封面：WebP＋1200×630 分享圖 ----
    let cover = '', coverWebp = '', og = '', coverSize = null;
    const cs = str(d.cover);
    if (cs) {
      const crel = localImg(cs);
      if (crel && !crel.includes('..') && !(await exists(crel))) checks.push(`封面圖還沒上傳：${crel.split('/').pop()}（上傳同檔名圖片後會自動出現）`);
      else if (crel && !crel.includes('..')) {
        cover = crel; coverWebp = await toWebp(crel); coverSize = await imgSize(crel);
        try { await mkdir(join(OUT, 'data', 'og'), { recursive: true }); await sharp(join(ROOT, crel)).rotate().resize(1200, 630, { fit: 'cover', position: 'attention' }).jpeg({ quality: 82, mozjpeg: true }).toFile(join(OUT, 'data', 'og', id + '.jpg')); og = `data/og/${id}.jpg`; }
        catch (e) { checks.push(`封面圖處理失敗：${e.message}`); }
      } else if (/^https:\/\/[^\s"'<>]+$/.test(cs)) { cover = cs; og = cs; }
      else checks.push('封面圖網址不合規則');
    }

    const live_ = status === 'published' && (!publishAt || publishAt <= NOW);
    items.push({
      id, slug, title, category, summary, status: live_ ? 'published' : status === 'published' ? 'scheduled' : 'draft',
      publishAt: publishAt ? publishAt.toISOString() : '', date: twDay(publishAt && publishAt > date ? publishAt : date), updated: twDay(updated < date ? date : updated),
      author: str(d.author) || '毛哥', cover, coverAlt: str(d.cover_alt) || title, coverWebp, coverSize, og,
      html, toc, faq, brands: brandIds, related: arr(d.related).map(str).filter(Boolean), ranking: d.ranking === true,
      seoTitle: str(d.seo_title), seoDesc: str(d.seo_description), words: plain(html).length, checks,
    });
  }

  // 網址重複：先發布的保留，後面的不上線
  const pub = items.filter(g => g.status === 'published' && SLUG_RE.test(g.slug) && !RESERVED.has(g.slug)).sort((a, b) => a.date.localeCompare(b.date) || a.id.localeCompare(b.id));
  const seen = new Map();
  for (const g of pub) { if (seen.has(g.slug)) { g.checks.unshift(`網址「${g.slug}」和〈${seen.get(g.slug).title}〉重複，這篇暫不上線，請改網址`); g.dup = true; } else seen.set(g.slug, g); }
  for (const g of items.filter(g => g.status !== 'published')) if (seen.has(g.slug) && seen.get(g.slug).id !== g.id) g.checks.unshift(`網址「${g.slug}」已被〈${seen.get(g.slug).title}〉使用`);
  const published = pub.filter(g => !g.dup).sort((a, b) => b.date.localeCompare(a.date) || a.title.localeCompare(b.title));
  const idToSlug = new Map(published.map(g => [g.id, g.slug]));
  // 延伸閱讀：只留已發布的文章（後台存的是文章 id）
  for (const g of items) g.related = g.related.map(x => idToSlug.has(x) ? x : published.find(p => p.slug === x)?.id).filter(x => x && x !== g.id && idToSlug.has(x));

  // ---- 舊網址轉址：正式網站上一版的 id→網址 與累積的轉址表 ----
  const readJSON = async p => { try { return JSON.parse(await readFile(p, 'utf8')); } catch { return null; } };
  const history = {};
  if (live) {
    const prev = await readJSON(join(ROOT, 'live-guide-redirects.json'));
    for (const [k, v] of Object.entries(prev?.redirects || prev || {})) if (SLUG_RE.test(k) && typeof v === 'string') history[k] = v;
    const liveGuides = await readJSON(join(ROOT, 'live-guides.json'));
    for (const g of arr(liveGuides?.guides)) if (g && SLUG_RE.test(str(g.slug)) && str(g.id) && idToSlug.has(g.id) && idToSlug.get(g.id) !== g.slug) history[g.slug] = g.id;
  }
  for (const s of idToSlug.values()) delete history[s]; // 網址又被拿回來用：不轉址
  const redirects = Object.fromEntries(Object.entries(history).filter(([, id]) => idToSlug.has(id)).map(([old, id]) => [old, idToSlug.get(id)]));

  const pubOut = g => { const { checks, status, publishAt, dup, ...x } = g; return x; };
  await mkdir(join(OUT, 'data', 'guide-preview'), { recursive: true });
  await writeFile(join(OUT, 'data', 'guides.json'), JSON.stringify({ guides: published.map(pubOut), redirects }));
  await writeFile(join(OUT, 'data', 'guide-redirects.json'), JSON.stringify({ redirects: history }));
  for (const g of items) {
    const { dup, ...x } = g;
    // 預覽頁的「延伸閱讀」與目錄等都照正式頁產生；另附狀態與發布前檢查
    await writeFile(join(OUT, 'data', 'guide-preview', g.id + '.json'), JSON.stringify({ ...x, live: !!idToSlug.get(g.id) && idToSlug.get(g.id) === g.slug }));
  }
  if (BASE === '/' && Object.keys(redirects).length) {
    await mkdir(join(OUT, 'guide'), { recursive: true });
    await writeFile(join(OUT, 'guide', '.htaccess'), ['# 專欄舊網址 301 轉址（build-guides.mjs 自動產生）', ...Object.entries(redirects).map(([o, n]) => `RedirectMatch 301 ^/guide/${o}/?$ /guide/${n}/`), ''].join('\n'));
  }
  for (const g of items) for (const c of g.checks) warn.push(`〈${g.title}〉${c}`);
  return { items, published, redirects, warn };
}
