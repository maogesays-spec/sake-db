// 列表：全選、已選數量、送出前確認
const f = document.getElementById('list');
if (f) {
  const all = document.getElementById('all'), n = document.getElementById('n');
  const boxes = [...f.querySelectorAll('input[name="ids[]"]')];
  const unit = f.dataset.unit || '家', count = () => { n.textContent = `已選 ${boxes.filter(b => b.checked).length} ${unit}`; };
  all.addEventListener('change', () => { boxes.forEach(b => { b.checked = all.checked && !b.dataset.lock; }); count(); });
  boxes.forEach(b => b.addEventListener('change', count));
  f.addEventListener('submit', e => {
    const c = boxes.filter(b => b.checked).length, name = e.submitter ? e.submitter.textContent : '送出';
    if (!c) { e.preventDefault(); alert('請先勾選'); return; }
    if (!confirm(`確定對 ${c} ${unit}執行「${name}」？`)) e.preventDefault();
  });
  count();
}
// 複製按鈕（只有已顯示完整資料的畫面才有）
document.querySelectorAll('button[data-copy]').forEach(b => b.addEventListener('click', async () => {
  try { await navigator.clipboard.writeText(b.dataset.copy); b.textContent = '已複製'; } catch { b.textContent = '請手動選取複製'; }
}));
// 按「上一頁」回到已顯示個資的畫面時，重新載入成隱碼版
window.addEventListener('pageshow', e => { if (e.persisted && document.querySelector('[data-reveal]')) location.replace(location.href); });
// 圖片太大時先提醒，不送出
document.querySelectorAll('input[type="file"][data-max]').forEach(i => i.addEventListener('change', () => {
  const x = i.files[0], max = Number(i.dataset.max);
  if (x && x.size > max) { alert(`這張圖片 ${(x.size / 1048576).toFixed(1)} MB，上限 ${(max / 1048576).toFixed(1)} MB，請縮小後再選`); i.value = ''; }
}));
// 銘柄欄位：輸入中文或日文名稱 → 點選後自動填入編號（data-brand="one" 一支、"many" 可加多支）
document.querySelectorAll('input[data-brand]').forEach(inp => {
  const many = inp.dataset.brand === 'many';
  const box = document.createElement('div'); box.className = 'bp';
  const q = document.createElement('input'); q.type = 'search'; q.placeholder = '輸入銘柄名稱搜尋，例如 十四代、新政、七冠馬'; q.setAttribute('aria-label', '搜尋銘柄');
  const list = document.createElement('ul'); list.className = 'bp-list'; list.hidden = true;
  const now = document.createElement('p'); now.className = 'bp-now';
  box.append(q, list, now); inp.closest('label').after(box);
  const ids = () => inp.value.split(/[,，、\s]+/).map(s => s.trim()).filter(s => /^\d+$/.test(s));
  const get = async qs => { try { const r = await fetch('/manage/?p=brands&' + qs, { credentials: 'same-origin', headers: { accept: 'application/json' } }); return r.ok ? await r.json() : []; } catch { return []; } };
  const label = b => `${b.zh}${b.name && b.name !== b.zh ? `（${b.name}）` : ''}｜${b.brewery}・${b.area}`;
  const show = async () => {
    const l = ids(); now.textContent = '';
    if (!l.length) { now.textContent = many ? '目前沒有銘柄' : '還沒選銘柄'; return; }
    const found = await get('ids=' + encodeURIComponent(l.join(','))), by = new Map(found.map(b => [String(b.id), b]));
    l.forEach(id => {
      const b = by.get(id), s = document.createElement('span'); s.className = 'bp-chip' + (b ? '' : ' bad');
      s.textContent = b ? `${id} → ${label(b)}` : `${id} → 找不到這個編號`;
      if (many) { const x = document.createElement('button'); x.type = 'button'; x.textContent = '×'; x.title = '移除'; x.addEventListener('click', () => { inp.value = ids().filter(v => v !== id).join(','); show(); }); s.append(x); }
      now.append(s);
    });
  };
  const pick = b => {
    if (many) { const l = ids(); if (!l.includes(String(b.id))) l.push(String(b.id)); inp.value = l.join(','); } else inp.value = String(b.id);
    q.value = ''; list.hidden = true; list.textContent = ''; show(); q.focus();
  };
  let timer = 0, last = [];
  q.addEventListener('input', () => {
    clearTimeout(timer); const v = q.value.trim(); if (!v) { list.hidden = true; return; }
    timer = setTimeout(async () => {
      last = await get('q=' + encodeURIComponent(v)); if (q.value.trim() !== v) return;
      list.textContent = '';
      if (!last.length) { const li = document.createElement('li'); li.className = 'none'; li.textContent = '找不到，換個寫法試試（中文、日文都可以）'; list.append(li); }
      last.forEach(b => { const li = document.createElement('li'), bt = document.createElement('button'); bt.type = 'button'; bt.textContent = `${b.id}　${label(b)}`; bt.addEventListener('click', () => pick(b)); li.append(bt); list.append(li); });
      list.hidden = false;
    }, 200);
  });
  q.addEventListener('keydown', e => { if (e.key === 'Enter') { e.preventDefault(); if (last[0] && !list.hidden) pick(last[0]); } if (e.key === 'Escape') list.hidden = true; });
  inp.addEventListener('change', show);
  show();
});

// 酒款「拍照建檔」：拍正面＋背面酒標 → AI 讀出的內容填進表單（標色），毛哥檢查後再按儲存
// 照片只送去辨識；正面照會放進「酒款照片」的上傳欄，按儲存才會跟表單一起上傳
(() => {
  const form = document.querySelector('input[name="comment_on"]')?.closest('form'); if (!form) return;
  const csrf = form.querySelector('input[name="csrf"]')?.value || '';
  const F = n => form.querySelector(`[name="${n}"]`);
  const box = document.createElement('section'); box.className = 'card sr';
  box.innerHTML = `<h2>📸 拍照建檔</h2><p>拍酒瓶正面和背面的酒標，AI 會讀出酒款名、規格和條碼，自動填進下面的表單。<b>標成黃色的欄位是 AI 填的</b>，請對照酒瓶檢查，改過就會恢復一般顏色。AI 只讀酒標上的字，不會猜。</p>
    <div class="sr-in"><label>正面酒標（必拍）<input type="file" accept="image/*" capture="environment" data-sr="front"></label><label>背面酒標（建議拍，規格和條碼多半在背面）<input type="file" accept="image/*" capture="environment" data-sr="back"></label>
    <label>辨識模型<select data-sr="model"><option value="claude-haiku-5-5">Haiku（預設，一次約 NT$0.03）</option><option value="claude-sonnet-5-6">Sonnet（比較準，一次約 NT$0.4）</option></select></label></div>
    <p><button type="button" class="ok" data-sr="go">讀取酒標</button> <span class="sr-msg" role="status"></span></p><div class="sr-out"></div>`;
  form.before(box);
  const $ = k => box.querySelector(`[data-sr="${k}"]`), msg = box.querySelector('.sr-msg'), out = box.querySelector('.sr-out');
  let read = null, front = null;
  // 縮成長邊 1600 像素的 JPEG（省流量與費用，字還讀得清楚）
  // createImageBitmap 不需要 blob: 圖片網址，後台的安全設定（CSP）不用放寬
  const shrink = async file => { let im; try { im = await createImageBitmap(file); } catch { throw new Error('x'); }
    const k = Math.min(1, 1600 / Math.max(im.width, im.height)), c = document.createElement('canvas'); c.width = Math.round(im.width * k); c.height = Math.round(im.height * k);
    c.getContext('2d').drawImage(im, 0, 0, c.width, c.height); im.close?.();
    return new Promise((ok, no) => c.toBlob(b => b ? ok(b) : no(new Error('x')), 'image/jpeg', 0.85)); };
  const mark = (el, v) => { if (!el || v === '' || v == null) return false; el.value = String(v); if (el.value !== String(v)) return false; el.classList.add('ai');
    el.addEventListener('input', () => el.classList.remove('ai'), { once: true }); el.addEventListener('change', () => el.classList.remove('ai'), { once: true }); return true; };
  const post = async fd => { fd.append('csrf', csrf); fd.append('model', $('model').value);
    const r = await fetch('/manage/?p=sake_read', { method: 'POST', body: fd, credentials: 'same-origin', headers: { accept: 'application/json' } });
    let j = {}; try { j = await r.json(); } catch {} if (!r.ok) throw new Error(j.error || '暫時失敗，請再試一次。'); return j; };
  const summary = async () => {
    const sm = F('summary'); if (!sm || !F('brand_id').value) return;
    const fd = new FormData(); fd.append('do', 'summary'); fd.append('brand_id', F('brand_id').value);
    ['name', 'grade', 'polish', 'abv', 'rice'].forEach(n => fd.append(n, F(n)?.value || '')); fd.append('smv', read?.smv || ''); fd.append('acidity', read?.acidity || '');
    msg.textContent = '正在寫簡易描述…';
    try { const j = await post(fd); if (j.summary) { mark(sm, j.summary); msg.textContent = '完成，請檢查黃色欄位。'; } else msg.textContent = j.note || '簡易描述先留白。'; }
    catch (e) { msg.textContent = '簡易描述沒寫成：' + e.message; }
  };
  const setBrand = id => { const b = F('brand_id'); b.value = String(id); b.classList.add('ai'); b.dispatchEvent(new Event('change')); summary(); };
  $('go').addEventListener('click', async () => {
    const f = $('front').files[0], bk = $('back').files[0]; if (!f) { msg.textContent = '請先拍正面酒標。'; return; }
    $('go').disabled = true; msg.textContent = '讀取中，大約 10～20 秒…'; out.textContent = '';
    try {
      const fd = new FormData(); front = await shrink(f); fd.append('do', 'read'); fd.append('front', front, 'front.jpg'); if (bk) fd.append('back', await shrink(bk), 'back.jpg');
      const j = await post(fd); read = j.read; const m = j.matches || [];
      if (read.kind === 'other') { msg.textContent = ''; out.innerHTML = '<p class="msg bad"></p>'; out.firstChild.textContent = `AI 看起來不是日本的酒（讀到：${read.name || read.brand || '看不清楚'}），沒有填表單。`; return; }
      const filled = [mark(F('name'), read.name), mark(F('grade'), read.grade), mark(F('polish'), read.polish), mark(F('abv'), read.abv), mark(F('ml'), read.ml), mark(F('rice'), read.rice), mark(F('jan'), read.jan)].filter(Boolean).length;
      // 照片：把縮好的正面照放進「酒款照片」上傳欄（按儲存才上傳）
      const img = form.querySelector('input[name="image_file"]'); let photo = false;
      if (img && !F('image').value) { try { const dt = new DataTransfer(); dt.items.add(new File([front], 'sake.jpg', { type: 'image/jpeg' })); img.files = dt.files; photo = true; } catch {} }
      const kinds = { sake: '日本酒', craft_sake: 'Craft Sake', liqueur: '梅酒・利口酒', shochu: '燒酎・泡盛' };
      const conf = { high: '讀得很清楚', medium: '部分是猜的，請仔細核對', low: '大多看不清楚，請仔細核對' }[read.confidence];
      const rows = [['酒造', [read.brewery, read.prefecture].filter(Boolean).join('・')], ['銘柄', read.brand], ['種類', kinds[read.kind]], ['特定名稱（酒標原文）', read.gradeRaw], ['日本酒度', read.smv], ['酸度', read.acidity]].filter(r => r[1]);
      out.innerHTML = `<p class="msg"></p><dl class="sr-dl"></dl><div class="sr-b"></div>`;
      out.querySelector('.msg').textContent = `已填入 ${filled} 個欄位（${conf}）。請先確認酒造與銘柄，再看其他欄位。${photo ? '正面照已放進「酒款照片」，按儲存才會上傳。' : ''}${read.janNote ? ' ' + read.janNote : ''}`;
      if (read.typeOnly) { const w = document.createElement('p'); w.className = 'msg bad'; w.textContent = `酒款名只讀到類型（${read.name}），全日本很多酒款都這樣寫。請對照酒標補上系列名或商品名（例「Seven 純米吟醸」），不要只存類型。`; out.prepend(w); }
      out.querySelector('.sr-dl').innerHTML = rows.map(() => '<dt></dt><dd></dd>').join(''); rows.forEach(([k, v], i) => { out.querySelectorAll('dt')[i].textContent = k; out.querySelectorAll('dd')[i].textContent = v; });
      const bb = out.querySelector('.sr-b');
      if (!m.length) { bb.innerHTML = '<p class="msg bad"></p>'; bb.firstChild.textContent = `杉玉錄找不到「${read.brand || read.brewery || '這個銘柄'}」。請用下面「所屬銘柄」的搜尋自己選；若杉玉錄沒有這個銘柄，就還不能建這支酒款。`; }
      else {
        const auto = m[0].byBrand && (m.length === 1 || m[0].score - m[1].score >= 20);
        bb.innerHTML = `<p>${auto ? '已自動選好銘柄，不對的話點其他選項：' : '請點選對應的銘柄：'}</p>`;
        m.forEach(x => { const bt = document.createElement('button'); bt.type = 'button'; bt.textContent = `${x.id}　${x.zh}${x.ja !== x.zh ? '（' + x.ja + '）' : ''}｜${x.brewery}・${x.area}`; bt.addEventListener('click', () => setBrand(x.id)); bb.append(bt, ' '); });
        if (auto) setBrand(m[0].id); else msg.textContent = '請選銘柄，選好後會自動寫簡易描述。';
      }
      if (!m.length || !(m[0].byBrand && (m.length === 1 || m[0].score - m[1].score >= 20))) msg.textContent = msg.textContent || '完成，請檢查黃色欄位。';
    } catch (e) { msg.textContent = e.message === 'x' ? '照片打不開，請換一張。' : e.message; }
    finally { $('go').disabled = false; }
  });
})();
// 新增酒款「選銘柄」：輸入文字即時篩選
document.querySelectorAll('input[data-filter]').forEach(inp => inp.addEventListener('input', () => {
  const q = inp.value.trim().toLowerCase();
  document.querySelectorAll(inp.dataset.filter).forEach(a => { a.hidden = q !== '' && !a.textContent.toLowerCase().includes(q); });
}));
// 酒款批次：勾酒款、勾銘柄（半選）、全選目前展開的／全部符合篩選的，送出前確認
(() => {
  const f = document.getElementById('bulk'); if (!f) return;
  const bar = f.querySelector('.bulk-bar'), nEl = document.getElementById('bk-n'), all = document.getElementById('bk-all'), match = document.getElementById('bk-match');
  const sakes = [...document.querySelectorAll('input.bk-s')], brands = [...document.querySelectorAll('input.bk-b')];
  const kids = b => [...b.closest('details').querySelectorAll('input.bk-s')];
  const visible = () => sakes.filter(s => { for (let d = s.closest('details'); d; d = d.parentElement.closest('details')) if (!d.open) return false; return true; });
  const sync = () => {
    brands.forEach(b => { const k = kids(b), c = k.filter(x => x.checked).length; b.checked = c > 0 && c === k.length; b.indeterminate = c > 0 && c < k.length; });
    const c = sakes.filter(s => s.checked).length, v = visible();
    nEl.textContent = c; bar.hidden = !c;
    all.checked = v.length > 0 && v.every(s => s.checked); all.indeterminate = !all.checked && v.some(s => s.checked);
    match.hidden = !(match.dataset.f && c < sakes.length && v.length < sakes.length && (all.checked || !v.length));
  };
  sakes.forEach(s => s.addEventListener('change', sync));
  brands.forEach(b => {
    b.addEventListener('click', e => e.stopPropagation()); // 勾選不要順便展開／收合
    b.addEventListener('change', () => { kids(b).forEach(s => { s.checked = b.checked; }); sync(); });
  });
  all.addEventListener('change', () => { (all.checked ? visible() : sakes).forEach(s => { s.checked = all.checked; }); sync(); });
  match.addEventListener('click', () => { sakes.forEach(s => { s.checked = true; }); sync(); });
  document.getElementById('bk-clear').addEventListener('click', () => { sakes.forEach(s => { s.checked = false; }); sync(); });
  document.querySelectorAll('details').forEach(d => d.addEventListener('toggle', sync));
  f.addEventListener('submit', e => {
    const ids = sakes.filter(s => s.checked).map(s => s.dataset.id), b = e.submitter;
    if (!ids.length) { e.preventDefault(); alert('請先勾選酒款'); return; }
    if (b && b.dataset.act && !confirm(`確定${b.dataset.act} ${ids.length} 支酒款？`)) { e.preventDefault(); return; }
    f.elements.ids.value = ids.join(',');
  });
  sync();
})();
// 需要再確認一次的按鈕（批次上架確認、整批還原）
document.querySelectorAll('button[data-confirm]').forEach(b => b.addEventListener('click', e => { if (!confirm(b.dataset.confirm)) e.preventDefault(); }));

// 全選（data-checkall＝要勾的 name）；批次按鈕確認框寫明筆數（data-confirm-n＝勾選框 name，data-msg 的 {n} 換成筆數、{a} 換成選的操作）
document.querySelectorAll('[data-checkall]').forEach(c => c.addEventListener('change', () => document.querySelectorAll('input[type=checkbox][name="' + c.dataset.checkall + '"]').forEach(x => { x.checked = c.checked; })));
document.querySelectorAll('button[data-confirm-n]').forEach(b => b.addEventListener('click', e => {
  const n = document.querySelectorAll('input[type=checkbox][name="' + b.dataset.confirmN + '"]:checked').length;
  if (!n) { alert('請先勾選要處理的列'); e.preventDefault(); return; }
  const s = b.form && b.form.querySelector('select[name=act]'), a = s ? s.options[s.selectedIndex].text : '';
  if (!confirm((b.dataset.msg || '確定處理 {n} 筆？').replace('{n}', n).replace('{a}', a))) e.preventDefault();
}));
