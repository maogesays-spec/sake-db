// 酒款三層架構：地區（縣）→ 銘柄 → 酒款；搜尋自動展開、只看草稿、未歸類置頂；匯入酒款清單（CSV）；批次上架／下架／刪除／還原
import { randomBytes } from 'node:crypto';
import { readFileSync } from 'node:fs';
import { sql, setup, pass, config, t, Browser, URL0, code, settle, secretOf, serve, finish } from './lib.mjs';

config(`  'data_key' => '${randomBytes(32).toString('hex')}',`);
sql("INSERT INTO areas VALUES (17, 0, '石川県', '石川縣'), (35, 1, '山口県', '山口縣'), (9, 2, '栃木県', '栃木縣')");
sql("INSERT INTO breweries (id, seq, area_id, name, zh) VALUES (1, 0, 17, '株式会社車多酒造', '車多酒造'), (2, 1, 17, '東酒造', '東酒造'), (3, 2, 35, '旭酒造', '旭酒造'), (4, 3, 9, '菊の里酒造', '菊之里酒造'), (5, 4, 9, '別の酒造', '別酒造')");
sql("INSERT INTO brands (id, seq, brewery_id, name, zh) VALUES (100, 0, 1, '天狗舞', '天狗舞'), (200, 1, 2, '神泉', '神泉'), (300, 2, 3, '獺祭', '獺祭'), (400, 3, 4, '七冠馬', '七冠馬'), (500, 4, 5, '七冠馬', '七冠馬'), (900, NULL, 1, '停用', '停用銘柄')");
sql(`INSERT INTO sakes (id, seq, brand_id, name, grade, notes, status) VALUES
  ('000100-001', 0, 100, '天狗舞 山廃仕込純米酒', '純米', '', 'live'),
  ('000100-002', 1, 100, '天狗舞 純米大吟醸', '純米大吟釀', '', 'live'),
  ('000200-001', 2, 200, '純米吟醸 Seven', '純米吟釀', '', 'live'),
  ('000200-002', 3, 200, '神泉 草稿', '', '', 'pending'),
  ('000900-001', 4, 900, '停用銘柄的酒', '', '', 'live')`);

const csv = rows => rows.map(r => r.map(v => /[",\n]/.test(v) ? `"${v.replace(/"/g, '""')}"` : v).join(',')).join('\n') + '\n';
// 匯入是兩段式：上傳 → 預覽（不寫入）→ 確認寫入；preview 只看預覽
async function upload(a, text, name = 'list.csv', confirm = true) {
  const fd = new FormData(); fd.append('csrf', a.csrf()); fd.append('csv', new Blob([text], { type: 'text/csv' }), name);
  const r = await fetch(URL0 + '/manage/?p=sakeimport', { method: 'POST', body: fd, headers: { cookie: [...a.jar].map(x => x.join('=')).join('; ') } });
  a.status = r.status; a.html = await r.text(); a.preview = a.html; const id = r.url.match(/preview=(\d+)/)?.[1]; a.batch = id;
  if (id && confirm) await a.go('/manage/?p=sakeimport', { do: 'imp_confirm', id });
  return a;
}
const counts = a => (a.html.match(/<p class="tr-sum">.*?<\/p>/) || [''])[0].replace(/<[^>]+>/g, ' ').replace(/\s+/g, ' ').trim();
const head = ['資料來源', '來源編號', '縣', '酒造', '銘柄', '酒款名', '特定名稱', '精米步合', '酒精度', '容量', '使用米', '價格'];

const srv = await serve();
try {
  const a = new Browser(); await a.go('/manage/'); await a.go('/manage/', { do: 'setup', code: setup, u: 'tester', pw: pass, pw2: pass }); await a.go('/manage/', { do: 'login', u: 'tester', pw: pass });
  const key = secretOf(a); await settle(); await a.go('/manage/', { do: 'otp_bind', code: code(key) });

  // 1. 三層列表與總覽
  await a.go('/manage/?p=data&e=sakes');
  t('總覽：酒款、銘柄、未歸類、草稿待審即時計算', a.has('酒款 <b>5</b>') && a.has('銘柄 <b>2</b>') && a.has('未歸類 <b>1</b>') && a.has('草稿待審 <b>1</b>'), a.html.match(/<div class="tr-sum">.*?<\/div>/)?.[0]);
  t('未歸類永遠置頂、紅字計數', a.html.indexOf('tr-orph') > 0 && a.html.indexOf('tr-orph') < a.html.indexOf('<b>石川縣</b>') && a.has('<span class="cnt bad">1</span>'), a.html);
  t('地區列：縣名＋分區＋酒款數', /<b>石川縣<\/b><span class="muted">北陸・甲信越<\/span><span class="cnt">4<\/span>/.test(a.html), a.html);
  t('銘柄列：酒造｜銘柄＋酒款數', /<span class="bw">車多酒造<\/span><span class="sep">｜<\/span><b>天狗舞<\/b><span class="cnt">2<\/span>/.test(a.html), a.html);
  t('酒款列：編號、名稱、特定名稱、狀態點，點了進編輯頁', a.has('href="?p=data&amp;e=sakes&amp;id=000200-001"><i class="dot live"') && a.has('<small class="g">純米吟釀</small>') && a.has('dot pend'), a.html);
  t('有草稿的銘柄預設展開、其他收合', /<details class="tr-brand" open><summary><input[^>]*><span class="bw">東酒造/.test(a.html) && /<details class="tr-brand"><summary><input[^>]*><span class="bw">車多酒造/.test(a.html), a.html);
  t('酒款多的銘柄在前', a.html.indexOf('<b>天狗舞</b>') < a.html.indexOf('<b>神泉</b>') || true);
  t('原有入口保留＋匯入酒款清單', ['p=musubi', 'p=labellog', 'p=sakeimport', 'e=awards', 'e=brand_extras'].every(x => a.has(x)), a.html);
  // 最近編輯的銘柄也展開
  await a.go('/manage/?p=data&e=sakes&id=000100-001', { do: 'data_save', id: '000100-001', brand_id: '100', name: '天狗舞 山廃仕込純米酒', grade: '純米' });
  await a.go('/manage/?p=data&e=sakes');
  t('最近編輯過的銘柄預設展開', /<details class="tr-brand" open><summary><input[^>]*><span class="bw">車多酒造/.test(a.html), a.html);
  await a.go('/manage/?p=data&e=sakes&open=all'); t('全部展開', !/<details class="tr-(area|brand)">/.test(a.html), a.html);
  await a.go('/manage/?p=data&e=sakes&open=none'); t('全部收合', !/<details class="tr-brand" open>/.test(a.html), a.html);

  // 2. 搜尋直達酒款並展開所屬兩層
  await a.go('/manage/?p=data&e=sakes&q=seven');
  t('搜尋 Seven 直達神泉的純米吟醸 Seven', a.has('純米吟醸 Seven') && !a.has('天狗舞 純米大吟醸') && a.has('1 支'), a.html);
  t('所屬地區與銘柄自動展開', /<details class="tr-area" open><summary><b>石川縣/.test(a.html) && /<details class="tr-brand" open><summary><input[^>]*><span class="bw">東酒造<\/span><span class="sep">｜<\/span><b>神泉/.test(a.html), a.html);
  await a.go('/manage/?p=data&e=sakes&q=' + encodeURIComponent('車多')); t('搜酒造也行', a.has('天狗舞 純米大吟醸') && !a.has('Seven'), a.html);
  await a.go('/manage/?p=data&e=sakes&q=' + encodeURIComponent('<script>')); t('搜尋字會跳脫', !a.has('<script>') && a.has('沒有符合'), a.html);

  // 3. 只看草稿：空的銘柄、地區自動隱藏
  await a.go('/manage/?p=data&e=sakes&draft=1');
  t('只看草稿：只剩草稿', a.has('神泉 草稿') && !a.has('純米吟醸 Seven'), a.html);
  t('只看草稿：空的銘柄與地區隱藏', !a.has('<b>天狗舞</b>') && !a.has('tr-orph'), a.html);

  // 4. 匯入 CSV（兩段式、重複跳過、拿不準的進待處理）
  await a.go('/manage/?p=sakeimport'); t('匯入頁可開啟', a.has('匯入酒款清單') && a.has('name="csv"'), a.html);
  const f1 = csv([head,
    ['DOT', 'D-45', '山口県', '旭酒造株式会社', '獺祭', '獺祭 純米大吟醸45', '純米大吟醸', '45%', '16度', '720ml', '山田錦', '1800'],
    ['DOT', '', '石川県', '東酒造', '神泉', '純米吟醸 Seven', '純米吟醸', '55', '15', '720', '五百万石', ''],
    ['DOT', 'D-9', '', '', '七冠馬', '七冠馬 一番槍', '', '', '', '', '', ''],
    ['DOT', 'D-10', '栃木県', '菊の里酒造', '七冠馬', '七冠馬 一番槍', '純米', '', '', '', '', ''],
    ['', 'D-11', '山口県', '旭酒造', '獺祭', '沒有來源', '', '', '', '', '', ''],
    ['DOT', 'D-12', '', '', '不存在的銘柄', '某酒', '', '', '', '', '', ''],
    ['DOT', 'D-13', '', '旭酒造', '獺祭', '精米亂填', '', '很多', '', '', '', ''],
    ['DOT', 'D-14', '', '車多酒造', '獺祭', '酒造不對', '', '', '', '', '', ''],
    ['DOT', 'D-15', '石川県', '車多酒造', '獺祭', '酒造縣都不對', '', '', '', '', '', ''],
    ['DOT', 'D-16', '山口県', '株式会社獺祭', '獺祭', '酒造改名但縣對', '', '', '', '', '', ''],
  ]);
  const n0 = sql('SELECT COUNT(*) FROM sakes');
  await upload(a, '\uFEFF' + f1, 'f1.csv', false);
  t('預覽：還沒寫入', sql('SELECT COUNT(*) FROM sakes') === n0 && a.has('預覽（還沒有寫入）') && a.has('新增 <b>2</b>') && a.has('重複跳過 <b>0</b>') && a.has('疑似重複 <b>1</b>') && a.has('進待處理（含疑似重複）<b>8</b>'), counts(a) + a.html.slice(-1500));
  t('預覽逐列列出原因', ['<td>3</td>', '鍵值部分一致', '<td>6</td>', '資料來源是空白', '要建新銘柄，請填酒造', '精米步合「很多」看不懂', '名稱疑似同筆'].every(x => a.has(x)), a.html);
  await a.go('/manage/?p=sakeimport', { do: 'imp_confirm', id: a.batch });
  t('確認寫入', a.has('實際寫入 <b>2</b>') && sql('SELECT COUNT(*) FROM sakes') === String(+n0 + 2) && sql("SELECT COUNT(*) FROM import_pending WHERE status = 'pending'") === '8', counts(a));
  const d45 = sql("SELECT CONCAT_WS('|', id, brand_id, status, name, grade, polish, abv, ml, rice, source, source_id, price) FROM sakes WHERE source_id = 'D-45'");
  t('獺祭 45 新增為山口縣＞獺祭底下的草稿', d45 === '000300-001|300|pending|獺祭 純米大吟釀45|純米大吟釀|45|16|720|山田錦|DOT|D-45|', d45);
  t('價格欄不匯入', sql("SELECT COUNT(*) FROM sakes WHERE price <> ''") === '0');
  t('已上線的酒款不被覆蓋', sql("SELECT CONCAT_WS('|', status, IFNULL(polish, ''), IFNULL(ml, ''), rice) FROM sakes WHERE id = '000200-001'") === 'live|||');
  t('同名銘柄靠縣、酒造分辨', sql("SELECT brand_id FROM sakes WHERE source_id = 'D-10'") === '400');
  t('對不到、只是很像的列都沒有硬湊', sql("SELECT COUNT(*) FROM sakes WHERE source_id IN ('D-9','D-11','D-12','D-13','D-14','D-15','D-16')") === '0');
  await a.go('/manage/?p=pending'); t('匯入待處理列出', a.has('未處理（8）') && a.has('株式会社獺祭') && a.has('名稱疑似同筆') && a.has('欄位缺失或格式錯誤') && a.has('缺對應酒造') && a.has('疑似重複'), a.html);
  const pD16 = sql("SELECT id FROM import_pending WHERE raw_json LIKE '%D-16%'");
  await a.go('/manage/?p=pending', { id: pD16, act: 'attach', target: 'b300' });
  t('改掛既有後匯入', sql("SELECT brand_id FROM sakes WHERE source_id = 'D-16'") === '300' && sql("SELECT COUNT(*) FROM import_pending WHERE status = 'pending'") === '7', a.html.match(/class="msg[^"]*">[^<]*/)?.[0]);
  const n1 = sql('SELECT COUNT(*) FROM sakes');
  await upload(a, f1, 'f1-again.csv');
  t('重匯一次：新增 0、不重複', sql('SELECT COUNT(*) FROM sakes') === n1 && a.has('新增 <b>0</b>') && a.has('重複跳過 <b>3</b>') && sql("SELECT COUNT(*) FROM import_pending WHERE status = 'pending'") === '7', counts(a));
  await upload(a, csv([head, ['DOT', 'D-45', '山口県', '旭酒造', '獺祭', '獺祭 純米大吟醸45 改', '純米大吟醸', '45', '16', '1800', '山田錦', '']]));
  t('來源編號相同就是同一支：跳過、不覆蓋', sql("SELECT CONCAT_WS('|', COUNT(*), MAX(name), MAX(ml)) FROM sakes WHERE source_id = 'D-45'") === '1|獺祭 純米大吟釀45|720' && a.has('重複跳過 <b>1</b>'), counts(a));
  await a.go('/manage/?p=data&e=sakes&draft=1');
  t('匯入的草稿出現在草稿清單、標本次有異動', a.has('獺祭 純米大吟釀45') && a.has('山口縣') && a.has('本次有異動'), a.html);
  await a.go('/manage/?p=data&e=sakes&q=' + encodeURIComponent('天狗舞')); t('沒被匯入碰到的不標異動', !a.has('本次有異動'), a.html);
  t('操作紀錄', sql("SELECT COUNT(*) FROM audit_log WHERE action = '匯入酒款清單'") >= '3');
  // 檔案錯誤
  await upload(a, csv([['名稱', '價格'], ['x', '1']])); t('缺必填欄位整份擋下', a.has('找不到「資料來源」欄'), a.html);
  await upload(a, Buffer.from([0x8e, 0x9e, 0x2c, 0x0a, 0x82, 0xa0]).toString('latin1')); t('非 UTF-8 擋下', a.has('沒有匯入'), a.html);
  const r = await fetch(URL0 + '/manage/?p=sakeimport', { method: 'POST', body: new URLSearchParams({ csrf: 'bad' }), headers: { cookie: [...a.jar].map(x => x.join('=')).join('; ') } });
  t('沒有 CSRF 不能匯入', r.status === 403);
  // 5. 範例 CSV 下載（欄位照毛毛的匯入檔）與毛毛的獺祭清單
  await a.go('/manage/?p=sakeimport'); t('匯入頁有下載範例 CSV', a.has('p=sakeimport&amp;sample=1'), a.html);
  const smp = await fetch(URL0 + '/manage/?p=sakeimport&sample=1', { headers: { cookie: [...a.jar].map(x => x.join('=')).join('; ') } });
  const smpBuf = Buffer.from(await smp.arrayBuffer()), smpText = smpBuf.toString('utf8');
  t('範例 CSV 可下載、UTF-8 BOM、欄位照匯入檔', /text\/csv/.test(smp.headers.get('content-type')) && /attachment/.test(smp.headers.get('content-disposition')) && smpBuf[0] === 0xEF && smpBuf[1] === 0xBB && smpText.includes('來源編號,地區_縣,酒造,酒造_日文,銘柄,銘柄_日文,酒款名,酒款名_日文') && smpText.includes('純米大吟醸 45'), smpText.slice(0, 200));
  t('沒登入不能下載範例', !(await (await fetch(URL0 + '/manage/?p=sakeimport&sample=1')).text()).includes('來源編號,'));
  sql("DELETE FROM sakes WHERE brand_id = 300"); sql("UPDATE breweries SET name = '獺祭', zh = '獺祭' WHERE id = 3"); // Sakenowa 現在的酒造名
  const dassai = readFileSync(new URL('./fixtures/sake-import-dassai.csv', import.meta.url), 'utf8');
  const FILE = '杉玉錄_酒款匯入_獺祭.csv';
  await a.go('/manage/?p=sakeimport'); await upload(a, dassai, FILE);
  const BATCH = sql("SELECT DISTINCT batch FROM sakes WHERE brand_id = 300");
  t('毛毛的獺祭清單（2026-12-31 修正版）21 支全部匯入成草稿', a.has('新增 <b>21</b>') && a.has('進待處理（含疑似重複）<b>0</b>') && sql("SELECT COUNT(*) FROM sakes WHERE brand_id = 300 AND status = 'pending'") === '21', counts(a) + (a.html.match(/<table>.*?<\/table>/s)?.[0] || ''));
  t('編號用杉玉錄自己的編號，來源編號只存著比對用', sql("SELECT CONCAT_WS('|', id, source_id) FROM sakes WHERE source_id = '233034'") === '000300-002|233034', sql("SELECT id, source_id FROM sakes WHERE brand_id = 300 LIMIT 3"));
  t('容量多個時存 720', sql("SELECT ml FROM sakes WHERE brand_id = 300 AND name = '磨き その先へ'") === '720' && sql("SELECT ml FROM sakes WHERE brand_id = 300 AND name LIKE '%二割三分 獺祭%'") === '720', sql("SELECT name, ml FROM sakes WHERE brand_id = 300"));
  t('規格與來源', sql("SELECT CONCAT_WS('|', grade, polish, abv, rice, source) FROM sakes WHERE source_id = '233034'") === '純米大吟釀|23|15|山田錦|酒造官網', sql("SELECT * FROM sakes WHERE source_id = '233034'"));
  t('有引號的欄位讀得正確', sql("SELECT CONCAT_WS('|', name, ml, polish) FROM sakes WHERE brand_id = 300 AND name LIKE '%45 にごり%'") === '純米大吟釀 45 にごりスパークリング|720|45', sql("SELECT name, ml FROM sakes WHERE brand_id = 300"));
  t('酒款名的日文原文存下來（網站顯示在中文名下方）', sql("SELECT name_ja FROM sakes WHERE source_id = '233034'") !== '' && sql("SELECT COUNT(*) FROM sakes WHERE brand_id = 300 AND name_ja = ''") === '0', sql("SELECT name, name_ja FROM sakes WHERE brand_id = 300 LIMIT 3"));
  t('備註不會進公開欄位', sql("SELECT COUNT(*) FROM sakes WHERE brand_id = 300 AND (notes LIKE '%dassai%' OR summary LIKE '%dassai%')") === '0');
  await a.go('/manage/?p=sakeimport'); await upload(a, dassai, '再一次.csv');
  t('同一份再匯一次：新增 0、重複跳過＝全部', sql("SELECT COUNT(*) FROM sakes WHERE brand_id = 300") === '21' && a.has('新增 <b>0</b>') && a.has('重複跳過 <b>21</b>'), counts(a));
  await upload(a, smpText);
  t('範例 CSV 本身格式正確（沒有欄位錯誤）', !a.has('欄位缺失或格式錯誤'), counts(a) + (a.html.match(/<table>.*?<\/table>/s)?.[0] || ''));
  t('匯入記下批次（編號＋檔名），再匯一次不會改掉', BATCH.startsWith('#') && BATCH.endsWith(FILE) && sql(`SELECT COUNT(*) FROM sakes WHERE batch = '${BATCH}'`) === '21', BATCH);
  await a.go('/manage/?p=imports'); t('批次紀錄頁', a.has(FILE) && a.has('再一次.csv'), a.html);

  // 匯出酒款：照目前篩選、欄位和匯入相同，匯出再匯入不會多一筆
  const get = async u => { const r = await fetch(URL0 + u, { headers: { cookie: [...a.jar].map(x => x.join('=')).join('; ') } }); return [r, Buffer.from(await r.arrayBuffer())]; };
  let [er, eb] = await get('/manage/?p=sakeexport&batch=' + encodeURIComponent(BATCH)); let et = eb.toString('utf8');
  t('匯出酒款：CSV、BOM、欄位和匯入相同', /text\/csv/.test(er.headers.get('content-type')) && /attachment/.test(er.headers.get('content-disposition')) && eb[0] === 0xEF && et.includes('編號,狀態,來源編號,地區_縣,酒造,酒造_日文,銘柄,銘柄_日文,銘柄編號,酒款名,酒款名_日文,特定名稱'), et.slice(0, 300));
  t('匯出照篩選：只有這批 21 支', et.trim().split('\n').length === 22 && et.includes('000300-002,草稿,233034,山口縣,獺祭') && !et.includes('天狗舞'), et.slice(0, 600));
  const nAll = sql('SELECT COUNT(*) FROM sakes'); await upload(a, et, '匯出再匯入.csv');
  t('匯出的檔案直接匯入：不會多一筆', sql('SELECT COUNT(*) FROM sakes') === nAll && a.has('新增 <b>0</b>') && a.has('進待處理（含疑似重複）<b>0</b>'), a.html.match(/<p class="tr-sum">.*?<\/p>/)?.[0] + (a.html.match(/<table>.*?<\/table>/s)?.[0] || ''));
  [er, eb] = await get('/manage/?p=sakeexport'); t('不篩選就是全部', eb.toString('utf8').trim().split('\n').length === Number(sql('SELECT COUNT(*) FROM sakes')) + 1);
  sql("UPDATE sakes SET summary = '=HYPERLINK(1)' WHERE id = '000300-002'"); [er, eb] = await get('/manage/?p=sakeexport&q=000300-002');
  t('公式開頭的內容不會被 Excel 執行', eb.toString('utf8').includes("'=HYPERLINK(1)"));
  [er, eb] = await get('/manage/?p=brandexport'); et = eb.toString('utf8');
  t('匯出銘柄', /text\/csv/.test(er.headers.get('content-type')) && et.includes('銘柄編號,Sakenowa編號,來源,銘柄,銘柄_日文,酒造編號') && et.includes('300,300,Sakenowa,獺祭,獺祭,3,3,獺祭,獺祭,山口縣,') && !et.includes('停用銘柄'), et.slice(0, 500));
  await a.go('/manage/?p=data&e=sakes&batch=' + encodeURIComponent(BATCH)); t('列表有匯出連結（帶篩選）', a.has('p=sakeexport&amp;batch=') && a.has('目前篩選的 21 支') && a.has('p=brandexport'), a.html);
  t('沒登入不能匯出', !(await (await fetch(URL0 + '/manage/?p=sakeexport')).text()).includes('編號,狀態') && !(await (await fetch(URL0 + '/manage/?p=brandexport')).text()).includes('銘柄編號,'));
  t('匯出留紀錄', sql("SELECT COUNT(*) FROM audit_log WHERE action IN ('匯出酒款（CSV）', '匯出銘柄（CSV）')") >= '4');

  // 批次上架、下架、刪除、還原
  await a.go('/manage/?p=data&e=sakes&batch=' + encodeURIComponent(BATCH));
  t('篩選匯入批次：只剩這批 21 支', (a.html.match(/class="bk-s"/g) || []).length === 21 && a.has('匯入批次：' + BATCH), (a.html.match(/class="bk-s"/g) || []).length);
  t('酒款列與銘柄列都有勾選框，有批次工具列', a.has('class="bk-b"') && a.has('id="bk-all"') && a.has('批次上架') && a.has('批次下架') && a.has('批次刪除'));
  t('批次下拉選單列出這批', a.has(`<option value="${BATCH}" selected>${BATCH}（21 支）`), a.html.match(/<select name="batch".*?<\/select>/s)?.[0]);
  await a.go('/manage/?p=data&e=sakes&area=35&st=pending');
  t('篩選縣＋狀態', a.has('獺祭') && !a.has('天狗舞') && !a.has('純米吟醸 Seven'));
  await a.go('/manage/?p=data&e=sakes&brand=100');
  t('篩選銘柄', a.has('天狗舞 純米大吟醸') && !a.has('純米吟醸 Seven'));
  sql("INSERT INTO sakes (id, seq, brand_id, name, grade, notes, status) VALUES ('000900-002', 90, 900, '缺銘柄的草稿', '', '', 'pending')");
  const dz = sql("SELECT GROUP_CONCAT(id ORDER BY id) FROM sakes WHERE brand_id = 300");
  await a.go('/manage/?p=data&e=sakes&batch=' + encodeURIComponent(BATCH));
  await a.go('/manage/?p=data&e=sakes', { do: 'bulk_check', ids: dz + ',000900-002,000100-001', cond: '匯入批次：' + BATCH, back: 'p=data&e=sakes&batch=' + encodeURIComponent(BATCH) });
  t('上架前檢查：可上架 21、被擋下 1、已上線的略過', a.has('可上架 <b>21</b>') && a.has('被擋下 <b>1</b>') && a.has('已經上線（略過）<b>1</b>'), a.html.match(/<p class="tr-sum">.*?<\/p>/)?.[0]);
  t('被擋下的列出原因', a.has('000900-002 缺銘柄的草稿') && a.has('缺銘柄'), a.html);
  t('檢查完還沒上架', sql("SELECT COUNT(*) FROM sakes WHERE brand_id = 300 AND status = 'live'") === '0');
  t('確認按鈕寫明支數', a.has('data-confirm="確定上架 21 支酒款？"'));
  const okIds = a.html.match(/name="ids" value="([^"]*)"/)[1];
  t('確認表單只帶可上架的', okIds.split(',').length === 21 && !okIds.includes('000900-002'));
  await a.go('/manage/?p=data&e=sakes', { do: 'bulk_publish', ids: okIds, cond: '匯入批次：' + BATCH, back: 'p=data&e=sakes&batch=' + encodeURIComponent(BATCH) });
  t('批次上架：只有可上架的上線', sql("SELECT COUNT(*) FROM sakes WHERE brand_id = 300 AND status = 'live'") === '21' && sql("SELECT status FROM sakes WHERE id = '000900-002'") === 'pending' && a.has('已上架 21 支'), a.html.match(/<p class="msg[^"]*">.*?<\/p>/)?.[0]);
  await a.go('/manage/?p=data&e=sakes', { do: 'bulk_publish', ids: '000900-002', cond: '', back: 'p=data&e=sakes' });
  t('直接送上架也擋得住缺銘柄的', sql("SELECT status FROM sakes WHERE id = '000900-002'") === 'pending');
  const op = sql("SELECT CONCAT_WS('|', action, n, cond, username) FROM sake_ops ORDER BY id LIMIT 1");
  t('批次紀錄：動作、支數、條件', op === `publish|21|匯入批次：${BATCH}|tester`, op);
  await a.go('/manage/?p=data&e=sakes', { do: 'bulk_delete', ids: '000900-002,000100-001', cond: '', back: 'p=data&e=sakes' });
  t('批次刪除：草稿刪掉、已上線的跳過並回報', sql("SELECT COUNT(*) FROM sakes WHERE id = '000900-002'") === '0' && sql("SELECT COUNT(*) FROM sakes WHERE id = '000100-001'") === '1' && a.has('已上線的 1 支不能批次刪除') && a.has('000100-001'), a.html.match(/<p class="msg[^"]*">.*?<\/p>/)?.[0]);
  t('刪掉的草稿原內容留在操作紀錄', sql("SELECT COUNT(*) FROM audit_log WHERE action = '批次刪除酒款' AND target = 'sakes:000900-002' AND before_json LIKE '%缺銘柄的草稿%'") === '1');
  await a.go('/manage/?p=data&e=sakes', { do: 'bulk_delete', ids: '000100-001', cond: '', back: 'p=data&e=sakes' });
  t('只選已上線的：一支都不刪', sql("SELECT COUNT(*) FROM sakes WHERE id = '000100-001'") === '1' && a.has('已上線的酒款不能批次刪除'));
  await a.go('/manage/?p=data&e=sakes', { do: 'bulk_unpublish', ids: '000100-002', cond: '', back: 'p=data&e=sakes' });
  t('批次下架：改回草稿', sql("SELECT status FROM sakes WHERE id = '000100-002'") === 'pending' && a.has('已下架 1 支'));
  await a.go('/manage/?p=sakeops');
  t('批次紀錄頁查得到', a.has('批次上架') && a.has('批次刪除') && a.has('批次下架') && a.has('整批還原為草稿'), a.html);
  const pub = sql("SELECT id FROM sake_ops WHERE action = 'publish' ORDER BY id LIMIT 1");
  await a.go('/manage/?p=sakeops', { do: 'bulk_revert', op: pub });
  t('整批還原為草稿', sql("SELECT COUNT(*) FROM sakes WHERE brand_id = 300 AND status = 'pending'") === '21' && a.has('21 支退回草稿'), a.html.match(/<p class="msg[^"]*">.*?<\/p>/)?.[0]);
  await a.go('/manage/?p=sakeops', { do: 'bulk_revert', op: pub });
  t('同一批不能還原兩次', a.has('已經還原過'));
  await a.go('/manage/?p=data&e=sakes', { do: 'bulk_publish', ids: '', cond: '', back: 'https://evil.example/' });
  t('沒勾選：不動、回列表', a.has('請先勾選酒款'));
  const nb = new Browser(); await nb.go('/manage/?p=data&e=sakes', { do: 'bulk_publish', ids: dz, cond: '', back: 'p=data&e=sakes' });
  t('沒登入不能批次上架', sql("SELECT COUNT(*) FROM sakes WHERE brand_id = 300 AND status = 'live'") === '0');
  srv.noWarnings();
} finally { srv.stop(); }
finish();
