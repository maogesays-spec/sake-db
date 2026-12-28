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
