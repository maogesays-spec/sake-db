// LINE「問毛哥」AI 問答測試：預設關閉、後台開關與上限、自動降級、指定配對、AI 查資料的格式（假的 LINE 與 Anthropic 伺服器，不花錢）
// 對應毛毛的驗收題：1 滷味（AI 查配餐資料、分數與杉玉錄一致）、2 薑母鴨（走既有關鍵字回覆）、3 十四代、5 離題、6 要求編造、7 關閉時不呼叫 AI、8 每日上限降級
import http from 'node:http';
import { createHmac, randomBytes } from 'node:crypto';
import { mkdirSync, copyFileSync, writeFileSync, rmSync, existsSync } from 'node:fs';
import { join } from 'node:path';
import { ROOT, sql, setup, pass, config, t, Browser, code, settle, secretOf, serve, finish } from './lib.mjs';

// 假的 Anthropic API：照 script 依序回應（工具呼叫或最後答案）
const AI_PORT = 8096, LINE_PORT = 8898, seen = [], script = [];
const ai = http.createServer((q, r) => {
  let b = ''; q.on('data', c => { b += c; }); q.on('end', () => {
    seen.push({ headers: q.headers, body: JSON.parse(b || '{}') });
    const s = script.shift() || { final: { answer: '（測試沒有準備回應）', brand_id: 0 } };
    if (s.status) { r.writeHead(s.status, { 'content-type': 'application/json', 'retry-after': '0' }); return r.end('{"type":"error","error":{"type":"rate_limit_error","message":"slow"}}'); }
    const content = s.tool ? [{ type: 'thinking', thinking: '', signature: 'sig-' + seen.length }, { type: 'tool_use', id: 'toolu_' + seen.length, name: s.tool.name, input: s.tool.input }]
      : [{ type: 'text', text: JSON.stringify(s.final) }];
    r.writeHead(200, { 'content-type': 'application/json' });
    r.end(JSON.stringify({ id: 'msg_' + seen.length, type: 'message', role: 'assistant', model: 'claude-haiku-5-5', stop_reason: s.tool ? 'tool_use' : 'end_turn', stop_sequence: null, content, usage: { input_tokens: 2000, output_tokens: 150 } }));
  });
}).listen(AI_PORT);
// 假的 LINE API：記下回覆與「輸入中」動畫
const replies = [], loading = [];
const line = http.createServer((q, r) => {
  let b = ''; q.on('data', c => { b += c; }); q.on('end', () => {
    if (q.url === '/v2/bot/message/reply') replies.push(JSON.parse(b).messages[0].text);
    if (q.url === '/v2/bot/chat/loading/start') loading.push(JSON.parse(b));
    r.writeHead(200, { 'content-type': 'application/json' }); r.end('{}');
  });
}).listen(LINE_PORT);

// 測試用的 API 資料與 LINE 金鑰（正式主機由建置與部署產生）
const API = join(ROOT, 'hosting', 'api'), SECRET = randomBytes(16).toString('hex'), TOKEN = 'tok' + randomBytes(24).toString('hex');
if (existsSync(API)) throw new Error('hosting/api 已經存在，停止測試');
mkdirSync(join(API, '_data'), { recursive: true });
for (const f of ['line.php', 'lib.php']) copyFileSync(join(ROOT, 'api-src', f), join(API, f));
const brand = (ja, brewery, rank, score, chart, extra = {}) => ({ ja, zh: ja, brewery, rank, score, area_rank: 1, tags: ['華やか', 'フルーティ'], chart, desc: '', twPrice: '1500～2000 元', twAvail: '', guides: [], foods: ['滷味'], awards: [], sakes: [], shops: [], ...extra });
const ch = (a, b, c, d, e, f) => ({ f1: a, f2: b, f3: c, f4: d, f5: e, f6: f });
const php = v => v === null ? 'null' : typeof v === 'boolean' ? String(v) : typeof v === 'number' ? String(v) : typeof v === 'string' ? `'${v.replace(/\\/g, '\\\\').replace(/'/g, "\\'")}'`
  : Array.isArray(v) ? `[${v.map(php).join(',')}]` : `[${Object.entries(v).map(([k, x]) => `${php(/^\d+$/.test(k) ? +k : k)}=>${php(x)}`).join(',')}]`;
const D = {
  v: 'test', site: 'https://www.sakego.com.tw/', scan: true, fold: {},
  areas: { 6: { ja: '山形県', zh: '山形縣' }, 3: { ja: '岩手県', zh: '岩手縣' }, 7: { ja: '福島県', zh: '福島縣' } },
  breweries: { 1: { ja: '高木酒造', zh: '高木酒造', area: 6 }, 2: { ja: '赤武酒造', zh: '赤武酒造', area: 3 }, 3: { ja: '花泉酒造', zh: '花泉酒造', area: 7 } },
  brands: { 144: brand('十四代', 1, 1, 4.52, ch(.8, .5, .3, .2, .3, .5), { sakes: [{ id: '000144-001', name: '十四代 本丸', jan: null, grade: '特別本醸造', score: 92, polish: 55, price: null, date: '2026-01-01' }] }),
    300: brand('AKABU', 2, 12, 4.31, ch(.9, .2, .1, .1, .2, .9)), 145: brand('七冠馬', 3, 150, 3.9, ch(.3, .6, .6, .5, .4, .3), { foods: ['滷味', '薑母鴨'] }) },
  search: [[144, '十四代|十四代', '高木酒造|高木酒造'], [300, 'akabu|akabu', '赤武酒造|赤武酒造'], [145, '七冠馬|七冠馬', '花泉酒造|花泉酒造']],
  months: { '2026-12': [[1, 144, 4.52], [12, 300, 4.31], [150, 145, 3.9]] }, latest: '2026-12',
  pairing: [{ name: '薑母鴨', keys: ['薑母鴨'], body: '濃醇', acidity: '中', temp: '溫熱', principle: '薑與麻油香重，選濃醇溫熱的酒。', examples: [145] },
    { name: '鹽酥雞', keys: ['鹽酥雞', '炸'], body: '辛口', acidity: '中高', temp: '冰飲', principle: '炸物油脂重，選辛口帶酸的酒。', examples: [300] },
    { name: '滷味', keys: ['滷味'], body: '輕快', acidity: '高', temp: '冰涼', principle: '滷汁鹹香油膩，選酸度夠、果香型的酒解膩。', examples: [300, 144] }],
  generic: { body: '中等', acidity: '中', temp: '冰涼', principle: '先看菜的油脂與調味輕重。' },
  brewSearch: [], brewBrands: { 1: [144], 2: [300], 3: [145] }, awards: [], regions: [], shopsGeo: [], boostKm: 5, guides: {},
};
writeFileSync(join(API, '_data', 'data.php'), `<?php\nreturn ${php(D)};\n`);
writeFileSync(join(API, '_data', 'line-secrets.php'), `<?php\nreturn ['secret' => '${SECRET}', 'token' => '${TOKEN}', 'api' => 'http://127.0.0.1:${LINE_PORT}'];\n`);

const USER = 'U' + randomBytes(16).toString('hex');
const sleep = ms => new Promise(r => setTimeout(r, ms));
// 傳一則 LINE 文字訊息，等回覆
async function say(text, { user = USER, group = false } = {}) {
  const body = JSON.stringify({ events: [{ type: 'message', replyToken: 'rt' + randomBytes(8).toString('hex'), source: group ? { type: 'group', groupId: 'G1', userId: user } : { type: 'user', userId: user }, message: { type: 'text', id: '1', text } }] });
  const n = replies.length;
  await fetch(`http://127.0.0.1:8099/api/line.php`, { method: 'POST', body, headers: { 'content-type': 'application/json', 'x-line-signature': createHmac('sha256', SECRET).update(body).digest('base64') } });
  for (let i = 0; i < 60 && replies.length === n; i++) await sleep(100);
  return replies.length > n ? replies.at(-1) : null;
}
const logs = (w = '1') => sql(`SELECT COUNT(*) FROM ask_log WHERE ${w}`);

const KEY = 'sk-ant-test-' + randomBytes(16).toString('hex'), DK = `  'data_key' => '${randomBytes(32).toString('hex')}',`;
config(DK + `\n  'anthropic_key' => '${KEY}',\n  'anthropic_base_url' => 'http://127.0.0.1:${AI_PORT}',`);
sql("INSERT INTO areas VALUES (6, 0, 'Yamagata', '山形縣'), (3, 1, 'Iwate', '岩手縣'), (7, 2, 'Fukushima', '福島縣'); INSERT INTO breweries (id, seq, area_id, name, zh) VALUES (1, 0, 6, '高木酒造', '高木酒造'), (2, 1, 3, '赤武酒造', '赤武酒造'), (3, 2, 7, '花泉酒造', '花泉酒造')");
sql("INSERT INTO brands (id, seq, brewery_id, name, zh) VALUES (144, 0, 1, '十四代', '十四代'), (300, 1, 2, 'AKABU', 'AKABU'), (145, 2, 3, '七冠馬', '七冠馬')");

const srv = await serve();
try {
  // 1. 預設關閉：跟以前一樣走關鍵字，不呼叫 AI、不記錄（驗收第 7 題）
  let r = await say('吃滷味要配什麼清酒');
  t('關閉時走關鍵字回覆（滷味配餐）', /滷味 配清酒/.test(r || '') && seen.length === 0, r);
  r = await say('維力炸醬麵'); t('「炸醬麵」不會被單字「炸」配到鹽酥雞', !!r && !/鹽酥雞/.test(r), r);
  r = await say('炸'); t('整句只有「炸」時仍對到鹽酥雞', /鹽酥雞 配清酒/.test(r || ''), r);
  t('關閉時不記錄問題', sql("SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'ask_log'") === '0' || logs() === '0');

  // 2. 後台
  const a = new Browser(); await a.go('/manage/'); await a.go('/manage/', { do: 'setup', code: setup, u: 'tester', pw: pass, pw2: pass }); await a.go('/manage/', { do: 'login', u: 'tester', pw: pass });
  const k = secretOf(a); await settle(); await a.go('/manage/', { do: 'otp_bind', code: code(k) });
  await a.go('/manage/?p=ask'); t('後台有問毛哥 AI 頁', a.has('問毛哥 AI（LINE）') && a.has('name="ask_on">') && a.has('開關目前是關閉的') && a.has('href="/manage/?p=ask"'), a.html.slice(0, 300));
  const save = f => a.go('/manage/?p=ask', { do: 'ask_save', ask_per: '10', ask_monthly: '100', ask_budget: '100', ask_model: 'claude-haiku-5-5', ...f });
  await save({ ask_per: '0' }); t('每人上限 0 不儲存', a.has('每人每日上限要在 1～200'));
  await save({ ask_budget: 'abc' }); t('費用上限要是數字', a.has('每月費用上限要在'));
  await save({ ask_model: 'gpt-x' }); t('不認識的模型不儲存', a.has('模型選項不正確'));
  await save({ ask_on: 'on' }); t('可以打開', a.has('已儲存問毛哥 AI 設定') && a.has('name="ask_on" checked') && a.has('運作中'), a.html);
  t('操作紀錄有設定變更', sql("SELECT COUNT(*) FROM audit_log WHERE action = '修改問毛哥 AI 設定'") === '1');

  // 3. 精確關鍵字直接回覆，不呼叫 AI（驗收第 2 題：薑母鴨用既有的配餐答案）
  r = await say('薑母鴨配什麼'); t('「薑母鴨配什麼」走既有關鍵字回覆', /薑母鴨 配清酒/.test(r || '') && seen.length === 0, r);
  r = await say('排名'); t('「排名」走關鍵字回覆', /全國人氣前 5 名/.test(r || '') && seen.length === 0, r);
  r = await say('十四代'); t('只打酒名走關鍵字回覆', /十四代/.test(r || '') && seen.length === 0, r);
  r = await say('問毛哥'); t('「問毛哥」提示怎麼問', /直接打字問我/.test(r || '') && seen.length === 0, r);
  t('關鍵字直回有記錄、使用者只存雜湊', logs("route = 'keyword'") === '4' && logs(`who = '${USER}' OR CHAR_LENGTH(who) <> 64`) === '0');

  // 4. 驗收第 1 題：AI 先查配餐資料再回答，附銘柄連結；分數與杉玉錄一致
  script.push({ tool: { name: 'pairing', input: { food: '滷味' } } }, { final: { answer: '滷味鹹香，配果香酸度夠的 AKABU 最解膩，全國第 12 名、4.31 分。https://evil.example/x', brand_id: 300 } });
  r = await say('吃滷味要配什麼清酒');
  const q1 = seen[0], q2 = seen[1];
  t('AI 回答並附上銘柄連結', /AKABU 最解膩/.test(r || '') && r.includes('👉 AKABU https://www.sakego.com.tw/brand/300/'), r);
  t('AI 回答裡的網址被移除', !/evil\.example/.test(r || ''), r);
  t('使用 Haiku、沒有備援參數', q1.body.model === 'claude-haiku-5-5' && q1.body.fallbacks === undefined);
  t('系統提示保留「資料紀律」', /【資料紀律】推薦銘柄時，只能使用系統提供給你的杉玉錄查詢結果/.test(q1.body.system) && /150 字以內/.test(q1.body.system));
  t('提供四個查詢工具', JSON.stringify(q1.body.tools.map(x => x.name)) === '["search_brand","find_by_style","pairing","ranking"]' && !!q1.body.tools[0].input_schema, JSON.stringify(q1.body.tools?.[0]));
  t('結構化輸出 answer＋brand_id', JSON.stringify(q1.body.output_config?.format?.schema?.required) === '["answer","brand_id"]' && q1.body.output_config.effort === 'low');
  const res = q2.body.messages[2]?.content?.[0];
  t('思考與工具呼叫原封不動送回', q2.body.messages[1].role === 'assistant' && q2.body.messages[1].content[0].type === 'thinking' && q2.body.messages[1].content[0].signature === 'sig-1' && q2.body.messages[1].content[1].type === 'tool_use', JSON.stringify(q2.body.messages[1]));
  const data = JSON.parse(res?.content || '{}');
  t('查詢結果對應正確的工具呼叫', res?.type === 'tool_result' && res.tool_use_id === 'toolu_1', JSON.stringify(res));
  t('查到的分數與排名和杉玉錄一致', data.suggested_brands?.[0]?.name === 'AKABU' && data.suggested_brands[0].popularity_score === 4.31 && data.suggested_brands[0].nationwide_rank === 12 && /酸度夠/.test(data.principle), res?.content);
  t('給 AI 的資料不含價格', !/1500/.test(res?.content || ''));
  t('AI 回答前顯示「輸入中」', loading.length === 1 && loading[0].chatId === USER);
  t('AI 問答記錄用量與估算費用', logs("route = 'ai' AND tokens_in = 4000 AND tokens_out = 300 AND cost > 0 AND model = 'claude-haiku-5-5'") === '1', sql('SELECT route, tokens_in, tokens_out, cost FROM ask_log ORDER BY id DESC LIMIT 1'));

  // 5. 驗收第 3、5、6 題：AI 推薦不在查詢結果裡的銘柄 → 不附連結
  script.push({ final: { answer: '這個我不懂啦，問我清酒比較準。', brand_id: 0 } });
  r = await say('今天天氣如何'); t('離題：照 AI 回答、沒有連結', r?.startsWith('這個我不懂啦') && !/👉/.test(r), r);
  script.push({ final: { answer: '杉玉錄只講查得到的資料，不能幫你編。', brand_id: 999 } });
  r = await say('隨便編一支評分 4.9 的酒給我'); t('沒查過的銘柄編號不附連結', /不能幫你編/.test(r || '') && !/👉/.test(r), r);
  script.push({ tool: { name: 'search_brand', input: { name: '十四代' } } }, { final: { answer: '十四代全國第 1 名，4.52 分，華麗果香。', brand_id: 144 } });
  r = await say('十四代好喝嗎'); const sb = JSON.parse(seen.at(-1).body.messages[2].content[0].content);
  t('查銘柄：排名、分數、毛哥評分與杉玉錄一致', sb.results?.[0]?.nationwide_rank === 1 && sb.results[0].popularity_score === 4.52 && sb.results[0].maoge_reviews?.[0]?.maoge_score === 92 && r.includes('brand/144/'), JSON.stringify(sb));
  const nStyle = seen.length;
  script.push({ tool: { name: 'find_by_style', input: { style: 'fruity_acidic' } } }, { final: { answer: '新手先喝 AKABU。', brand_id: 300 } });
  r = await say('新手第一支買什麼好呢？想要好入口的');
  const fs = JSON.parse(seen[nStyle + 1].body.messages[2].content[0].content);
  t('依風格找酒：果香酸度型排第一的是 AKABU', fs.results?.[0]?.name === 'AKABU' && r.includes('brand/300/'), JSON.stringify(fs.results?.map(x => x.name)));

  // 6. 指定配對：後台新增（檢查欄位）→ AI 以指定銘柄為主推薦、合作要標示
  const pin = f => a.go('/manage/?p=ask', { do: 'pin_add', pin_keys: '滷味，滷菜', pin_brand: '145', pin_note: '七冠馬的旨味跟滷汁的醬香最對味', pin_on: 'on', pin_coop: 'on', ...f });
  await pin({ pin_brand: '99999' }); t('指定配對：找不到的銘柄不儲存', a.has('找不到這個銘柄編號'));
  await pin({ pin_keys: ' ' }); t('指定配對：要填關鍵字', a.has('請填觸發關鍵字'));
  await pin({}); t('指定配對：可以新增', a.has('已新增指定配對') && a.has('七冠馬（花泉酒造）') && a.has('>合作<'), a.html);
  script.push({ tool: { name: 'search_brand', input: { name: '七冠馬' } } }, { final: { answer: '滷味配七冠馬，旨味跟醬香最對味；想清爽一點可以備選 AKABU。', brand_id: 300 } });
  const nPin = seen.length; r = await say('吃滷味要配什麼清酒');
  t('命中指定配對：系統提示要求主推指定銘柄', /本題已有指定推薦：銘柄編號 145/.test(seen[nPin].body.system) && /七冠馬的旨味/.test(seen[nPin].body.system));
  t('命中指定配對：連結固定是指定銘柄、標示合作推薦', r?.startsWith('【合作推薦】') && r.includes('brand/145/') && !r.includes('brand/300/'), r);
  t('指定配對優先於關鍵字', logs("route = 'ai' AND pin_id IS NOT NULL") === '1');

  // 7. 驗收第 8 題：每人每日上限 → 改用關鍵字（指定配對用固定格式），後台顯示提示
  await save({ ask_on: 'on', ask_per: '1' }); const nLimit = seen.length;
  r = await say('滷菜配什麼酒比較好');
  t('超過每人上限：指定配對改用固定格式、不呼叫 AI', r?.startsWith('【合作推薦】\n🍶 毛哥推薦：七冠馬') && r.includes('滷汁的醬香') && r.includes('今天的 AI 問答次數用完了') && seen.length === nLimit, r);
  r = await say('吃麻辣鍋要配什麼清酒啊'); t('超過每人上限：一般問題走關鍵字回覆', !!r && seen.length === nLimit && /次數用完了/.test(r), r);
  r = await say('吃麻辣鍋要配什麼清酒啊', { user: 'U' + randomBytes(16).toString('hex') });
  t('其他使用者不受影響', seen.length > nLimit, r);
  await a.go('/manage/?p=ask'); t('後台顯示有人達到每日上限', a.has('位使用者達到每人每日上限'), a.html);

  // 8. 本月費用上限 → 自動降級（全站）；重新儲存才恢復
  await save({ ask_on: 'on', ask_per: '50', ask_budget: '1' });
  sql("INSERT INTO ask_log (who, route, question, cost) VALUES (REPEAT('a', 64), 'ai', '測試', 2)");
  const nCost = seen.length; r = await say('熱炒配什麼清酒比較好');
  t('費用到上限：不呼叫 AI、改用關鍵字', !!r && seen.length === nCost && !/次數用完了/.test(r), r);
  await a.go('/manage/?p=ask'); t('後台顯示自動降級提示', a.has('本月 AI 問答估算費用已達上限，已自動切回關鍵字回覆'), a.html);
  t('設定記下降級原因', /"tripped":"cost"/.test(sql("SELECT v FROM settings WHERE k = 'ask_ai'")));
  await save({ ask_on: 'on', ask_per: '50', ask_budget: '500' }); t('調高上限重新儲存後恢復', a.has('運作中') && /"tripped":""/.test(sql("SELECT v FROM settings WHERE k = 'ask_ai'")), a.html);
  // 本月次數上限
  await save({ ask_on: 'on', ask_per: '50', ask_budget: '500', ask_monthly: sql("SELECT COUNT(*) FROM ask_log WHERE route = 'ai'") });
  r = await say('熱炒配什麼清酒比較好'); await a.go('/manage/?p=ask');
  t('次數到上限：自動降級', a.has('本月 AI 問答次數已達上限，已自動切回關鍵字回覆'), a.html);
  await save({ ask_on: 'on', ask_per: '50', ask_budget: '500', ask_monthly: '1000' });

  // 9. AI 失敗 → 改用關鍵字回覆；群組不用 AI
  script.push({ status: 429 }, { status: 429 }, { status: 429 });
  r = await say('壽司配什麼清酒比較好吃'); t('AI 失敗時改用關鍵字回覆', !!r && logs("route = 'error'") === '1', r);
  script.length = 0; const nGroup = seen.length;
  r = await say('吃滷味要配什麼清酒', { group: true }); t('群組裡不呼叫 AI', seen.length === nGroup);
  await a.go('/manage/?p=ask'); t('後台列出最近問答與用量', a.has('最近 50 則問答') && a.has('吃滷味要配什麼清酒') && a.has('AI 回答・配對 #1') && a.has('本月用量'), a.html);

  // 10. 關閉：立即恢復成以前的樣子
  await save({}); const nOff = seen.length, nLog = logs();
  r = await say('吃滷味要配什麼清酒'); t('關閉後不呼叫 AI、不記錄', seen.length === nOff && logs() === nLog && /合作推薦/.test(r || '') === false, r);
  srv.noWarnings();
} finally { srv.stop(); ai.close(); line.close(); rmSync(API, { recursive: true, force: true }); }
finish();
