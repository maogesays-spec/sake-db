// 拍酒標辨識測試：預設關閉、後台開關與張數上限、呼叫 AI 的格式（假的 Anthropic 伺服器，不花錢）、銘柄比對、錯誤處理
import http from 'node:http';
import { randomBytes } from 'node:crypto';
import { deflateSync } from 'node:zlib';
import { sql, setup, pass, config, t, Browser, URL0, code, settle, secretOf, serve, finish } from './lib.mjs';

// 假的 Anthropic API：記下收到的請求，回傳測試指定的內容
const AI_PORT = 8097, seen = [];
let mode = 'ok', pre = { in_scope: true, what: '' }, reply = { kind: 'sake', brand: '十四代', brewery: '高木酒造', prefecture: '山形県', product: '十四代 本丸', grade: '特別本醸造', confidence: 'high' };
const ai = http.createServer((q, r) => {
  let b = ''; q.on('data', c => { b += c; }); q.on('end', () => {
    seen.push({ path: q.url, headers: q.headers, body: b ? JSON.parse(b) : null });
    if (mode === '429') { r.writeHead(429, { 'content-type': 'application/json', 'retry-after': '0' }); return r.end('{"type":"error","error":{"type":"rate_limit_error","message":"slow down"}}'); }
    const stop = mode === 'refusal' ? 'refusal' : 'end_turn';
    r.writeHead(200, { 'content-type': 'application/json' });
    r.end(JSON.stringify({ id: 'msg_test', type: 'message', role: 'assistant', model: 'claude-opus-5-6', stop_reason: stop, stop_sequence: null,
      content: stop === 'refusal' ? [] : [{ type: 'text', text: JSON.stringify(b && JSON.parse(b).output_config?.format?.schema?.properties?.in_scope ? pre : reply) }], usage: { input_tokens: 1500, output_tokens: 80 } }));
  });
}).listen(AI_PORT);

// 300×300 的 PNG（純色），當作酒標照片
function png(w = 300, h = 300) {
  const crc = b => { let c, x = ~0; for (const v of b) { c = (x ^ v) & 0xff; for (let k = 0; k < 8; k++) c = c & 1 ? 0xedb88320 ^ (c >>> 1) : c >>> 1; x = (x >>> 8) ^ c; } return ~x >>> 0; };
  const chunk = (type, data) => { const len = Buffer.alloc(4); len.writeUInt32BE(data.length); const td = Buffer.concat([Buffer.from(type), data]); const c = Buffer.alloc(4); c.writeUInt32BE(crc(td)); return Buffer.concat([len, td, c]); };
  const ihdr = Buffer.alloc(13); ihdr.writeUInt32BE(w, 0); ihdr.writeUInt32BE(h, 4); ihdr[8] = 8; ihdr[9] = 2;
  const raw = Buffer.alloc((w * 3 + 1) * h); for (let y = 0; y < h; y++) for (let x = 0; x < w; x++) raw.set([200, 180, 140], y * (w * 3 + 1) + 1 + x * 3);
  return Buffer.concat([Buffer.from([0x89, 0x50, 0x4e, 0x47, 0x0d, 0x0a, 0x1a, 0x0a]), chunk('IHDR', ihdr), chunk('IDAT', deflateSync(raw)), chunk('IEND', Buffer.alloc(0))]);
}
const IMG = png();
const send = async (body = IMG, { type = 'image/png', origin = URL0 } = {}) => { const r = await fetch(URL0 + '/form/label.php', { method: 'POST', body, headers: { 'content-type': type, ...(origin ? { origin } : {}) } }); return { s: r.status, j: await r.json().catch(() => ({})) }; };
const status = async () => (await (await fetch(URL0 + '/form/label.php')).json()).on;

const KEY = 'sk-ant-test-' + randomBytes(16).toString('hex'), DK = `  'data_key' => '${randomBytes(32).toString('hex')}',`;
config(DK); // 一開始沒有 API 金鑰
sql("INSERT INTO areas VALUES (6, 0, 'Yamagata', '山形縣'), (5, 1, 'Akita', '秋田縣'); INSERT INTO breweries VALUES (1, 0, 6, '高木酒造', '高木酒造'), (2, 1, 5, '新政酒造', '新政酒造')");
sql("INSERT INTO brands VALUES (144, 0, 1, '十四代', '十四代'), (145, 1, 1, '朝日鷹', '朝日鷹'), (200, 2, 2, '新政', '新政')");

const srv = await serve();
try {
  // 1. 預設關閉
  t('預設關閉', (await status()) === false);
  let r = await send(); t('關閉時不辨識', r.s === 422 && /沒有開放/.test(r.j.error) && seen.length === 0, JSON.stringify(r));
  const a = new Browser(); await a.go('/manage/'); await a.go('/manage/', { do: 'setup', code: setup, u: 'tester', pw: pass, pw2: pass }); await a.go('/manage/', { do: 'login', u: 'tester', pw: pass });
  const key = secretOf(a); await settle(); await a.go('/manage/', { do: 'otp_bind', code: code(key) });
  await a.go('/manage/?p=site'); t('後台有拍酒標辨識設定', a.has('拍酒標辨識（AI）') && a.has('name="label_on">') && a.has('還沒設定 Anthropic API 金鑰'), a.html);

  // 2. 後台設定：檢查與儲存
  const save = f => a.go('/manage/?p=site', { do: 'label_save', label_daily: '3', label_per: '2', label_model: 'claude-opus-5-6', ...f });
  await save({ label_daily: '0' }); t('每日上限 0 不儲存', a.has('每日張數上限要在 1～5000'), a.html);
  await save({ label_per: '999' }); t('每人上限太大不儲存', a.has('每人每日上限要在 1～100'), a.html);
  await save({ label_model: 'gpt-x' }); t('不認識的模型不儲存', a.has('模型選項不正確'), a.html);
  await save({ label_on: 'on' }); t('可以打開', a.has('已儲存拍酒標辨識設定') && a.has('name="label_on" checked'), a.html);
  t('沒有金鑰時仍然不能用', (await status()) === false && a.has('還沒設定 Anthropic API 金鑰'), a.html);
  t('操作紀錄有設定變更', sql("SELECT COUNT(*) FROM audit_log WHERE action = '修改拍酒標辨識設定'") === '1');
  config(DK + `\n  'anthropic_key' => '${KEY}',\n  'anthropic_base_url' => 'http://127.0.0.1:${AI_PORT}',`);
  t('有金鑰、打開後可以用', (await status()) === true);

  // 3. 辨識與比對
  r = await send(); t('辨識成功', r.s === 200 && r.j.read?.brand === '十四代', JSON.stringify(r));
  t('對到銘柄 144 且排第一', r.j.matches?.[0]?.byBrand === true && r.j.matches?.[0]?.id === 144 && r.j.matches[0].brewery === '高木酒造' && r.j.matches[0].area === '山形縣', JSON.stringify(r.j));
  t('同酒造的其他銘柄排在後面', r.j.matches?.some(m => m.id === 145) && !r.j.matches.some(m => m.id === 200), JSON.stringify(r.j));
  const p0 = seen.at(-2), q = seen.at(-1);
  t('先用 Haiku 判斷是否在收錄範圍', p0.body.model === 'claude-haiku-5-5' && !!p0.body.output_config?.format?.schema?.properties?.in_scope && p0.body.fallbacks === undefined, JSON.stringify(p0.body.model));
  t('正式辨識要求回傳酒的種類', JSON.stringify(q.body.output_config?.format?.schema?.properties?.kind?.enum) === JSON.stringify(['sake', 'craft_sake', 'liqueur', 'shochu', 'other']));
  t('送出的模型正確', q.body.model === 'claude-opus-5-6', JSON.stringify(q.body.model));
  t('照片以 base64 送出', q.body.messages[0].content[0].type === 'image' && q.body.messages[0].content[0].source.media_type === 'image/png' && q.body.messages[0].content[0].source.data === IMG.toString('base64'));
  t('使用結構化輸出與 low effort', q.body.output_config?.format?.type === 'json_schema' && q.body.output_config.effort === 'low', JSON.stringify(q.body.output_config));
  t('Opus 開啟官方備援', q.body.fallbacks === 'default' && /server-side-fallback-2026-07-01/.test(q.headers['anthropic-beta'] || ''), JSON.stringify([q.body.fallbacks, q.headers['anthropic-beta']]));
  t('API 金鑰放在標頭', q.headers.authorization === 'Bearer ' + KEY || q.headers['x-api-key'] === KEY);
  t('沒有存照片', sql("SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME LIKE '%photo%'") === '0');

  // 3b. 不在收錄範圍：Haiku 先擋下（不做正式辨識）、不扣每人張數
  pre = { in_scope: false, what: '山崎 12年 威士忌' }; let n0 = seen.length;
  r = await send(); t('威士忌由 Haiku 擋下、不做正式辨識', r.s === 200 && r.j.read.kind === 'other' && r.j.read.product === '山崎 12年 威士忌' && r.j.refunded === true && seen.length === n0 + 1, JSON.stringify(r));
  pre = { in_scope: true, what: '' }; reply = { kind: 'other', brand: '', brewery: '', prefecture: '', product: 'Lagavulin 16', grade: '', confidence: 'high' }; n0 = seen.length;
  r = await send(); t('Haiku 放行但正式辨識判定其他酒類：也不扣', r.s === 200 && r.j.read.kind === 'other' && r.j.refunded === true && r.j.matches.length === 0 && seen.length === n0 + 2, JSON.stringify(r));
  t('不在範圍的照片不扣每人張數、仍算全站', sql("SELECT n FROM label_usage WHERE who <> ''") === '1' && sql("SELECT n FROM label_usage WHERE who = ''") === '3');
  sql("UPDATE label_usage SET n = 1 WHERE who = ''");
  reply = { kind: 'sake', brand: '十四代', brewery: '高木酒造', prefecture: '山形県', product: '十四代 本丸', grade: '特別本醸造', confidence: 'high' };

  // 4. 張數上限：每人 2 張、全站 3 張（先佔名額再辨識）
  r = await send(); t('第 2 張可以', r.s === 200, JSON.stringify(r));
  const before = seen.length; r = await send(); t('每人每天上限', r.s === 422 && /每人每天 2 張/.test(r.j.error) && seen.length === before, JSON.stringify(r));
  await save({ label_on: 'on', label_per: '10' });
  r = await send(); t('全站第 3 張可以', r.s === 200, JSON.stringify(r));
  r = await send(); t('全站每日上限', r.s === 422 && /名額已經用完/.test(r.j.error), JSON.stringify(r));
  await a.go('/manage/?p=site'); t('後台顯示今天張數', a.has('今天已辨識 <b>4</b> 張'), a.html);
  t('只存雜湊，不存 IP', sql("SELECT COUNT(*) FROM label_usage WHERE who LIKE '%127.0.0.1%'") === '0' && sql("SELECT COUNT(*) FROM label_usage WHERE who <> '' AND CHAR_LENGTH(who) = 64") === '1');
  sql('DELETE FROM label_usage');

  // 5. 其他模型、不是酒標、錯誤處理
  await save({ label_on: 'on', label_per: '50', label_daily: '100', label_model: 'claude-haiku-5-5' });
  let n1 = seen.length; r = await send(); t('選 Haiku 時不再另外預先判斷', seen.length === n1 + 1);
  t('Haiku 不送備援參數', seen.at(-1).body.model === 'claude-haiku-5-5' && seen.at(-1).body.fallbacks === undefined && !/server-side-fallback/.test(seen.at(-1).headers['anthropic-beta'] || ''), JSON.stringify(seen.at(-1).body.fallbacks));
  reply = { kind: 'other', brand: '', brewery: '', prefecture: '', product: '', grade: '', confidence: 'low' };
  r = await send(); t('不是酒標時沒有比對結果', r.s === 200 && r.j.read.kind === 'other' && r.j.matches.length === 0, JSON.stringify(r));
  reply = { kind: 'liqueur', brand: '弥久', brewery: '高木酒造', prefecture: '山形県', product: '弥久 三年梅酒', grade: '', confidence: 'high' };
  r = await send(); t('梅酒算收錄範圍：沒有這款時列出同酒造的日本酒', r.s === 200 && r.j.read.kind === 'liqueur' && r.j.read.is_sake === true && !r.j.refunded && r.j.matches.length > 0 && r.j.matches.every(m => m.brewery.includes('高木') && !m.byBrand), JSON.stringify(r));
  reply = { kind: 'shochu', brand: '十四代', brewery: '高木酒造', prefecture: '山形県', product: '十四代 蘭引酒', grade: '', confidence: 'high' };
  r = await send(); t('燒酎只用酒造比對（不用銘柄名配到日本酒）', r.s === 200 && r.j.read.kind === 'shochu' && r.j.matches.length > 0 && r.j.matches.every(m => !m.byBrand), JSON.stringify(r));
  reply = { kind: 'sake', brand: '存在しない銘柄', brewery: '', prefecture: '', product: '', grade: '', confidence: 'medium' };
  r = await send(); t('沒有對應銘柄時回空清單', r.s === 200 && r.j.matches.length === 0, JSON.stringify(r));
  mode = 'refusal'; r = await send(); t('AI 拒絕時回友善訊息', r.s === 422 && /讀不出來/.test(r.j.error), JSON.stringify(r));
  mode = '429'; r = await send(); t('AI 太忙時回友善訊息', r.s === 422 && /過一分鐘/.test(r.j.error), JSON.stringify(r)); mode = 'ok';
  r = await send(IMG, { origin: 'https://evil.example' }); t('別的網站送來的照片不收', r.s === 403);
  r = await send(IMG, { origin: '' }); t('沒有來源的請求不收', r.s === 403);
  r = await send('not an image', { type: 'text/plain' }); t('不是照片的格式不收', r.s === 415);
  r = await send(Buffer.from('fake jpeg'), { type: 'image/jpeg' }); t('假的照片不收', r.s === 422 && /格式不對/.test(r.j.error), JSON.stringify(r));
  r = await send(png(100, 100)); t('太小的照片不收', r.s === 422 && /格式不對/.test(r.j.error), JSON.stringify(r));

  // 6. 關閉：立即生效
  await save({ label_daily: '100', label_per: '50' }); t('關掉後立即停止', (await status()) === false && (await send()).s === 422 && a.has('開關目前是關閉的'), a.html);
  srv.noWarnings();
} finally { srv.stop(); ai.close(); }
finish();
