// 聯絡表單與收件匣測試：表單送出、reCAPTCHA、防濫用、加密、隱碼、驗證碼解開、匯出、刪除
import { createServer } from 'node:http';
import { randomBytes } from 'node:crypto';
import { existsSync, readFileSync, rmSync } from 'node:fs';
import { join } from 'node:path';
import { tmpdir } from 'node:os';
import { URL0, sql, rnd, setup, pass, config, t, Browser, code, wrong, settle, login, secretOf, fresh, serve, finish } from './lib.mjs';

// 假的 Google 驗證伺服器，可以指定要回什麼
let reply = {}, hits = 0; const seen = [];
const goog = createServer((q, r) => { let b = ''; q.on('data', d => { b += d; }); q.on('end', () => { hits++; seen.push(new URLSearchParams(b)); r.writeHead(reply.status || 200); r.end(JSON.stringify(reply.body ?? {})); }); });
await new Promise(r => goog.listen(0, '127.0.0.1', r));
const good = (score = 0.9, x = {}) => { reply = { body: { success: true, score, action: 'contact', hostname: '127.0.0.1', ...x } }; };
const siteKey = rnd() + rnd(), captcha = rnd() + rnd(), mailbox = join(tmpdir(), 'sakego-mail-' + rnd());
const DK = `  'data_key' => '${randomBytes(32).toString('hex')}',\n`, RC = `  'recaptcha_site_key' => '${siteKey}',\n  'recaptcha_secret' => '${captcha}',\n  'recaptcha_test_url' => 'http://127.0.0.1:${goog.address().port}/',\n`;
const P = { topic: 'opinion', name: '王小明', email: 'isabella@example.com', line: 'sakelover88', body: '你好，我是王小明，電話 0912-345-678，請回信到 isabella@example.com，謝謝。<script>alert(1)</script>', source: '/brand/109/', token: 'tok' };
const send = async (x = {}, h = {}) => { const r = await fetch(URL0 + '/form/', { method: 'POST', headers: { origin: URL0, 'content-type': 'application/json', ...h }, body: JSON.stringify({ ...P, ...x }) }); const s = await r.text(); let j = {}; try { j = JSON.parse(s); } catch { } return { status: r.status, text: s, ...j }; };
const count = (w = '1=1') => sql('SELECT COUNT(*) FROM messages WHERE ' + w), mails = () => existsSync(mailbox) ? readFileSync(mailbox, 'utf8') : '', nolimit = () => sql('DELETE FROM form_rate');
const cfg = async () => (await fetch(URL0 + '/form/')).json();

config('');
const srv = await serve(['-d', `sendmail_path=cat >> ${mailbox}`]);
try {
  // 1. 金鑰沒有全部設定好：表單不開放
  t('沒有金鑰時不開放', (await cfg()).ready === false); t('沒有金鑰時不收件', (await send()).status === 503);
  config(DK); t('只有加密金鑰時不開放', (await cfg()).ready === false && (await send()).status === 503);
  config(RC); t('只有 reCAPTCHA 時不開放', (await cfg()).ready === false && (await send()).status === 503);
  config(DK + RC); { const r = await (await fetch(URL0 + '/form/')).text(); t('全部設定好就開放，且不外洩密鑰', JSON.parse(r).ready === true && JSON.parse(r).siteKey === siteKey && !r.includes(captcha), r); }
  // 2. 擋下不正確的送出
  good();
  t('其他網站送來的不收', (await send({}, { origin: 'https://evil.example' })).status === 403); t('沒有來源的不收', (await send({}, { origin: '' })).status === 403);
  t('不是 JSON 不收', (await send({}, { 'content-type': 'text/plain' })).status === 415);
  for (const [n, x] of [['沒選主旨', { topic: 'x' }], ['沒填稱呼', { name: ' ' }], ['沒有聯絡方式', { email: '', line: '' }], ['Email 格式錯', { email: 'abc' }], ['Email 夾帶換行', { email: 'a@example.com\nBcc: b@example.com' }], ['內容太短', { body: '嗨' }], ['內容太長', { body: '酒'.repeat(2001) }], ['稱呼不是文字', { name: ['a'] }]]) { const r = await send(x); t(n + '會提醒', r.status === 422 && !!r.error, r.text); }
  t('整份太大不收', (await send({ body: 'a'.repeat(40000) })).status === 400);
  t('沒有驗證不收', (await send({ token: '' })).status === 400);
  reply = { body: { success: false, 'error-codes': ['timeout-or-duplicate'] } }; t('驗證過期不收', (await send()).status === 400);
  good(0.9, { action: 'login' }); t('別的動作的驗證不收', (await send()).status === 400); good(0.9, { hostname: 'evil.example' }); t('別的網站的驗證不收', (await send()).status === 400);
  t('以上都沒有存進資料庫', count() === '0');
  // 3. 正常送出
  nolimit(); good(); let r = await send(); t('正常送出成功', r.status === 200 && r.text === '{"ok":true}', r.text);
  t('密鑰有送給 Google 驗證', seen.at(-1).get('secret') === captcha && seen.at(-1).get('response') === 'tok');
  t('存成未讀的一般聯絡', sql('SELECT kind, status, topic, source_page, checked FROM messages') === 'contact\tnew\topinion\t/brand/109/\tok', sql('SELECT kind, status, topic, source_page, checked FROM messages'));
  const raw = sql('SELECT * FROM messages'); t('資料庫沒有個資原文', /v1:/.test(raw) && !['王小明', 'isabella', 'sakelover', '0912', '謝謝'].some(x => raw.includes(x)));
  await new Promise(r => setTimeout(r, 300)); t('沒設定信箱時不寄信', mails() === '');
  sql("INSERT INTO settings (k, v) VALUES ('notify_email', 'boss@example.com'); UPDATE messages SET at = at - INTERVAL 11 MINUTE");
  await send({ topic: 'ad' }); await new Promise(r => setTimeout(r, 500)); t('新訊息會寄通知信', mails().includes('To: boss@example.com') && mails().includes('p=inbox'), mails()); t('通知信沒有個資', !['王小明', 'isabella', 'sakelover', '0912'].some(x => mails().includes(x)));
  t('廣告主旨歸到廣告合作', count("kind = 'ad'") === '1');
  const len = mails().length; await send(); await new Promise(r => setTimeout(r, 500)); t('10 分鐘內不重複寄', mails().length === len);
  t('奇怪的來源頁不保存', (await send({ source: 'https://evil.example/"><script>' })).status === 200 && count("source_page = ''") === '1');
  // 4. 垃圾與 Google 連不上
  nolimit(); good(0.1); r = await send(); t('分數低：回覆一樣，自動歸垃圾', r.text === '{"ok":true}' && count("status = 'spam' AND checked = 'low'") === '1', r.text);
  const h0 = hits; r = await send({ website: 'http://spam.example' }); t('蜜罐：回覆一樣，自動歸垃圾', r.text === '{"ok":true}' && count("status = 'spam' AND checked = 'trap'") === '1' && hits === h0, r.text);
  reply = { status: 500 }; r = await send(); t('連不上 Google：照收並標示', r.status === 200 && count("status = 'new' AND checked = 'down'") === '1', r.text);
  reply = { body: { success: false, 'error-codes': ['invalid-input-secret'] } }; r = await send(); t('密鑰設錯時訊息不會消失', r.status === 200 && count("checked = 'down'") === '2', r.text);
  // 5. 次數限制
  nolimit(); good(); const codes = []; for (let i = 0; i < 10; i++) codes.push((await send()).status); t('同一個 IP 每小時 8 次', codes.join() === '200,200,200,200,200,200,200,200,429,429', codes.join());
  t('偽造訪客 IP 沒有用', (await send({}, { 'cf-connecting-ip': '203.0.113.9' })).status === 429); t('不存 IP 原文', /^[0-9a-f]{64}$/.test(sql('SELECT DISTINCT ip_hash FROM form_rate')));
  sql('UPDATE form_rate SET at = at - INTERVAL 61 MINUTE'); t('一小時後恢復', (await send()).status === 200); sql('UPDATE form_rate SET at = at - INTERVAL 2 DAY'); await send(); t('超過一天的紀錄會刪除', sql('SELECT COUNT(*) FROM form_rate') === '1');

  // 6. 後台：沒啟用驗證碼不能看
  sql('DELETE FROM messages'); nolimit(); await send(); const id = sql('SELECT MAX(id) FROM messages');
  config(RC); let a = new Browser(); await a.go('/manage/'); await a.go('/manage/', { do: 'setup', code: setup, u: 'tester', pw: pass, pw2: pass }); await a.go('/manage/', { do: 'login', u: 'tester', pw: pass });
  await a.go('/manage/?p=inbox'); t('沒啟用驗證碼不能看，連隱碼都不行', a.has('要先啟用手機驗證碼') && !a.has('王＊明'), a.html);
  config(DK + RC); await a.go('/manage/'); const s = secretOf(a); await settle(); await a.go('/manage/', { do: 'otp_bind', code: code(s) }); await a.go('/manage/');
  t('導覽列顯示未讀數', a.has('聯絡訊息 <span class="badge">1</span>'), a.html);
  { const v = [...a.html.matchAll(/\/manage\/admin\.(?:css|js)\?v=[0-9a-f]{10}/g)].map(x => x[0]); const ok = await Promise.all(v.map(async x => (await fetch(URL0 + x)).status)); t('樣式與程式檔網址帶版本號', v.length === 2 && ok.join() === '200,200', v + ' ' + ok); }
  const clear = () => !['王小明', 'isabella', 'sakelover', '345'].some(x => a.has(x));
  await a.go('/manage/?p=inbox'); t('列表只有隱碼', a.has('王＊明') && a.has('is＊＊＊@example.com') && a.has('sa＊＊＊') && clear(), a.html); t('內文預覽 20 字以內', /m=\d+">([^<]+)<\/a>/.test(a.html) && [...a.html.match(/m=\d+">([^<]+)<\/a>/)[1]].length <= 21, a.html);
  await a.go('/manage/?p=inbox&m=' + id); t('詳情頁預設隱碼，也沒有複製按鈕', a.has('王＊明') && clear() && !a.has('data-copy'), a.html);
  fresh(); await a.go('/manage/?p=inbox&m=' + id, { do: 'reveal', code: wrong(s) }); t('驗證碼錯誤看不到', a.has('驗證碼不正確') && clear(), a.html);
  await a.go('/manage/?p=inbox&m=' + id, { do: 'reveal', code: 'ABCDE-FGHJK' }); t('不收備援碼', a.has('6 位數字') && clear(), a.html);
  fresh(); await settle(); await a.go('/manage/?p=inbox&m=' + id, { do: 'reveal', code: code(s) }); t('驗證碼正確顯示完整資料', a.has('王小明') && a.has('data-copy="isabella@example.com"') && a.has('0912-345-678') && a.has('sakelover88'), a.html);
  t('內文不會變成程式碼', a.has('&lt;script&gt;alert(1)') && !a.has('<script>alert')); t('5 分鐘後自動隱藏、不留快取', a.headers.get('refresh') === `300; url=/manage/?p=inbox&m=${id}` && (a.headers.get('cache-control') || '').includes('no-store'), a.headers.get('refresh'));
  await a.go('/manage/?p=inbox&m=' + id); t('離開後重新隱碼', a.has('王＊明') && clear(), a.html);
  t('查看留下紀錄', sql("SELECT username FROM audit_log WHERE action = '查看完整個資' AND target = 'msg:" + id + "'") === 'tester');
  await a.go('/manage/?p=inbox&m=99999'); t('不存在的訊息', a.status === 404); await a.go('/manage/?p=inbox&m=' + id);
  await a.go('/manage/?p=inbox&m=' + id, { do: 'msg_note', note: '已電話聯絡' }); t('備註可存，且加密', a.has('已電話聯絡') && /^v1:/.test(sql('SELECT note_enc FROM messages WHERE id = ' + id)), a.html);
  await a.go('/manage/?p=inbox&m=' + id, { do: 'st_replied', 'ids[]': id }); t('可改狀態', a.has('設為「已回覆」') && sql('SELECT status, handled_by FROM messages WHERE id = ' + id) === 'replied\ttester' && !a.has('class="badge"'), a.html);
  await a.go('/manage/?p=inbox&s=replied&k=contact'); t('篩選找得到', a.has('王＊明'), a.html); await a.go('/manage/?p=inbox&s=replied&k=ad'); t('篩選不符就不出現', !a.has('王＊明') && a.has('這個分類沒有訊息'), a.html);
  sql("INSERT INTO messages (uid, kind, status, topic, source_page, checked, data_enc) WITH RECURSIVE n AS (SELECT 1 AS i UNION ALL SELECT i + 1 FROM n WHERE i < 60) SELECT MD5(i), 'ad', 'done', 'ad', '', 'ok', 'x' FROM n"); const rows = () => (a.html.match(/name="ids\[\]"/g) || []).length;
  await a.go('/manage/?p=inbox&s=done'); const p1 = rows(); await a.go('/manage/?p=inbox&s=done&pg=2'); t('每頁 50 筆，可翻頁', p1 === 50 && rows() === 10, p1 + '/' + rows()); sql("DELETE FROM messages WHERE status = 'done'");
  // 7. 匯出
  nolimit(); await send({ name: '=HYPERLINK("http://evil.example")', body: '第二筆測試內容' }); await a.go('/manage/?p=inbox&s=all'); await a.go('/manage/?p=inbox&s=all', { do: 'csv_mask' }); t('隱碼版 CSV', (a.headers.get('content-type') || '').startsWith('text/csv') && a.has('王＊明') && clear(), a.html);
  await a.go('/manage/?p=inbox&s=all'); await a.go('/manage/?p=inbox&s=all', { do: 'csv_full', code: '' }); t('完整版 CSV 要驗證碼', a.has('沒有匯出') && clear(), a.html);
  fresh(); await settle(); await a.go('/manage/?p=inbox&s=all', { do: 'csv_full', code: code(s) }); t('完整版 CSV', a.has('王小明') && a.has('isabella@example.com'), a.html); t('CSV 不會執行公式', a.has(`"'=HYPERLINK(`) && !/(^|,)"=/m.test(a.html), a.html);
  t('匯出都有紀錄', sql("SELECT COUNT(*) FROM audit_log WHERE action IN ('匯出隱碼版', '匯出完整個資')") === '2');
  // 8. 鎖定、信箱、刪除、備份
  fresh(); await a.go('/manage/?p=inbox&m=' + id); for (let i = 0; i < 5; i++) await a.go('/manage/?p=inbox&m=' + id, { do: 'reveal', code: wrong(s) }); await settle(); await a.go('/manage/?p=inbox&m=' + id, { do: 'reveal', code: code(s) }); t('連錯 5 次鎖定', a.has('15 分鐘後再試') && clear(), a.html); fresh();
  await a.go('/manage/?p=inbox'); await a.go('/manage/?p=inbox', { do: 'notify', email: 'x' }); t('通知信箱格式檢查', a.has('沒有儲存'), a.html); await a.go('/manage/?p=inbox', { do: 'notify', email: 'new@example.com' }); t('通知信箱可儲存', a.has('已儲存通知信箱') && a.has('new@example.com'), a.html);
  sql('UPDATE messages SET at = at - INTERVAL 13 MONTH WHERE id = ' + id); await a.go('/manage/?p=inbox', { do: 'purge' }); t('沒勾選不刪除到期資料', a.has('請先勾選確認') && count() === '2', a.html);
  await a.go('/manage/?p=inbox', { do: 'purge', sure: 'on' }); t('只刪除到期的', a.has('已刪除 1 筆') && count() === '1' && count('id = ' + id) === '0', a.html);
  await a.go('/manage/?p=backup'); await a.go('/manage/?p=backup', { do: 'dl_backup' }); t('備份包含訊息，但仍是加密', a.has('INSERT INTO `messages`') && a.has('CREATE TABLE IF NOT EXISTS `messages`') && !a.has('HYPERLINK') && !a.has('isabella'), a.html);
  const id2 = sql('SELECT MAX(id) FROM messages'); await a.go('/manage/?p=inbox&m=' + id2); await a.go('/manage/?p=inbox&m=' + id2, { do: 'msg_delete' }); t('沒勾選不刪除', count() === '1'); await a.go('/manage/?p=inbox&m=' + id2, { do: 'msg_delete', sure: 'on' }); t('可刪除單筆', count() === '0' && a.has('已刪除第'), a.html);
  await a.go('/manage/?p=log'); t('操作紀錄頁沒有個資', a.has('刪除到期訊息') && clear() && !a.has('HYPERLINK'), a.html);
  const b = await login(); await b.go('/manage/?p=inbox'); t('驗證前不能開收件匣', b.title() === '輸入驗證碼', b.html);
  srv.noWarnings();
} finally { srv.stop(); goog.close(); rmSync(mailbox, { force: true }); }
finish();
