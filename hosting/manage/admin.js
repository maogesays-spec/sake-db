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
