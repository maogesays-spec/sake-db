// 列表：全選、已選數量、送出前確認
const f = document.getElementById('list');
if (f) {
  const all = document.getElementById('all'), n = document.getElementById('n');
  const boxes = [...f.querySelectorAll('input[name="ids[]"]')];
  const count = () => { n.textContent = `已選 ${boxes.filter(b => b.checked).length} 家`; };
  all.addEventListener('change', () => { boxes.forEach(b => { b.checked = all.checked && !b.dataset.lock; }); count(); });
  boxes.forEach(b => b.addEventListener('change', count));
  f.addEventListener('submit', e => {
    const c = boxes.filter(b => b.checked).length, name = e.submitter ? e.submitter.textContent : '送出';
    if (!c) { e.preventDefault(); alert('請先勾選店家'); return; }
    if (!confirm(`確定對 ${c} 家執行「${name}」？`)) e.preventDefault();
  });
  count();
}
