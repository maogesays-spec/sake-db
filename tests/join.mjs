// 店家免費刊登測試：申請、加密、隱碼、重複提醒、建立店家、未通過、保存期限、不公開手機加密
import { createServer } from 'node:http';
import { randomBytes } from 'node:crypto';
import { URL0, sql, rnd, setup, pass, config, t, Browser, code, wrong, settle, secretOf, fresh, serve, finish } from './lib.mjs';

let action = 'join'; const goog = createServer((q, r) => { q.resume(); q.on('end', () => r.end(JSON.stringify({ success: true, score: 0.9, action, hostname: '127.0.0.1' }))); });
await new Promise(r => goog.listen(0, '127.0.0.1', r));
config(`  'data_key' => '${randomBytes(32).toString('hex')}',\n  'recaptcha_site_key' => '${rnd() + rnd()}',\n  'recaptcha_secret' => '${rnd() + rnd()}',\n  'recaptcha_test_url' => 'http://127.0.0.1:${goog.address().port}/',\n`);
const P = { form: 'join', shop: '測試酒舖', type: '清酒吧', city: '臺北市', address: '台北市大安區測試路1號', phone: '02-2345-6789', url: 'https://shop.example.com/', intro: '專賣純米酒', note: '週一公休', others: '某某酒', brands: [101, 999999], name: '陳大文', tel: '0987-654-321', email: 'chenboss@example.com', line: 'chenline77', owner: true, agree: true, source: '/brand/101/', token: 'tok' };
const send = async (x = {}) => { sql('DROP TABLE IF EXISTS form_rate'); const r = await fetch(URL0 + '/form/', { method: 'POST', headers: { origin: URL0, 'content-type': 'application/json' }, body: JSON.stringify({ ...P, ...x }) }); const s = await r.text(); let j = {}; try { j = JSON.parse(s); } catch { } return { status: r.status, text: s, ...j }; };
const count = (tb, w = '1=1') => sql(`SELECT COUNT(*) FROM ${tb} WHERE ${w}`), last = () => sql('SELECT MAX(id) FROM messages');
sql("INSERT INTO areas VALUES (1, 0, 'a', 'a'); INSERT INTO breweries (id, seq, area_id, name, zh) VALUES (1, 0, 1, 'b', '測試酒造'); INSERT INTO brands (id, seq, brewery_id, name, zh) VALUES (101, 0, 1, 'c', '測試銘柄'), (102, 1, 1, 'd', '第二銘柄'); INSERT INTO rankings (ym, area_id, seq, rank_no, score, brand_id) VALUES ('202612', -1, 0, 1, 1, 101); INSERT INTO ranking_areas (ym, area_id, seq) VALUES ('202612', 1, 0)");
// 現有店家：一家公開市話、一家不公開手機（還沒加密）、一家公開手機
sql("INSERT INTO shops (seq, review_status, enabled, name, type, city, address, address_key, phone, phone_public, reviewed_by) VALUES (0, 'approved', 1, '老店', '酒舖', '臺北市', '臺北市信義區甲路1號', '台北市信義區甲路1號', '02-1111-2222', 1, 'x'), (1, 'approved', 1, '手機店', '酒舖', '臺中市', '臺中市西區乙路1號', '台中市西區乙路1號', '0911-222-333', 0, 'x'), (2, 'approved', 1, '公開手機店', '酒舖', '臺中市', '臺中市北區丙路1號', '台中市北區丙路1號', '0922-333-444', 1, 'x'); INSERT INTO shop_suggestions (shop_id, field, current_value, proposed_value, reason) VALUES (2, 'phone', '0911-222-333', '0911-222-999', '不同')");

const srv = await serve();
try {
  // 1. 申請
  for (const [n, x] of [['沒店名', { shop: '' }], ['類型不在清單', { type: '酒舖' }], ['縣市不在清單', { city: '東京' }], ['電話亂填', { phone: '<script>' }], ['網址不是 https', { url: 'javascript:alert(1)' }], ['沒選酒也沒寫', { brands: [], others: '' }], ['沒有聯絡人', { name: '' }], ['沒有聯絡方式', { tel: '', email: '', line: '' }], ['Email 格式錯', { email: 'x' }], ['沒勾同意', { agree: false }], ['沒勾負責人', { owner: 'yes' }], ['簡介太長', { intro: '酒'.repeat(101) }]]) { const r = await send(x); t(n + '會提醒', r.status === 422 && !!r.error, r.text); }
  action = 'contact'; t('別的表單的驗證不收', (await send()).status === 400); action = 'join';
  const other = await send({ brands: ['101', { a: 1 }, -5], others: '' }); t('奇怪的銘柄編號不算', other.status === 422, other.text);
  let r = await send(); t('申請成功', r.text === '{"ok":true}', r.text); const id = last();
  t('存成店家刊登、未讀', sql('SELECT kind, status, topic FROM messages') === 'shop\tnew\tjoin'); t('沒有自動建立店家', count('shops') === '3');
  const raw = sql('SELECT * FROM messages'); t('資料庫沒有原文', !['測試酒舖', '陳大文', '654', 'chenboss', 'chenline', '大安區'].some(x => raw.includes(x)), raw);

  // 2. 後台：隱碼
  const a = new Browser(); await a.go('/manage/'); await a.go('/manage/', { do: 'setup', code: setup, u: 'tester', pw: pass, pw2: pass }); await a.go('/manage/', { do: 'login', u: 'tester', pw: pass });
  const s = secretOf(a); await settle(); await a.go('/manage/', { do: 'otp_bind', code: code(s) }); const msg = i => '/manage/?p=inbox&m=' + i, clear = () => !['陳大文', '654', 'chenboss', 'chenline', '測試路', '2345'].some(x => a.has(x));
  await a.go('/manage/?p=inbox&k=shop'); t('列表顯示店名，個資隱碼', a.has('測試酒舖（清酒吧・臺北市）') && a.has('陳＊文') && a.has('＊＊＊＊-＊＊＊-321') && clear() && !a.has('可能重複'), a.html);
  await a.go(msg(id)); t('詳情隱碼，地址只到行政區', a.has('臺北市大安區＊＊＊') && a.has('＊＊＊＊-＊＊＊-789') && a.has('測試銘柄（101）') && clear(), a.html); t('沒解開不能建立', !a.has('value="shop_create"') && a.has('請先用驗證碼'));
  await a.go(msg(id), { do: 'shop_create', type: '酒舖' }); t('直接送也不能建立', a.has('沒有建立') && count('shops') === '3', a.html);
  fresh(); await settle(); await a.go(msg(id), { do: 'reveal', code: code(s) }); t('驗證碼後顯示完整資料', a.has('0987-654-321') && a.has('台北市大安區測試路1號') && a.has('value="shop_create"'), a.html); t('類型已預選', a.has('<option selected>餐廳・居酒屋</option>'), a.html);
  // 3. 建立店家
  await a.go(msg(id), { do: 'shop_create', type: '亂填' }); t('類型不對不建立', a.has('請選擇類型') && count('shops') === '3', a.html);
  await a.go(msg(id), { do: 'shop_create', type: '餐廳・居酒屋' }); const sid = sql(`SELECT id FROM shops WHERE source = '店家申請 #${id}'`);
  t('建立後到店家頁', a.title() === '測試酒舖' && a.has('已建立店家'), a.html); t('待審核、不公開', sql('SELECT review_status, enabled, type, phone, phone_public, note, intro FROM shops WHERE id = ' + sid) === 'pending\t0\t餐廳・居酒屋\t02-2345-6789\t1\t週一公休\t專賣純米酒' && count('public_shops', 'id = ' + sid) === '0', sql('SELECT * FROM shops WHERE id = ' + sid));
  t('只帶入存在的銘柄', sql('SELECT GROUP_CONCAT(brand_id) FROM shop_brands WHERE shop_id = ' + sid) === '101'); t('申請改為已處理', sql('SELECT status FROM messages WHERE id = ' + id) === 'done');
  await a.go(msg(id)); t('不能再建立第二次', a.has('已建立店家') && !a.has('shop_create'), a.html); await a.go(msg(id), { do: 'shop_reject', note: 'x' }); t('建立後不能設未通過', a.has('已經建立店家'), a.html);
  await a.go('/manage/?shop=' + sid, undefined); await a.go('/manage/?shop=' + sid, { do: 'approved', 'ids[]': sid, back: 'shop=' + sid }); t('按通過才公開', count('public_shops', 'id = ' + sid) === '1', a.html);
  // 4. 重複
  await send({ shop: '另一個名字', address: '', phone: '(02) 2345 6789' }); const d1 = last(); await a.go('/manage/?p=inbox&k=shop'); t('電話相同會標示', a.has('可能重複'), a.html); await a.go(msg(d1)); t('列出重複的店', a.has('現有店家「測試酒舖」電話相同') && a.has('申請 #' + id), a.html);
  fresh(); await settle(); await a.go(msg(d1), { do: 'reveal', code: code(s) }); await a.go(msg(d1), { do: 'shop_create', type: '酒舖' }); t('重複時沒確認不建立', a.has('請確認後勾選') && count('shops') === '4', a.html);
  await a.go(msg(d1)); await a.go(msg(d1), { do: 'shop_create', type: '酒舖', notdup: 'on' }); t('確認後可建立，沒有地址也可以', count('shops') === '5' && sql('SELECT address_key FROM shops WHERE source = \'店家申請 #' + d1 + "'").startsWith('no-address-'), a.html);
  await send({ shop: '同地址店', phone: '', address: '臺北市大安區 測試路1號' }); const d2 = last(); await a.go(msg(d2)); t('地址寫法不同也認得', a.has('地址相同'), a.html);
  fresh(); await settle(); await a.go(msg(d2), { do: 'reveal', code: code(s) }); await a.go(msg(d2), { do: 'shop_create', type: '酒舖', notdup: 'on' }); t('同一個地址不會建出兩家', a.has('已經有另一家店') && count('shops') === '5' && sql('SELECT status FROM messages WHERE id = ' + d2) === 'new', a.html);
  await send({ shop: '手機申請店', phone: '0933-444-555', address: '', brands: [102] }); const d3 = last(); await a.go(msg(d3)); fresh(); await settle(); await a.go(msg(d3), { do: 'reveal', code: code(s) }); await a.go(msg(d3), { do: 'shop_create', type: '酒舖' }); const m3 = sql(`SELECT id FROM shops WHERE source = '店家申請 #${d3}'`);
  t('手機預設不公開且加密', !!m3 && sql('SELECT phone, phone_public FROM shops WHERE id = ' + m3).trim() === '0' && /^v1:/.test(sql('SELECT phone_enc FROM shop_private WHERE shop_id = ' + m3)) && !a.has('0933') && a.has('＊＊＊＊-＊＊＊-555'), a.html);
  // 5. 未通過、期限
  await send({ shop: '不通過店', phone: '', address: '' }); const d4 = last(); await a.go(msg(d4)); await a.go(msg(d4), { do: 'shop_reject', note: '' }); t('沒寫原因不能設未通過', a.has('請填寫未通過的原因'), a.html); await a.go(msg(d4), { do: 'shop_reject', note: '查無此店' }); t('未通過並記下原因', sql('SELECT status FROM messages WHERE id = ' + d4) === 'rejected' && a.has('未通過原因：查無此店'), a.html);
  await a.go('/manage/?p=inbox&s=rejected'); t('可篩選未通過', a.has('不通過店'), a.html); sql('UPDATE messages SET at = at - INTERVAL 7 MONTH'); action = 'contact'; await send({ form: 'contact', topic: 'fix', body: '一般訊息測試' }); action = 'join'; const c1 = last(); sql('UPDATE messages SET at = at - INTERVAL 7 MONTH WHERE id = ' + c1);
  await a.go('/manage/?p=inbox'); t('提醒有到期資料', a.has('有 2 筆資料超過保存期限'), a.html); await a.go('/manage/?p=inbox', { do: 'purge', sure: 'on' }); t('6 個月只刪沒通過的申請', sql('SELECT GROUP_CONCAT(id ORDER BY id) FROM messages') === [id, d1, d3, c1].join(), sql('SELECT GROUP_CONCAT(id ORDER BY id) FROM messages'));
  await a.go('/manage/?p=inbox&s=all'); await a.go('/manage/?p=inbox&s=all', { do: 'csv_mask' }); t('隱碼版 CSV 含店家資料', a.has('店名：測試酒舖') && clear(), a.html);
  // 6. 現有不公開手機
  await a.go('/manage/?t=all'); t('列表只顯示末 3 碼', !a.has('0911-222') && a.has('＊＊＊＊-＊＊＊-333') && a.has('0922-333-444') && a.has('有 1 支不公開的手機還沒加密'), a.html);
  await a.go('/manage/', { do: 'phone_encrypt' }); t('一次加密', a.has('已加密 1 支') && sql('SELECT phone FROM shops WHERE id = 2') === '' && /^v1:/.test(sql('SELECT phone_enc FROM shop_private WHERE shop_id = 2')) && !a.has('還沒加密'), a.html); t('公開的電話不受影響', sql('SELECT phone FROM shops WHERE id IN (1, 3) ORDER BY id') === '02-1111-2222\n0922-333-444');
  t('待選差異裡的手機也加密', !/0911/.test(sql('SELECT * FROM shop_suggestions'))); await a.go('/manage/?t=all&f=mobile'); t('手機篩選找得到', a.has('手機店') && a.has('公開手機店') && !a.has('老店'), a.html); await a.go('/manage/?t=all&f=nophone'); t('不會誤列為沒電話', !a.has('手機店'), a.html);
  await a.go('/manage/?shop=2'); t('店家頁隱碼', a.has('＊＊＊＊-＊＊＊-333') && a.has('＊＊＊＊-＊＊＊-999') && !a.has('0911'), a.html);
  fresh(); await a.go('/manage/?shop=2', { do: 'phone_show', id: '2', code: wrong(s) }); t('驗證碼錯看不到手機', !a.has('0911'), a.html); fresh(); await settle(); await a.go('/manage/?shop=2', { do: 'phone_show', id: '2', code: code(s) }); t('驗證碼對才看得到', a.has('<b>0911-222-333</b>') && a.headers.get('refresh') === '300; url=/manage/?shop=2', a.html);
  t('查看手機留下紀錄', count('audit_log', "action = '查看不公開手機' AND target = 'shop:2'") === '1'); await a.go('/manage/?shop=2'); t('離開後重新隱碼', !a.has('0911'), a.html);
  const F = { do: 'save', id: '2', name: '手機店', type: '酒舖', city: '臺中市', address: '臺中市西區乙路1號', phone: '', url: '', note: '', geo: '', brands: '', verified: '' };
  await a.go('/manage/?shop=2', F); await a.go('/manage/?shop=2'); t('留空儲存會保留手機', a.has('＊＊＊＊-＊＊＊-333'), a.html); await a.go('/manage/?shop=2', { ...F, phone_public: 'on' }); t('改成公開', sql('SELECT phone FROM public_shops WHERE id = 2') === '0911-222-333' && count('shop_private', 'shop_id = 2') === '0', a.html);
  await a.go('/manage/?shop=2', { ...F, phone: '0911-222-333' }); t('改回不公開會加密', sql('SELECT phone FROM shops WHERE id = 2') === '' && count('shop_private', 'shop_id = 2') === '1', a.html); await a.go('/manage/?shop=2', { ...F, phone_clear: 'on' }); t('可刪除手機', count('shop_private', 'shop_id = 2') === '0', a.html);
  const g = sql('SELECT id FROM shop_suggestions'); await a.go('/manage/?shop=2', { do: 'suggest', id: '2', sid: g, accept: '1' }); t('採用新手機會加密', count('shop_private', 'shop_id = 2') === '1' && sql('SELECT phone FROM shops WHERE id = 2') === '', a.html);
  sql("INSERT INTO audit_log (username, action, target, before_json) VALUES ('x', '舊紀錄', 'shop:2', '{\"phone\":\"0911-222-333\"}')"); await a.go('/manage/?p=log'); t('操作紀錄沒有完整手機', a.has('由申請建立店家') && !/09\d\d-?\d{3}-?\d{3}/.test(a.html) && !a.has('陳大文'), a.html);
  await a.go('/manage/?p=backup'); await a.go('/manage/?p=backup', { do: 'dl_backup' }); t('備份有加密的手機', a.has('INSERT INTO `shop_private`') && a.has('CREATE TABLE IF NOT EXISTS `shop_private`') && !a.has('陳大文') && !a.has('0933-444'), a.html);
  await a.go('/manage/?p=backup'); await a.go('/manage/?p=backup', { do: 'dl_site' }); t('網站資料沒有不公開的手機', a.has('sakego-export-1') && a.has('公開手機店') && !a.has('0911') && !a.has('0933') && !a.has('店家申請 #'), a.html);
  srv.noWarnings();
} finally { srv.stop(); goog.close(); }
finish();
