// 酒款匯入防呆（2027-01-02 下午規格）：兩段式匯入、重複跳過、疑似重複、匯入待處理、批次紀錄、全庫重複檢查
import { randomBytes } from 'node:crypto';
import { sql, setup, pass, config, t, Browser, URL0, code, settle, secretOf, serve, finish } from './lib.mjs';

config(`  'data_key' => '${randomBytes(32).toString('hex')}',`);
sql("INSERT INTO areas VALUES (18, 0, '福井県', '福井縣'), (28, 1, '兵庫県', '兵庫縣'), (5, 2, '秋田県', '秋田縣')");
// 正式站上的寫法：Sakenowa 日文名是新字體，中文名是舊字體
sql("INSERT INTO breweries (id, seq, area_id, name, zh) VALUES (371, 0, 18, '黒龍酒造', '黑龍酒造'), (576, 1, 28, '沢の鶴', '澤之鶴'), (68, 2, 5, '飛良泉本舗', '飛良泉本鋪'), (78, 3, 5, '福禄寿酒造', '福祿壽酒造')");
sql("INSERT INTO brands (id, seq, brewery_id, name, zh) VALUES (1001, 0, 371, '黒龍', '黑龍'), (1002, 1, 371, '九頭龍', '九頭龍'), (1003, 2, 576, '沢の鶴', '澤之鶴'), (1004, 3, 68, '飛良泉', '飛良泉'), (1005, 4, 78, '一白水成', '一白水成')");
const csv = rows => rows.map(r => r.map(v => /[",\n]/.test(v) ? `"${v.replace(/"/g, '""')}"` : v).join(',')).join('\n') + '\n';
const H = ['資料來源', '地區_縣', '酒造', '酒造_日文', '銘柄', '銘柄_日文', '酒款名', '容量_ml', 'JAN碼', '精米步合'];
const B = [['福井縣', '黒龍酒造', '黒龍'], ['福井縣', '黒龍酒造', '九頭龍'], ['兵庫縣', '沢の鶴', '沢の鶴'], ['秋田縣', '飛良泉本舗', '飛良泉'], ['秋田縣', '福禄寿酒造', '一白水成']];
const jan = n => { const d = String(n).padStart(12, '0'); let x = 0; for (let i = 0; i < 12; i++) x += +d[i] * (i % 2 ? 3 : 1); return d + (10 - x % 10) % 10; }; // 檢查碼正確的 JAN
const big = Array.from({ length: 1000 }, (_, i) => { const [p, w, b] = B[i % 5]; return ['小豆掃描', p, w, w, b, b, `${b} テスト ${i}`, i % 3 ? '720' : '1800', jan(490000000000 + i), '']; });
const cookie = a => [...a.jar].map(x => x.join('=')).join('; ');
async function preview(a, text, name = 'list.csv') {
  const fd = new FormData(); fd.append('csrf', a.csrf()); fd.append('csv', new Blob([text], { type: 'text/csv' }), name);
  const r = await fetch(URL0 + '/manage/?p=sakeimport', { method: 'POST', body: fd, headers: { cookie: cookie(a) } }); a.html = await r.text(); a.batch = r.url.match(/preview=(\d+)/)?.[1]; return a;
}
const confirm = a => a.go('/manage/?p=sakeimport', { do: 'imp_confirm', id: a.batch });
const counts = a => (a.html.match(/<p class="tr-sum">.*?<\/p>/) || [''])[0].replace(/<[^>]+>/g, ' ').replace(/\s+/g, ' ').trim();
const pend = w => sql(`SELECT id FROM import_pending WHERE status = 'pending' AND ${w} ORDER BY id`).split('\n').filter(Boolean);
async function act(a, ids, act, target = '', note = '') { const f = new URLSearchParams({ csrf: a.csrf(), act, target, note }); ids.forEach(i => f.append('ids[]', i)); const r = await fetch(URL0 + '/manage/?p=pending', { method: 'POST', body: f, headers: { cookie: cookie(a) } }); a.html = await r.text(); return a; }
const msg = a => (a.html.match(/class="msg[^"]*">[^<]*/) || [''])[0];
const tot = () => sql("SELECT CONCAT_WS('|', (SELECT COUNT(*) FROM sakes), (SELECT COUNT(*) FROM brands), (SELECT COUNT(*) FROM breweries))");

const srv = await serve();
try {
  const a = new Browser(); await a.go('/manage/'); await a.go('/manage/', { do: 'setup', code: setup, u: 'tester', pw: pass, pw2: pass }); await a.go('/manage/', { do: 'login', u: 'tester', pw: pass });
  const key = secretOf(a); await settle(); await a.go('/manage/', { do: 'otp_bind', code: code(key) });

  // 千支：新字體酒造名直接對上 Sakenowa 的日文名
  await a.go('/manage/?p=sakeimport'); const t0 = tot();
  await preview(a, csv([H, ...big]), '千支試跑_1000支.csv');
  t('預覽不寫入', tot() === t0 && a.has('新增 <b>1000</b>') && a.has('重複跳過 <b>0</b>'), counts(a));
  let t1 = Date.now(); await confirm(a);
  t('確認：寫入 1000 支、銘柄酒造不變', a.has('實際寫入 <b>1000</b>') && tot() === '1000|5|4', counts(a) + ' ' + tot());
  t('新字體的 18 支掛在 brewery/371', sql("SELECT COUNT(*) FROM sakes s JOIN brands b ON b.id = s.brand_id WHERE b.brewery_id = 371") === '400');
  t('每支記下匯入批次', sql("SELECT COUNT(DISTINCT batch) FROM sakes") === '1' && sql('SELECT MAX(batch) FROM sakes') === '#' + a.batch + ' 千支試跑_1000支.csv', sql('SELECT MAX(batch) FROM sakes'));
  // 驗收 2-1：同一份再匯一次
  await preview(a, csv([H, ...big]), '千支試跑_1000支.csv');
  t('驗收 2-1：重匯千支 → 新增 0、重複跳過 1000', a.has('新增 <b>0</b>') && a.has('重複跳過 <b>1000</b>') && a.has('進待處理（含疑似重複）<b>0</b>'), counts(a));
  await confirm(a); t('總數不變', tot() === '1000|5|4' && a.has('實際寫入 <b>0</b>'));
  console.log('  （千支比對＋確認約 ' + Math.round((Date.now() - t1) / 100) / 10 + ' 秒）');

  // 驗收 2-2～2-4
  const s0 = sql(`SELECT CONCAT_WS('|', id, name, ml, jan) FROM sakes WHERE jan = '${jan(490000000015)}'`).split('|'); // 黒龍 テスト 15，1800ml
  await preview(a, csv([H,
    ['DOT', '福井縣', '黑龍酒造株式會社', '黑龍酒造株式會社', '黑龍', '黑龍', s0[1], '1800', '', ''], // 2-2：舊字體＋公司型態，同一支
    ['DOT', '福井県', '黒龍酒造', '黒龍酒造', '黒龍', '黒龍', s0[1], '720', '', ''], // 2-3：容量不同
    ['DOT', '福井県', '黒龍酒造', '黒龍酒造', '黒龍', '黒龍', s0[1] + '改', '1800', s0[3], ''], // 2-4：同 JAN、名稱改一個字
    ['DOT', '福井県', '黒龍酒造', '黒龍酒造', '黒龍', '黒龍', s0[1], '1800', jan(499999999999), ''], // 複合鍵相同、JAN 不同
    ['DOT', '福井県', '黒龍酒造', '黒龍酒造', '黒龍', '黒龍', s0[1], '', '', ''], // 容量一邊空白
    ['DOT', '福井県', 'ＫＯＫＵＲＹＵ　酒造', 'ＫＯＫＵＲＹＵ　酒造', '黒竜', '黒竜', '字形差異的酒', '720', '', ''], // 名稱疑似同筆
    ['DOT', '秋田県', '新しい酒造', '新しい酒造', '新銘柄', '新銘柄', '新酒造の酒', '720', '', ''], // 缺對應酒造
    ['DOT', '福井県', '黒龍酒造', '黒龍酒造', '石田屋', '石田屋', '石田屋 純米大吟醸', '720', '', ''], // 缺對應銘柄
    ['DOT', '福井県', '黒龍酒造', '黒龍酒造', '黒龍', '黒龍', '精米亂填', '720', '', '很多'], // 欄位格式錯誤
  ]), '下午測試.csv');
  const rep = a.html;
  t('預覽的報告逐列說明', rep.includes('同酒造＋銘柄＋酒款名＋容量') && rep.includes('JAN 衝突') && rep.includes('複合鍵相同但 JAN 不同') && rep.includes('鍵值部分一致') && rep.includes('缺對應酒造') && rep.includes('缺對應銘柄') && rep.includes('精米步合「很多」看不懂'), rep.slice(-3000));
  t('預覽計數', a.has('新增 <b>1</b>') && a.has('重複跳過 <b>1</b>') && a.has('疑似重複 <b>3</b>') && a.has('進待處理（含疑似重複）<b>7</b>'), counts(a));
  await confirm(a);
  t('驗收 2-2：舊字體＋株式會社 → 判為重複、沒有新建酒造', tot() === '1001|5|4' && sql("SELECT COUNT(*) FROM sakes WHERE name = '" + s0[1] + "'") === '2', tot());
  t('驗收 2-3：同名 720ml → 新增一支', sql(`SELECT ml FROM sakes WHERE name = '${s0[1]}' AND id <> '${s0[0]}'`) === '720');
  t('驗收 2-4：同 JAN 名稱改一字 → 疑似重複進待處理', sql("SELECT CONCAT_WS('|', reason, line) FROM import_pending WHERE raw_json LIKE '%改%'") === 'dup|4' && sql(`SELECT COUNT(*) FROM sakes WHERE jan = '${s0[3]}'`) === '1');
  t('不覆蓋既有資料', sql(`SELECT CONCAT_WS('|', name, ml, jan) FROM sakes WHERE id = '${s0[0]}'`) === s0.slice(1).join('|'));
  t('批次紀錄', sql(`SELECT CONCAT_WS('|', file, username, status, n_rows, n_new, n_dup, n_sus, n_pend, n_written) FROM import_batches WHERE id = ${a.batch}`) === `下午測試.csv|tester|done|9|1|1|3|7|1`);
  const B3 = a.batch;

  // 匯入待處理
  await a.go('/manage/?p=pending');
  t('待處理：未處理總數、原因、檔名與列號', a.has('未處理（7）') && a.has('#' + B3 + ' 下午測試.csv 第 7 列') && ['疑似重複', '名稱疑似同筆', '缺對應酒造', '缺對應銘柄', '欄位缺失或格式錯誤'].every(x => a.has(x)), a.html);
  await a.go('/manage/?p=pending&reason=nobrew'); t('依原因篩選', a.has('新酒造の酒') && !a.has('字形差異的酒'));
  await a.go(`/manage/?p=pending&batch=${B3}`); t('依批次篩選', a.has('字形差異的酒'));
  await a.go('/manage/?p=pending');
  // 驗收 3-1：字形差異 → 一鍵改掛 brewery/371 的黑龍
  const pn = pend("reason = 'name'"); t('字形差異進「名稱疑似同筆」', pn.length === 1 && a.has('改掛到：黑龍酒造／黑龍'), a.html);
  await act(a, pn, 'attach', 'b1001');
  t('驗收 3-1：改掛既有 → 掛在 brewery/371、沒建新酒造', sql("SELECT b.brewery_id FROM sakes s JOIN brands b ON b.id = s.brand_id WHERE s.name = '字形差異的酒'") === '371' && tot().endsWith('|5|4'), msg(a) + tot());
  // 驗收 3-2：缺對應酒造 → 確認新增
  await act(a, pend("reason = 'nobrew'"), 'create');
  t('驗收 3-2：確認新增 → 酒造、銘柄、酒款都是杉玉錄編號', sql("SELECT CONCAT_WS('|', s.id, b.id, IFNULL(b.sakenowa_id, 'NULL'), w.id, IFNULL(w.sakenowa_id, 'NULL'), w.area_id) FROM sakes s JOIN brands b ON b.id = s.brand_id JOIN breweries w ON w.id = b.brewery_id WHERE s.name = '新酒造の酒'") === '900001-001|900001|NULL|900001|NULL|5', msg(a));
  // 缺對應銘柄 → 確認新增（酒造沿用 371）
  await act(a, pend("reason = 'nobrand'"), 'create');
  t('缺銘柄：確認新增 → 新銘柄掛在既有酒造 371', sql("SELECT CONCAT_WS('|', b.id, b.brewery_id) FROM sakes s JOIN brands b ON b.id = s.brand_id WHERE s.name LIKE '石田屋%'") === '900002|371', msg(a));
  // 驗收 3-3：編輯後新增
  const pb = pend("reason = 'bad'")[0];
  await a.go('/manage/?p=pending&edit=' + pb); t('編輯頁帶原本的值', a.has('value="很多"'), a.html);
  const f = {}; for (const m of a.html.matchAll(/name="(f_\w+)" value="([^"]*)"/g)) f[m[1]] = m[2].replace(/&amp;/g, '&');
  await a.go('/manage/?p=pending', { ...f, do: 'pend_edit', id: pb, f_polish: '45', f_name: '精米改好了' });
  t('驗收 3-3：編輯後新增', sql("SELECT polish FROM sakes WHERE name = '精米改好了'") === '45', msg(a));
  await a.go('/manage/?p=pending&view=done'); t('紀錄留下修改前後', a.has('精米步合：很多 → 45') && a.has('酒款名：精米亂填 → 精米改好了'), a.html);
  // 驗收 3-4：略過
  const psk = pend(`raw_json LIKE '%${jan(499999999999)}%'`);
  await act(a, psk, 'skip', '', '酒造確認 JAN 印錯'); await a.go('/manage/?p=pending');
  t('驗收 3-4：略過 → 從清單移除、紀錄保留原因', !a.has(jan(499999999999)) && sql(`SELECT CONCAT_WS('|', status, action, note, done_by) FROM import_pending WHERE id = ${psk[0]}`) === 'skipped|skip|酒造確認 JAN 印錯|tester');
  // 疑似重複：改掛既有＝確認是站上同一支（不新增）；確認新增＝不同支
  const pj = pend("raw_json LIKE '%改%'"); await act(a, pj, 'attach', s0[0]);
  t('疑似重複確認是同一支：不新增', sql(`SELECT COUNT(*) FROM sakes WHERE name = '${s0[1]}改'`) === '0' && sql(`SELECT target FROM import_pending WHERE id = ${pj[0]}`) === s0[0], msg(a));
  const pe = pend("reason = 'dup'"); await act(a, pe, 'create');
  t('疑似重複確認是不同支：新增', sql(`SELECT COUNT(*) FROM sakes WHERE name = '${s0[1]}' AND (ml IS NULL OR ml = 0)`) === '1' && pend('1').length === 0, msg(a) + sql(`SELECT name, ml FROM sakes WHERE name = '${s0[1]}'`));
  t('每個動作都寫進操作紀錄', sql("SELECT COUNT(*) FROM audit_log WHERE action LIKE '匯入待處理：%'") === '7', sql("SELECT action FROM audit_log WHERE action LIKE '匯入待處理%'"));

  // 驗收 3-5：批次改掛
  const kr = Array.from({ length: 18 }, (_, i) => ['DOT', '福井県', 'ＫＯＫＵＲＹＵ　酒造', 'ＫＯＫＵＲＹＵ　酒造', '黒竜', '黒竜', '批次改掛 ' + i, '720', '', '']);
  kr.push(['DOT', '福井県', 'ＫＯＫＵＲＹＵ　酒造', 'ＫＯＫＵＲＹＵ　酒造', '九頭竜', '九頭竜', '別的', '720', '', '']);
  await preview(a, csv([H, ...kr]), '十八支.csv');
  t('字形差異的寫法改掛過一次，下次直接對上', a.has('新增 <b>18</b>') && a.has('進待處理（含疑似重複）<b>1</b>'), counts(a));
  await a.go('/manage/?p=sakeimport', { do: 'imp_cancel', id: a.batch }); t('取消預覽：沒有寫入', !sql("SELECT COUNT(*) FROM sakes WHERE name LIKE '批次改掛%'").match(/[1-9]/) && sql(`SELECT status FROM import_batches WHERE id = ${a.batch}`) === 'cancel');
  sql('DELETE FROM id_alias');
  await preview(a, csv([H, ...kr]), '十八支.csv'); await confirm(a);
  await a.go('/manage/?p=pending'); const n0 = pend('1').length;
  t('18 支都進「名稱疑似同筆」', n0 === 19 && a.has('未處理（19）'), n0);
  await act(a, pend("raw_json LIKE '%批次改掛%'"), 'attach', '1001'); await a.go('/manage/?p=pending');
  t('驗收 3-5：勾選 18 筆一次改掛，計數正確減少', a.has('未處理（1）') && sql("SELECT COUNT(*) FROM sakes s JOIN brands b ON b.id = s.brand_id WHERE s.name LIKE '批次改掛%' AND b.brewery_id = 371") === '18' && tot().endsWith('|7|5'), msg(a) + tot());
  t('批次處理有勾選框與確認框（顯示筆數）', a.has('data-checkall="ids[]"') && a.has('data-confirm-n="ids[]"') && a.has('name="ids[]"'));
  await a.go('/manage/?p=imports'); t('批次紀錄頁列出每一批', a.has('千支試跑_1000支.csv') && a.has('下午測試.csv') && a.has('已取消'), a.html);
  const r = await fetch(URL0 + `/manage/?p=imports&id=${B3}&csv=1`, { headers: { cookie: cookie(a) } }); const rt = await r.text();
  t('批次報告匯出 CSV', /text\/csv/.test(r.headers.get('content-type')) && rt.includes('列號,結果,待處理原因,內容,說明,寫入／對到') && rt.includes('重複跳過') && rt.includes('疑似重複'), rt.slice(0, 400));

  // 驗收 2-5：全庫重複檢查
  await a.go('/manage/?p=dupscan&run=1'); t('驗收 2-5：乾淨的資料庫明確顯示 0 組', a.has('0 組疑似重複'), counts(a));
  sql(`INSERT INTO sakes (id, seq, brand_id, name, ml, jan, notes, status, summary) VALUES ('001001-900', 5000, 1001, '${s0[1]}', 1800, '', '', 'pending', '補進來的描述'), ('001002-900', 5001, 1002, '別的名字', 720, '${jan(490000000001)}', '', 'pending', '')`);
  sql("INSERT INTO breweries (id, seq, area_id, name, zh, sakenowa_id, source) VALUES (900100, 50, 18, '黑龍酒造株式會社', '黑龍酒造', NULL, 'scan')");
  await a.go('/manage/?p=dupscan&run=1');
  t('列出同 JAN、同複合鍵、字形差異的酒造', a.has('疑似重複群組 <b>3</b>') && a.has(`同 JAN（${jan(490000000001)}）`) && a.has('同酒造＋銘柄＋酒款名＋容量') && a.has('同縣、酒造名正規化後相同'), counts(a));
  const form = (kind, ids) => ({ kind, ids });
  await a.go('/manage/?p=dupscan', { ...form('sake', ['001001-900', s0[0]].sort().join(',')), do: 'dup_merge', keep: s0[0] });
  t('合併酒款：保留一支、空白欄位補上', sql(`SELECT COUNT(*) FROM sakes WHERE id = '001001-900'`) === '0' && sql(`SELECT summary FROM sakes WHERE id = '${s0[0]}'`) === '補進來的描述', msg(a));
  await a.go('/manage/?p=dupscan', { ...form('brewery', '371,900100'), do: 'dup_merge', keep: '900100' });
  t('Sakenowa 的酒造不能併進自建的', a.has('不能併進別筆') && sql('SELECT merged_into IS NULL FROM breweries WHERE id = 371') === '1', msg(a));
  await a.go('/manage/?p=dupscan', { ...form('brewery', '371,900100'), do: 'dup_merge', keep: '371' });
  t('自建酒造併進 Sakenowa 的', sql("SELECT CONCAT_WS('|', source, merged_into, IFNULL(seq, 'NULL')) FROM breweries WHERE id = 900100") === 'merged|371|NULL', msg(a));
  const ids = sql(`SELECT GROUP_CONCAT(id ORDER BY id) FROM sakes WHERE jan = '${jan(490000000001)}'`);
  await a.go('/manage/?p=dupscan', { ...form('sake', ids), do: 'dup_ignore' });
  await a.go('/manage/?p=dupscan&run=1'); t('標記為不同後不再列出', a.has('0 組疑似重複'), counts(a));
  t('全庫檢查的操作有紀錄', sql("SELECT COUNT(*) FROM audit_log WHERE action LIKE '全庫重複檢查：%'") === '3');

  // 上午版「疑似同筆」暫停的列搬進匯入待處理
  sql("INSERT INTO id_pending (src, gkey, batch, line, area_id, brewery, brand, brand_zh, brewery_zh, cands, wcands, row_json, status) VALUES ('scan', 'g', '舊批次.csv', 3, 18, 'X', 'Y', 'Y', 'X', '', '', '{\"brand\":\"Y\",\"name\":\"舊的暫停\"}', 'pending')");
  await a.go('/manage/?p=pending'); t('上午版暫停的列搬過來', a.has('舊的暫停') && sql("SELECT status FROM id_pending WHERE gkey = 'g'") === 'moved', a.html);
  t('沒登入不能進', !(await (await fetch(URL0 + '/manage/?p=pending')).text()).includes('未處理'));
  t('沒有 PHP 警告', !/PHP (Warning|Notice|Fatal|Deprecated)|Uncaught/.test(srv.log()), srv.log().split('\n').filter(l => /PHP/.test(l)).slice(0, 5).join('\n'));
} finally { srv.stop(); }
finish();
