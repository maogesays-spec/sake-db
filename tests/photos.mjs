// 酒友提供照片（投稿待審）：預設關閉、沒勾同意不存、憑證綁定辨識的那張照片、上限、後台審核（通過／退件／候補／切換主圖／刪除）、酒款頁標示
import http from 'node:http';
import { randomBytes } from 'node:crypto';
import { deflateSync } from 'node:zlib';
import { existsSync, rmSync } from 'node:fs';
import { sql, setup, pass, config, t, Browser, URL0, code, settle, secretOf, serve, finish } from './lib.mjs';

const AI_PORT = 8098;
let reply = { kind: 'sake', brand: '十四代', brand_guess: '', brewery: '高木酒造', prefecture: '山形県', product: '十四代 本丸', name: '本丸', grade: '特別本醸造', polish: '', abv: '', ml: '', rice: '', confidence: 'high' };
const ai = http.createServer((q, r) => { let b = ''; q.on('data', c => { b += c; }); q.on('end', () => {
  const pre = b && JSON.parse(b).output_config?.format?.schema?.properties?.in_scope;
  r.writeHead(200, { 'content-type': 'application/json' });
  r.end(JSON.stringify({ id: 'm', type: 'message', role: 'assistant', model: 'x', stop_reason: 'end_turn', content: [{ type: 'text', text: JSON.stringify(pre ? { in_scope: true, what: '' } : reply) }], usage: { input_tokens: 1, output_tokens: 1 } }));
}); }).listen(AI_PORT);
function png(w, h, rgb) {
  const crc = b => { let c, x = ~0; for (const v of b) { c = (x ^ v) & 0xff; for (let k = 0; k < 8; k++) c = c & 1 ? 0xedb88320 ^ (c >>> 1) : c >>> 1; x = (x >>> 8) ^ c; } return ~x >>> 0; };
  const chunk = (type, data) => { const len = Buffer.alloc(4); len.writeUInt32BE(data.length); const td = Buffer.concat([Buffer.from(type), data]); const c = Buffer.alloc(4); c.writeUInt32BE(crc(td)); return Buffer.concat([len, td, c]); };
  const ihdr = Buffer.alloc(13); ihdr.writeUInt32BE(w, 0); ihdr.writeUInt32BE(h, 4); ihdr[8] = 8; ihdr[9] = 2;
  const raw = Buffer.alloc((w * 3 + 1) * h); for (let y = 0; y < h; y++) for (let x = 0; x < w; x++) raw.set(rgb, y * (w * 3 + 1) + 1 + x * 3);
  return Buffer.concat([Buffer.from([0x89, 0x50, 0x4e, 0x47, 0x0d, 0x0a, 0x1a, 0x0a]), chunk('IHDR', ihdr), chunk('IDAT', deflateSync(raw)), chunk('IEND', Buffer.alloc(0))]);
}
const A = png(300, 400, [200, 180, 140]), B = png(320, 420, [90, 120, 160]), C = png(300, 300, [10, 200, 30]);
const label = async img => { const r = await fetch(URL0 + '/form/label.php', { method: 'POST', body: img, headers: { 'content-type': 'image/png', origin: URL0 } }); return { s: r.status, j: await r.json() }; };
const give = async (img, token, { agree = '1', origin = URL0, src = 'upload' } = {}) => {
  const fd = new FormData(); if (token != null) fd.append('token', token); fd.append('agree', agree); fd.append('src', src); fd.append('photo', new Blob([img], { type: 'image/png' }), 'p.png');
  const r = await fetch(URL0 + '/form/photo.php', { method: 'POST', body: fd, headers: origin ? { origin } : {} }); return { s: r.status, j: await r.json().catch(() => ({})) };
};
const status = async () => (await (await fetch(URL0 + '/form/label.php')).json());
const subs = (w = '1') => sql("SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'photo_subs'") === '0' ? '0' : sql(`SELECT COUNT(*) FROM photo_subs WHERE ${w}`); // 第一次有人提供才建表

config(`  'data_key' => '${randomBytes(32).toString('hex')}',\n  'anthropic_key' => 'sk-ant-test-${randomBytes(8).toString('hex')}',\n  'anthropic_base_url' => 'http://127.0.0.1:${AI_PORT}',`);
sql("INSERT INTO areas VALUES (6, 0, 'Yamagata', '山形縣'); INSERT INTO breweries (id, seq, area_id, name, zh) VALUES (1, 0, 6, '高木酒造', '高木酒造')");
sql("INSERT INTO brands (id, seq, brewery_id, name, zh) VALUES (144, 0, 1, '十四代', '十四代')");
sql("INSERT INTO sakes (id, seq, brand_id, name, grade, notes, status, image) VALUES ('000144-001', 0, 144, '本丸', '特別本釀造', '', 'live', 'https://example.com/old.jpg')");

const UP = new URL('../hosting/uploads/', import.meta.url), hadUp = existsSync(UP);
const srv = await serve();
try {
  const a = new Browser(); await a.go('/manage/'); await a.go('/manage/', { do: 'setup', code: setup, u: 'tester', pw: pass, pw2: pass }); await a.go('/manage/', { do: 'login', u: 'tester', pw: pass });
  const key = secretOf(a); await settle(); await a.go('/manage/', { do: 'otp_bind', code: code(key) });
  const save = f => a.go('/manage/?p=site', { do: 'label_save', label_daily: '100', label_per: '50', label_model: 'claude-haiku-5-5', label_on: 'on', ...f });
  await a.go('/manage/?p=site'); await save({});
  // 1. 預設關閉：辨識照常，但不給憑證、不收照片
  t('照片提供預設關閉', (await status()).on === true && (await status()).share === false);
  let r = await label(A); t('關閉時辨識照常、沒有提供邀請', r.s === 200 && r.j.read?.brand === '十四代' && r.j.share === null, JSON.stringify(r));
  await a.go('/manage/?p=site'); t('後台有照片提供開關與上限', a.has('name="label_share"') && a.has('name="label_share_cap"'));
  await save({ label_share: 'on', label_share_cap: '0' }); t('上限 0 不儲存', a.has('1～50'));
  await save({ label_share: 'on', label_share_cap: '2' });
  t('打開照片提供', (await status()).share === true);
  // 2. 辨識後才給憑證；沒勾選、沒送出都不存
  r = await label(A); const tokA = r.j.share;
  t('辨識到酒款時附上憑證', r.s === 200 && r.j.cands?.[0]?.id === '000144-001' && typeof tokA === 'string', JSON.stringify(r.j).slice(0, 300));
  t('只辨識、沒送出：什麼都不存', subs() === '0');
  let g = await give(A, tokA, { agree: '0' }); t('沒勾同意：不收', g.s === 422 && subs() === '0', JSON.stringify(g));
  g = await give(A, tokA, { origin: '' }); t('不是本站送的：不收', g.s === 403 && subs() === '0');
  g = await give(B, tokA); t('憑證只能配剛剛辨識的那張照片', g.s === 422 && /過期/.test(g.j.error) && subs() === '0', JSON.stringify(g));
  g = await give(A, tokA.slice(0, -2) + (tokA.endsWith('00') ? '11' : '00')); t('改過的憑證：不收', g.s === 422 && subs() === '0');
  g = await give(A, null); t('沒有憑證：不收', g.s === 422 && subs() === '0');
  g = await give(A, tokA, { src: 'shot' }); t('勾選送出：進待審，對應酒款', g.s === 200 && subs("status = 'pending' AND sake_id = '000144-001' AND brand_id = 144 AND src = 'shot'") === '1', JSON.stringify(g));
  t('只存重新壓縮的 JPG', sql("SELECT HEX(SUBSTRING(img, 1, 3)) FROM photo_subs LIMIT 1") === 'FFD8FF' && sql('SELECT CONCAT(w, "x", h) FROM photo_subs LIMIT 1') === '300x400');
  t('不記 IP', sql("SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'photo_subs' AND COLUMN_NAME LIKE '%ip%'") === '0');
  r = await label(B); await give(B, r.j.share);
  r = await label(C); g = await give(C, r.j.share); t('每支酒款待審上限（2 張）', g.s === 422 && /暫停收這支/.test(g.j.error) && subs("sake_id = '000144-001'") === '2', JSON.stringify(g));
  // 3. 查不到的酒也能提供：標「未對應酒款」
  reply = { ...reply, brand: '謎之酒', brewery: '不存在酒造', product: '謎之酒 純米', name: '純米', grade: '純米' };
  r = await label(C); t('沒對到也給憑證', r.s === 200 && !r.j.sake && typeof r.j.share === 'string', JSON.stringify(r.j).slice(0, 200));
  g = await give(C, r.j.share); t('未對應的照片進待審', g.s === 200 && subs("sake_id = '' AND status = 'pending'") === '1');
  // 4. 後台審核
  await a.go('/manage/?p=photos');
  t('待審區有照片、檢查清單、未對應標示', a.has('審核檢查清單') && a.has('未對應酒款') && a.has('000144-001') && (a.html.match(/class="card ph-card"/g) || []).length === 3, a.html);
  const ids = sql("SELECT GROUP_CONCAT(id ORDER BY id) FROM photo_subs").split(',');
  const img = await fetch(URL0 + `/manage/?p=photos&img=${ids[0]}`, { headers: { cookie: [...a.jar].map(x => x.join('=')).join('; ') } });
  t('後台看得到縮圖', img.headers.get('content-type') === 'image/jpeg' && (await img.arrayBuffer()).byteLength > 100);
  const anon = await fetch(URL0 + `/manage/?p=photos&img=${ids[0]}`); t('沒登入看不到待審照片', anon.headers.get('content-type') !== 'image/jpeg');
  await a.go('/manage/?p=photos', { do: 'photo_ok', id: ids[0], sake: '000144-001' });
  t('已有主圖：通過後放進候補，不自動換掉', sql("SELECT image FROM sakes WHERE id = '000144-001'") === 'https://example.com/old.jpg' && subs(`id = ${ids[0]} AND status = 'approved' AND img IS NULL`) === '1' && a.has('放進候補'), a.html.match(/<p class="msg"[^>]*>.*?<\/p>/)?.[0]);
  const file = sql(`SELECT file FROM photo_subs WHERE id = ${ids[0]}`), disk = new URL(file.split('/').pop(), UP);
  t('通過的照片寫到 uploads/', /^https:\/\/www\.sakego\.com\.tw\/uploads\/\d{6}-[0-9a-f]{16}\.jpg$/.test(file) && existsSync(disk), file);
  await a.go('/manage/?p=photos', { do: 'photo_main', id: ids[0], view: 'done' });
  t('手動設為主圖', sql("SELECT CONCAT(image, '|', image_by) FROM sakes WHERE id = '000144-001'") === file + '|fan');
  await a.go('/manage/?p=photos&view=done'); t('已通過區有「換回原本的主圖」', a.has('換回原本的主圖') && a.has('<b>主圖</b>'));
  await a.go('/manage/?p=photos', { do: 'photo_restore', id: ids[0], view: 'done' });
  t('換回原本的主圖', sql("SELECT CONCAT(image, '|', image_by) FROM sakes WHERE id = '000144-001'") === 'https://example.com/old.jpg|');
  await a.go('/manage/?p=photos', { do: 'photo_main', id: ids[0], view: 'done' });
  await a.go('/manage/?p=photos', { do: 'photo_delete', id: ids[0], view: 'done' }); t('刪除要打勾確認', subs(`id = ${ids[0]}`) === '1');
  await a.go('/manage/?p=photos', { do: 'photo_delete', id: ids[0], view: 'done', sure: 'on' });
  t('刪除主圖：檔案刪掉、換回原本的主圖', subs(`id = ${ids[0]}`) === '0' && !existsSync(disk) && sql("SELECT image FROM sakes WHERE id = '000144-001'") === 'https://example.com/old.jpg');
  await a.go('/manage/?p=photos', { do: 'photo_reject', id: ids[1] }); t('退件：照片直接刪除', subs(`id = ${ids[1]}`) === '0' && a.has('已退件'));
  await a.go('/manage/?p=photos', { do: 'photo_ok', id: ids[2], sake: '999999-001' }); t('通過要填正確的酒款編號', subs(`id = ${ids[2]} AND status = 'pending'`) === '1' && a.has('請填正確的酒款編號'));
  sql("INSERT INTO sakes (id, seq, brand_id, name, grade, notes, status) VALUES ('000144-002', 1, 144, '無照片的酒', '', '', 'live')");
  await a.go('/manage/?p=photos', { do: 'photo_ok', id: ids[2], sake: '000144-002' });
  t('沒有照片的酒款：通過後成為主圖、標酒友提供', sql("SELECT image_by FROM sakes WHERE id = '000144-002'") === 'fan' && sql("SELECT image FROM sakes WHERE id = '000144-002'") === sql(`SELECT file FROM photo_subs WHERE id = ${ids[2]}`));
  t('操作紀錄有審核動作', sql("SELECT COUNT(*) FROM audit_log WHERE action IN ('通過酒友照片', '退件酒友照片', '刪除酒友照片', '酒友照片設為主圖')") >= '5');
  t('操作紀錄不含照片本身', sql("SELECT COUNT(*) FROM audit_log WHERE target LIKE 'photo_subs:%' AND before_json LIKE '%\"img\"%'") === '0');
  // 5. 照片提供可以單獨關掉（辨識照常）
  await save({ label_share_cap: '2' });
  r = await label(A); t('關掉照片提供：辨識照常、沒有憑證', r.s === 200 && r.j.share === null && (await status()).share === false);
  g = await give(A, tokA); t('關掉後舊憑證也不能送', g.s === 422 && /沒有開放/.test(g.j.error));
  srv.noWarnings();
} finally { srv.stop(); ai.close(); if (!hadUp) rmSync(UP, { recursive: true, force: true }); } // 測試寫的照片檔不留
finish();
