// 後台「拍照建檔」測試：要登入與 CSRF、送給 AI 的格式（假的 Anthropic 伺服器，不花錢）、欄位整理、條碼檢查、銘柄比對、簡易描述
import http from 'node:http';
import { randomBytes } from 'node:crypto';
import { deflateSync } from 'node:zlib';
import { sql, setup, pass, config, t, Browser, URL0, code, settle, secretOf, serve, finish } from './lib.mjs';

const AI_PORT = 8095, seen = [];
let read = { kind: 'sake', brand: '十四代', brewery: '高木酒造株式会社', prefecture: '山形県', name: '十四代 本丸 秘伝玉返し', grade: '特別本醸造', polish: '55%', abv: '15度', ml: '1.8L→1800', rice: '山田錦', smv: '+2', acidity: '1.3', jan: '4901234567894', confidence: 'high' };
let summary = { summary: '米香飽滿、甜而不膩的一支。' };
http.createServer((q, r) => {
  let b = ''; q.on('data', c => { b += c; }); q.on('end', () => {
    const body = b ? JSON.parse(b) : null; seen.push(body);
    const isSum = !!body?.output_config?.format?.schema?.properties?.summary;
    r.writeHead(200, { 'content-type': 'application/json' });
    r.end(JSON.stringify({ id: 'msg_test', type: 'message', role: 'assistant', model: body?.model, stop_reason: 'end_turn', stop_sequence: null,
      content: [{ type: 'text', text: JSON.stringify(isSum ? summary : read) }], usage: { input_tokens: 3000, output_tokens: 120 } }));
  });
}).listen(AI_PORT);

function png(w = 300, h = 300) {
  const crc = b => { let c, x = ~0; for (const v of b) { c = (x ^ v) & 0xff; for (let k = 0; k < 8; k++) c = c & 1 ? 0xedb88320 ^ (c >>> 1) : c >>> 1; x = (x >>> 8) ^ c; } return ~x >>> 0; };
  const chunk = (type, data) => { const len = Buffer.alloc(4); len.writeUInt32BE(data.length); const td = Buffer.concat([Buffer.from(type), data]); const c = Buffer.alloc(4); c.writeUInt32BE(crc(td)); return Buffer.concat([len, td, c]); };
  const ihdr = Buffer.alloc(13); ihdr.writeUInt32BE(w, 0); ihdr.writeUInt32BE(h, 4); ihdr[8] = 8; ihdr[9] = 2;
  const raw = Buffer.alloc((w * 3 + 1) * h); for (let y = 0; y < h; y++) for (let x = 0; x < w; x++) raw.set([200, 180, 140], y * (w * 3 + 1) + 1 + x * 3);
  return Buffer.concat([Buffer.from([0x89, 0x50, 0x4e, 0x47, 0x0d, 0x0a, 0x1a, 0x0a]), chunk('IHDR', ihdr), chunk('IDAT', deflateSync(raw)), chunk('IEND', Buffer.alloc(0))]);
}
const IMG = png();
const KEY = 'sk-ant-test-' + randomBytes(16).toString('hex');
config(`  'data_key' => '${randomBytes(32).toString('hex')}',\n  'anthropic_key' => '${KEY}',\n  'anthropic_base_url' => 'http://127.0.0.1:${AI_PORT}',`);
sql("INSERT INTO areas VALUES (6, 0, 'Yamagata', '山形縣'); INSERT INTO breweries (id, seq, area_id, name, zh) VALUES (1, 0, 6, '高木酒造', '高木酒造')");
sql("INSERT INTO brands (id, seq, brewery_id, name, zh) VALUES (144, 0, 1, '十四代', '十四代'), (145, 1, 1, '朝日鷹', '朝日鷹')");
sql("INSERT INTO flavor_tags VALUES (1, 0, 'フルーティ', '果香'); INSERT INTO brand_flavor_tags VALUES (144, 0, 1); INSERT INTO flavor_charts VALUES (144, 0, 0.6, 0.5, 0.3, 0.4, 0.2, 0.5)");

const srv = await serve();
try {
  const a = new Browser(); await a.go('/manage/'); await a.go('/manage/', { do: 'setup', code: setup, u: 'tester', pw: pass, pw2: pass }); await a.go('/manage/', { do: 'login', u: 'tester', pw: pass });
  const key = secretOf(a); await settle(); await a.go('/manage/', { do: 'otp_bind', code: code(key) });
  await a.go('/manage/?p=data&e=sakes&id=new');
  t('酒款表單載入拍照建檔程式', a.has('admin.js'), a.html);
  const cookie = () => [...a.jar].map(x => x.join('=')).join('; ');
  const call = async (fields, files = { front: IMG }, { csrf = a.csrf(), jar = true } = {}) => {
    const fd = new FormData(); fd.append('csrf', csrf); for (const [k, v] of Object.entries(fields)) fd.append(k, v);
    for (const [k, v] of Object.entries(files)) fd.append(k, new Blob([v], { type: 'image/png' }), k + '.png');
    const r = await fetch(URL0 + '/manage/?p=sake_read', { method: 'POST', body: fd, redirect: 'manual', headers: jar ? { cookie: cookie() } : {} });
    const text = await r.text(); let j = null; try { j = JSON.parse(text); } catch {} return { s: r.status, j, text };
  };

  // 1. 安全
  let r = await call({ do: 'read' }, { front: IMG }, { jar: false }); t('沒登入不能用', !r.j?.read && seen.length === 0, r.text.slice(0, 200));
  r = await call({ do: 'read' }, { front: IMG }, { csrf: 'bad' }); t('CSRF 不對會擋下', r.s === 403 && seen.length === 0, r.text.slice(0, 200));
  r = await fetch(URL0 + '/manage/?p=sake_read', { headers: { cookie: cookie() } }); t('GET 不能用', r.status === 405);

  // 2. 讀酒標
  r = await call({ do: 'read' }, { front: IMG, back: IMG });
  const x = r.j?.read, req = seen.at(-1);
  t('讀取成功', r.s === 200 && x, r.text.slice(0, 300));
  t('預設用 Haiku', req?.model === 'claude-haiku-5-5' && !req.fallbacks, JSON.stringify(req?.model));
  t('正面、背面兩張都送出', req?.messages?.[0]?.content?.filter(c => c.type === 'image').length === 2, JSON.stringify(req?.messages?.[0]?.content?.map(c => c.type)));
  t('用結構化輸出', req?.output_config?.format?.type === 'json_schema', JSON.stringify(req?.output_config));
  t('酒款名去掉銘柄、轉繁體', x?.name === '本丸 秘傳玉返し', x?.name);
  t('特定名稱轉成表單選項', x?.grade === '特別本釀造' && x.gradeRaw === '特別本醸造', JSON.stringify(x));
  t('精米步合、酒精度、容量整理成數字', x?.polish === 55 && x.abv === '15' && x.ml === null, JSON.stringify(x));
  t('JAN 檢查碼正確才填', x?.jan === '4901234567894' && x.janNote === '', JSON.stringify(x));
  t('對到銘柄', r.j?.matches?.[0]?.id === 144 && r.j.matches[0].byBrand, JSON.stringify(r.j?.matches));

  read = { ...read, ml: '720ml', abv: '15度以上16度未満→15～16', jan: '4901234567890' };
  r = await call({ do: 'read', model: 'claude-sonnet-5-6' });
  t('可以改用 Sonnet', seen.at(-1)?.model === 'claude-sonnet-5-6' && seen.at(-1)?.fallbacks === 'default', JSON.stringify(seen.at(-1)?.model));
  t('容量 720', r.j?.read?.ml === 720, JSON.stringify(r.j?.read));
  t('JAN 檢查碼錯誤不填，並說明', r.j?.read?.jan === '' && r.j.read.janNote.includes('檢查碼對不上'), JSON.stringify(r.j?.read));
  read = { ...read, jan: '2012345678903' };
  r = await call({ do: 'read' }); t('店家自己貼的條碼不填', r.j?.read?.jan === '' && r.j.read.janNote.includes('店家自己貼的條碼'), JSON.stringify(r.j?.read));
  read = { ...read, model: 'x', kind: 'other', brand: '', brewery: '', name: '山崎 12年' };
  r = await call({ do: 'read', model: 'claude-opus-9' }); t('不認得的模型改回 Haiku', seen.at(-1)?.model === 'claude-haiku-5-5');
  t('不是日本的酒時不比對銘柄', r.j?.read?.kind === 'other' && r.j.matches.length === 0, JSON.stringify(r.j));
  r = await call({ do: 'read' }, {}); t('沒有照片會擋下', r.s === 422 && r.j?.error?.includes('正面'), r.text);
  r = await call({ do: 'read' }, { front: Buffer.from('not an image') }); t('不是照片會擋下', r.s === 422 && r.j?.error?.includes('格式'), r.text);

  // 3. 簡易描述
  const before = seen.length;
  r = await call({ do: 'summary', brand_id: '144', name: '本丸', grade: '特別本釀造', polish: '55', abv: '15', rice: '', smv: '+2', acidity: '' }, {});
  const sreq = seen.at(-1), sent = sreq?.messages?.[0]?.content?.[0]?.text || '';
  t('寫出簡易描述', r.j?.summary === '米香飽滿、甜而不膩的一支。' && seen.length === before + 1, r.text);
  t('送出銘柄風味與規格', sent.includes('果香') && sent.includes('華麗') && sent.includes('特別本釀造') && sent.includes('+2'), sent.slice(-400));
  t('提示要求不編造、資料不足留白', sent.includes('不可以編造') && sent.includes('summary 填空字串'), sent.slice(0, 300));
  r = await call({ do: 'summary', brand_id: '145', name: '某酒' }, {});
  t('沒有風味資料、規格太少就不呼叫 AI', r.j?.summary === '' && r.j.note.includes('留白') && seen.length === before + 1, r.text);
  r = await call({ do: 'summary', brand_id: '999' }, {}); t('銘柄不存在會擋下', r.s === 422, r.text);
  summary = { summary: '看這裡 https://example.com 很好喝' };
  r = await call({ do: 'summary', brand_id: '144', name: '本丸' }, {}); t('描述裡的網址會拿掉', r.j?.summary && !r.j.summary.includes('http'), r.text);

  // 4. 每日上限
  sql("UPDATE label_usage SET n = 200 WHERE who = 'admin:sake-read'");
  const n0 = seen.length; r = await call({ do: 'read' }); t('超過每日上限會擋下', r.s === 429 && seen.length === n0, r.text);
  t('不會記到網站訪客的張數', sql("SELECT COUNT(*) FROM label_usage WHERE who = ''") === '0');
  srv.noWarnings();
} finally { srv.stop(); }
finish();
process.exit(0);
