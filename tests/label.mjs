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
sql("INSERT INTO areas VALUES (6, 0, 'Yamagata', '山形縣'), (5, 1, 'Akita', '秋田縣'); INSERT INTO breweries (id, seq, area_id, name, zh) VALUES (1, 0, 6, '高木酒造', '高木酒造'), (2, 1, 5, '新政酒造', '新政酒造')");
sql("INSERT INTO brands (id, seq, brewery_id, name, zh) VALUES (144, 0, 1, '十四代', '十四代'), (145, 1, 1, '朝日鷹', '朝日鷹'), (200, 2, 2, '新政', '新政')");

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

  // 5b. 命中酒款、對不準不硬猜、自動建待覆核草稿、羅馬拼音酒標
  sql("INSERT INTO sakes (id, seq, brand_id, name, notes, polish, abv) VALUES ('000144-001', 0, 144, '純米大吟釀 45', '', 45, '16'), ('000144-002', 1, 144, '純米大吟釀 39', '', 39, '16'), ('000144-003', 2, 144, '本丸', '', 55, '15')");
  const rd = (name, x = {}) => { reply = { kind: 'sake', brand: '十四代', brand_guess: '', brewery: '高木酒造', prefecture: '山形県', product: '十四代 ' + name, name, grade: '純米大吟醸', polish: '', abv: '', ml: '', rice: '', confidence: 'high', ...x }; };
  const sp = seen.at(-1).body.output_config.format.schema.properties, pr = seen.at(-1).body.messages[0].content.at(-1).text;
  t('辨識要求讀出銘柄以外的品名與規格', !!sp.name && !!sp.brand_guess && !!sp.polish && !!sp.abv && !!sp.rice);
  t('提示詞有讀標順序（銘柄是主鍵、英文大字是系列名、特定名稱不能當銘柄）', pr.includes('銘柄是主鍵') && pr.includes('系列名') && pr.includes('永遠不可以當成 brand') && pr.includes('神泉'), pr);
  rd('純米大吟醸 45', { polish: '45' }); r = await send(); t('銘柄＋品名＋規格吻合：直接命中酒款 45', r.j.sake?.id === '000144-001' && r.j.sake.brandId === 144 && !r.j.drafted && r.j.cands.length === 0, JSON.stringify(r.j));
  rd('純米大吟醸 45'); r = await send(); t('沒有規格可以核對：不直接命中，列候選且標最可能', r.j.sake === null && r.j.cands[0]?.id === '000144-001' && r.j.cands[0].best === true && r.j.cands[0].brewery === '高木酒造' && r.j.cands[0].brand === '十四代' && !r.j.drafted, JSON.stringify(r.j));
  rd('純米大吟醸 45', { polish: '50' }); r = await send(); t('規格對不上：不硬湊', r.j.sake === null && !r.j.cands.some(c => c.id === '000144-001'), JSON.stringify(r.j));
  rd('純米大吟醸 磨き三割九分', { abv: '16' }); r = await send(); t('「三割九分」對到 39，不會配到 45', r.j.sake?.id === '000144-002', JSON.stringify(r.j));
  rd('純米大吟醸 磨き三割九分', { abv: '15度以上16度未満' }); r = await send(); t('酒精度範圍有重疊也算吻合', r.j.sake?.id === '000144-002', JSON.stringify(r.j));
  sql("INSERT INTO sakes (id, seq, brand_id, name, notes, polish) VALUES ('000144-004', 3, 144, '山廢純米 雪', '', 60), ('000144-005', 4, 144, '山廢純米 雪 無濾過生原酒', '', 60)");
  rd('山廃純米 雪 精米歩合60% 720ml 2026', { polish: '60' }); r = await send(); t('酒標印的精米步合、容量、年份不影響命中', r.j.sake?.id === '000144-004', JSON.stringify(r.j));
  rd('山廃純米 雪 無濾過生原酒', { polish: '60' }); r = await send(); t('選最具體的那一支', r.j.sake?.id === '000144-005', JSON.stringify(r.j));
  rd('無濾過', { polish: '60' }); r = await send(); t('品名只有類型描述：不定單一酒款，只給候選', r.j.sake === null && r.j.cands.some(c => c.id === '000144-005') && r.j.cands.every(c => !c.best), JSON.stringify(r.j));
  sql("INSERT INTO sakes (id, seq, brand_id, name, notes) VALUES ('000144-006', 5, 144, '大吟釀', ''), ('000144-007', 6, 144, '純米大吟釀', '')");
  rd('大吟', { grade: '', confidence: 'medium' }); r = await send(); t('酒標簡寫「大吟」排第一的是大吟釀、不是純米大吟釀', r.j.sake === null && r.j.cands[0]?.id === '000144-006', JSON.stringify(r.j));
  rd('純大吟', { grade: '' }); r = await send(); t('簡寫「純大吟」排第一的是純米大吟釀', r.j.cands[0]?.id === '000144-007', JSON.stringify(r.j));
  sql("DELETE FROM sakes WHERE id IN ('000144-004', '000144-005', '000144-006', '000144-007')");
  rd('本丸', { grade: '特別本醸造', abv: '15' }); r = await send(); t('沒有數字的酒款也能命中', r.j.sake?.id === '000144-003', JSON.stringify(r.j));
  rd('純米大吟醸 45', { confidence: 'low', polish: '45' }); r = await send(); t('看不清楚時不猜酒款', r.j.sake === null && r.j.cands.length === 0 && !r.j.drafted, JSON.stringify(r.j));
  rd('純米大吟醸 4?', { name: '純米大吟醸' }); r = await send(); t('分不出 45 還是 39 時不硬猜', r.j.sake === null && r.j.matches[0].id === 144, JSON.stringify(r.j));
  t('分不出哪一支時不建草稿（讀到的字被已收錄的酒款包含）', !r.j.drafted && sql("SELECT COUNT(*) FROM sakes WHERE status = 'pending'") === '0', sql('SELECT id, name, status FROM sakes'));

  // 5c. 酒標辨識判斷準則的驗收案例（神泉 Seven、只有類型、只有背標、正面＋背標兩張）
  sql("INSERT INTO areas VALUES (17, 2, 'Ishikawa', '石川縣'); INSERT INTO breweries (id, seq, area_id, name, zh) VALUES (30, 2, 17, '東酒造', '東酒造'); INSERT INTO brands (id, seq, brewery_id, name, zh) VALUES (300, 3, 30, '神泉', '神泉')");
  sql("INSERT INTO sakes (id, seq, brand_id, name, notes, polish, abv) VALUES ('000300-001', 10, 300, 'SEVEN神泉 純米吟釀', '', 50, '15'), ('000300-002', 11, 300, '純米吟釀 旨口', '', 60, '15'), ('000300-003', 12, 300, '純米吟釀 BLUE LABEL', '', 60, '15')");
  const sk = x => { reply = { kind: 'sake', brand: '神泉', brand_guess: '', brewery: '東酒造', prefecture: '石川県', product: '神泉 Seven 純米吟醸', name: 'Seven 純米吟醸', grade: '純米吟醸', polish: '', abv: '', ml: '', rice: '', confidence: 'high', ...x }; };
  sk({ polish: '50' }); r = await send(); t('神泉 Seven：判出東酒造 神泉 Seven 純米吟醸', r.j.sake?.id === '000300-001', JSON.stringify(r.j));
  sk({}); r = await send(); t('神泉 Seven 沒讀到規格：最可能的候選是 Seven，不是其他純米吟醸', r.j.sake === null && r.j.cands[0]?.id === '000300-001' && r.j.cands[0].best && !r.j.drafted, JSON.stringify(r.j));
  sk({ brand: '純米吟醸', product: 'Seven 純米吟醸', polish: '50' }); r = await send(); t('特定名稱被當成銘柄時不採用（不給單一酒款，只用製造者＋規格給候選）', r.j.sake === null && r.j.read.brand === '' && r.j.cands.some(c => c.id === '000300-001'), JSON.stringify(r.j));
  reply = { kind: 'sake', brand: '', brand_guess: '', brewery: '', prefecture: '', product: '純米大吟醸', name: '純米大吟醸', grade: '純米大吟醸', polish: '', abv: '', ml: '', rice: '', confidence: 'high' };
  r = await send(); t('只拍到「純米大吟醸」：不給任何酒款', r.s === 200 && r.j.sake === null && r.j.cands.length === 0 && !r.j.drafted, JSON.stringify(r.j));
  reply = { kind: 'sake', brand: '', brand_guess: '', brewery: '東酒造', prefecture: '石川県', product: '', name: '', grade: '純米吟醸', polish: '50', abv: '15', ml: '720', rice: '', confidence: 'high' };
  r = await send(); t('只有背標：用製造者＋規格反查，只給候選', r.j.sake === null && r.j.cands[0]?.id === '000300-001' && r.j.cands[0].specs.includes('精米步合'), JSON.stringify(r.j));
  sk({ polish: '50' }); const fd = new FormData(); fd.append('front', new Blob([IMG], { type: 'image/png' }), 'f.png'); fd.append('back', new Blob([IMG], { type: 'image/png' }), 'b.png');
  const r2 = await fetch(URL0 + '/form/label.php', { method: 'POST', body: fd, headers: { origin: URL0 } }); r = { s: r2.status, j: await r2.json() };
  const imgs = seen.at(-1).body.messages[0].content.filter(c => c.type === 'image').length;
  t('正面＋背標兩張一起送：AI 收到兩張、命中酒款', r.s === 200 && r.j.photos === 2 && imgs === 2 && r.j.sake?.id === '000300-001', JSON.stringify(r) + ' imgs=' + imgs);
  sql("DELETE FROM sakes WHERE brand_id = 300");
  rd('龍泉 純米大吟醸', { grade: '' }); r = await send(); t('沒收錄的酒款自動建待覆核草稿', r.j.drafted === true && sql("SELECT CONCAT(name, '|', status, '|', seen) FROM sakes WHERE status = 'pending'") === '龍泉 純米大吟釀|pending|1', sql('SELECT id, name, status, seen FROM sakes'));
  r = await send(); t('同一支只加被拍次數', r.j.drafted === true && sql("SELECT COUNT(*) FROM sakes WHERE status = 'pending'") === '1' && sql("SELECT seen FROM sakes WHERE status = 'pending'") === '2');
  rd('雪月花', { confidence: 'medium' }); r = await send(); t('讀得不夠清楚時不建草稿', !r.j.drafted && sql("SELECT COUNT(*) FROM sakes WHERE status = 'pending'") === '1', JSON.stringify(r.j));
  const draft = sql("SELECT id FROM sakes WHERE status = 'pending'");
  rd('龍泉 純米大吟醸', { grade: '' }); r = await send(); t('待覆核的草稿不會被當成命中', r.j.sake === null, JSON.stringify(r.j.sake));
  await a.go('/manage/?p=data&e=sakes'); t('後台列表標出待覆核', a.has('被拍 3 次') && a.has('dot pend') && /草稿待審 <b>[1-9]/.test(a.html), a.html);
  await a.go('/manage/?p=data&e=sakes&id=' + draft); t('草稿頁有准許上架按鈕', a.has('value="sake_approve"') && a.has('還沒上架'), a.html);
  await a.go('/manage/?p=data&e=sakes&id=' + draft, { do: 'sake_approve', id: draft });
  t('准許上架', sql(`SELECT status FROM sakes WHERE id = '${draft}'`) === 'live' && sql("SELECT COUNT(*) FROM audit_log WHERE action = '准許上架酒款'") === '1', a.html);
  rd('龍泉 純米大吟醸', { grade: '' }); r = await send(); t('上架後就會出現在候選第一（草稿沒有規格可核對）', r.j.cands[0]?.id === draft && r.j.cands[0].best, JSON.stringify(r.j));
  reply = { kind: 'sake', brand: 'ASAHITAKA', brand_guess: '朝日鷹', brewery: '', prefecture: '', product: 'ASAHITAKA', name: '', grade: '', confidence: 'high' };
  r = await send(); t('羅馬拼音酒標用推測的日文寫法比對', r.j.matches?.[0]?.id === 145 && r.j.read.brand === '朝日鷹' && r.j.read.guessed === true, JSON.stringify(r.j));
  reply = { kind: 'sake', brand: '十四代', brand_guess: '朝日鷹', brewery: '', prefecture: '', product: '十四代', name: '', grade: '', confidence: 'high' };
  r = await send(); t('酒標已對到時不用推測', r.j.matches?.[0]?.id === 144 && !r.j.read.guessed, JSON.stringify(r.j));

  // 5c. 只讀到銘柄名 → 提示再拍；拍酒標紀錄
  reply = { kind: 'sake', brand: '十四代', brand_guess: '', brewery: '', prefecture: '', product: '十四代', name: '', grade: '', confidence: 'high' };
  r = await send(); t('只讀到銘柄名時提示再拍瓶頸或背標', r.j.needName === true && r.j.sake === null && !r.j.drafted, JSON.stringify(r.j));
  t('只讀到銘柄：標記 item_unknown（前台列出這個銘柄的酒款當候選）', r.j.item_unknown === true, JSON.stringify(r.j));
  rd('純米大吟醸 45', { polish: '45' }); r = await send(); t('讀到品名時不提示', !r.j.needName, JSON.stringify(r.j));
  t('直接對到酒款時不標 item_unknown', r.j.sake && r.j.item_unknown === false, JSON.stringify(r.j));
  t('有拍酒標紀錄', +sql('SELECT COUNT(*) FROM label_log') > 10 && sql("SELECT result FROM label_log ORDER BY id DESC LIMIT 1") === 'sake' && sql("SELECT result FROM label_log ORDER BY id DESC LIMIT 1 OFFSET 1") === 'brand_only');
  t('紀錄有建草稿與不在範圍', sql("SELECT COUNT(*) FROM label_log WHERE result = 'draft'") === '3' && +sql("SELECT COUNT(*) FROM label_log WHERE result = 'other'") >= 2);
  t('紀錄不記是誰', sql("SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'label_log' AND COLUMN_NAME IN ('who', 'ip', 'user')") === '0');
  await a.go('/manage/?p=labellog'); t('後台拍酒標紀錄頁', a.has('最近 30 天') && a.has('命中酒款') && a.has('只讀到銘柄名（已提示再拍）') && a.has('最常被拍的銘柄') && a.has('十四代（144）'), a.html);
  sql("INSERT INTO label_log (at, src, kind, brand, name, confidence, result) VALUES (NOW(), 'web', 'sake', '<b>x</b>', '', 'high', 'none')");
  await a.go('/manage/?p=labellog'); t('紀錄內容有跳脫', a.has('&lt;b&gt;x&lt;/b&gt;') && !a.has('<b>x</b>'));

  // 6. 關閉：立即生效
  await save({ label_daily: '100', label_per: '50' }); t('關掉後立即停止', (await status()) === false && (await send()).s === 422 && a.has('開關目前是關閉的'), a.html);
  srv.noWarnings();
} finally { srv.stop(); ai.close(); }
finish();
